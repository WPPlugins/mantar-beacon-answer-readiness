<?php
/**
 * Atomic local records on WordPress's unique option_name index.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uncached database reads and compare-and-swap writes for journals and claims.
 * These records never autoload. WordPress's option cache is invalidated after
 * writes, but is deliberately not the authority for ownership or revisions.
 */
class Beacon_Local_Store {
	/** Stable, non-secret per-blog lifecycle serialization row. Never leased. */
	const LIFECYCLE_OPTION = 'beacon_lifecycle_mutex';

	/**
	 * Whether the canonical lifecycle row is locked by this transaction.
	 *
	 * @var bool
	 */
	private $lifecycle_mutex = false;
	/**
	 * Blog whose durable guard is held; a site switch cannot inherit ownership.
	 *
	 * @var int|null
	 */
	private $lifecycle_blog = null;
	/**
	 * An inline save hook failed to retain its needed work. Never commit its writer.
	 *
	 * @var bool
	 */
	private $transaction_failed = false;

	/**
	 * Option caches changed by lifecycle cleanup, including rolled-back deletes.
	 *
	 * @var string[]
	 */
	private $lifecycle_options = array();
	/**
	 * Meta caches populated or changed inside this transaction, including no-ops.
	 *
	 * @var int[]
	 */
	private $meta_cache_ids = array();
	/**
	 * Fresh native actions inserted on this connection inside the owned write.
	 * Pre-existing pending rows are NOT future-work receipts: a timed-out native
	 * runner can mark them failed after the content writer releases its lock.
	 *
	 * @var int[]
	 */
	private $created_actions = array();
	/**
	 * Whether this service owns a transaction on the WordPress connection.
	 *
	 * @var bool
	 */
	private $transaction = false;

	/**
	 * Transaction or a savepoint inside a caller-owned transaction.
	 *
	 * @var string
	 */
	private $transaction_mode = 'transaction';

	/**
	 * A legacy first-page scan must distinguish an empty result from a DB error.
	 *
	 * @var bool
	 */
	private $scan_failed = false;

	/**
	 * Exclude nested writers on the same connection.
	 *
	 * @return bool
	 */
	public function in_transaction() {
		return $this->transaction;
	}

	/**
	 * Start the content mutation/recovery transaction after journal preparation.
	 *
	 * @return bool
	 */
	public function begin() {
		global $wpdb;
		if ( $this->transaction || ! $this->supports_transactions() ) {
			return false;
		}
		/**
		 * Use a savepoint only when the caller already owns a transaction (for
		 * example the WordPress PHPUnit harness). Never commit that caller's work.
		 *
		 * @param string $mode transaction|savepoint.
		 */
		$this->transaction_mode   = 'savepoint' === apply_filters( 'beacon_local_transaction_mode', 'transaction' ) ? 'savepoint' : 'transaction';
		$sql                      = 'savepoint' === $this->transaction_mode ? 'SAVEPOINT beacon_local_write' : 'START TRANSACTION';
		$this->transaction        = false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed START TRANSACTION or SAVEPOINT beacon_local_write literals; the branch selector cannot inject any caller SQL.
		$this->transaction_failed = false;
		if ( ! $this->transaction ) {
			return false;
		}
		// Every Beacon writer/recovery takes the lifecycle guard BEFORE claims,
		// connection and physical post/meta rows. Save hooks can then produce jobs
		// inline without reversing that order or committing their outer writer.
		if ( ! $this->lock_lifecycle() ) {
			$this->rollback();
			return false;
		}
		if ( ! $this->pin_queue_tables() || is_wp_error( $this->queue_storage_ready() ) ) {
			$this->rollback();
			return false;
		}
		return true;
	}

	/**
	 * Register BEFORE a checkpoint read/write. A no-op may still warm the whole
	 * cache, and a later error or nested caller rollback must evict those bytes.
	 *
	 * @param int $post_id Post whose meta is touched.
	 * @return bool Whether the cache belongs to this owned transaction.
	 */
	public function track_post_meta( $post_id ) {
		if ( ! $this->lifecycle_owned() || (int) $post_id < 1 ) {
			return false;
		}
		$this->meta_cache_ids[ (int) $post_id ] = (int) $post_id;
		return true;
	}

	/**
	 * Verify a fresh registration's physical target/status, not an AS object.
	 * This lock alone does NOT make a pre-existing row safe future coverage.
	 * Only create_pending_action/owned_pending_action use it as a receipt after
	 * proving the insert occurred inside this owned transaction. SQLite already
	 * owns its writer lock and does not support FOR UPDATE. No remote IO here.
	 *
	 * @param int|string $action_id Native pending candidate or registration ID.
	 * @param string     $hook Exact native job hook.
	 * @param array      $args Exact job arguments.
	 * @param string     $group Exact native group slug.
	 * @return bool|WP_Error Locked coverage, consumed candidate, or storage refusal.
	 */
	public function lock_pending_action( $action_id, $hook, array $args, $group ) {
		global $wpdb;
		$id = filter_var( $action_id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( ! $this->lifecycle_owned() || $this->transaction_failed || false === $id ) {
			$this->fail_transaction();
			return $this->queue_coverage_failed();
		}
		$storage = $this->queue_storage_ready();
		if ( is_wp_error( $storage ) ) {
			$this->fail_transaction();
			return $storage;
		}
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT action_id, hook, args, status, group_id FROM %i WHERE action_id = %d', $wpdb->actionscheduler_actions, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The canonical lifecycle write owns the SQLite database writer lock through completion.
		} else {
			// A current locking read, not the transaction's earlier RR snapshot.
			// Lock only the exact action PK; no joined group locks or global scan.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT action_id, hook, args, status, group_id FROM %i WHERE action_id = %d FOR UPDATE', $wpdb->actionscheduler_actions, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Native execution must update this exact row before building content; retain the lock until the owning transaction finishes.
		}
		if ( '' !== $wpdb->last_error ) {
			$this->fail_transaction();
			return $this->queue_coverage_failed();
		}
		if ( null === $row || ActionScheduler_Store::STATUS_PENDING !== $row['status'] || $hook !== $row['hook'] || wp_json_encode( $args ) !== $row['args'] ) {
			return false;
		}
		// Native AS group IDs/slugs are immutable identities. Do not join/lock a
		// group row after an action lock or inherit a cached action's old group.
		$slug = $wpdb->get_var( $wpdb->prepare( 'SELECT slug FROM %i WHERE group_id = %d', $wpdb->actionscheduler_groups, (int) $row['group_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify the physical candidate's exact native group identity, not an object-cache receipt.
		if ( '' !== $wpdb->last_error ) {
			$this->fail_transaction();
			return $this->queue_coverage_failed();
		}
		return $group === $slug;
	}

	/**
	 * Coalesce only actions created within THIS transaction. A fresh inserted row
	 * is invisible to native runners until content and the job commit together.
	 * Never accept an old pending row, even when it can be locked successfully.
	 *
	 * @param string $hook Exact native hook.
	 * @param array  $args Exact native arguments.
	 * @param string $group Exact native group.
	 * @return bool|WP_Error Transaction-owned coverage or storage refusal.
	 */
	public function owned_pending_action( $hook, array $args, $group ) {
		if ( ! $this->lifecycle_owned() || $this->transaction_failed ) {
			$this->fail_transaction();
			return $this->queue_coverage_failed();
		}
		$key = wp_json_encode( array( $hook, $args, $group ) );
		return isset( $this->created_actions[ $key ] ) ? $this->lock_pending_action( $this->created_actions[ $key ], $hook, $args, $group ) : false;
	}

	/**
	 * Use the supported native non-unique scheduler, requiring its actual INSERT
	 * on the admitted connection. A short-circuit returning an existing ID is not
	 * proof. Capture the DBStore's stored-action hook before subsequent listeners
	 * can change insert_id/last_query; still verify the exact physical receipt.
	 * Only native transactional stores already admitted by queue_storage_ready
	 * reach this path (including official Hybrid/DBStoreMigrator and SQLite).
	 *
	 * @param int    $timestamp Native scheduled time.
	 * @param string $hook Exact native hook.
	 * @param array  $args Exact native arguments.
	 * @param string $group Exact native group.
	 * @return bool|WP_Error Fresh durable registration or explicit refusal.
	 */
	public function create_pending_action( $timestamp, $hook, array $args, $group ) {
		global $wpdb;
		$owned = $this->owned_pending_action( $hook, $args, $group );
		if ( is_wp_error( $owned ) || $owned ) {
			return $owned;
		}
		$db       = $wpdb;
		$inserted = array();
		$table    = $wpdb->actionscheduler_actions;
		$capture  = function ( $action_id ) use ( $db, $table, &$inserted ) {
			global $wpdb;
			if ( $wpdb === $db && $this->lifecycle_owned() && '' === $wpdb->last_error && (int) $action_id > 0 && (int) $action_id === (int) $wpdb->insert_id && preg_match( '/^\s*INSERT\s+INTO\s+`?' . preg_quote( $table, '/' ) . '`?\s*\(/i', $wpdb->last_query ) ) {
				$inserted[ (int) $action_id ] = true;
			}
		};
		add_action( 'action_scheduler_stored_action', $capture, PHP_INT_MIN );
		try {
			$created = as_schedule_single_action( $timestamp, $hook, $args, $group, false );
			$error   = $wpdb->last_error;
		} finally {
			remove_action( 'action_scheduler_stored_action', $capture, PHP_INT_MIN );
		}
		$found = is_int( $created ) && isset( $inserted[ $created ] ) && '' === $error ? $this->lock_pending_action( $created, $hook, $args, $group ) : false;
		if ( true !== $found ) {
			$this->fail_transaction();
			return is_wp_error( $found ) ? $found : $this->queue_coverage_failed();
		}
		$this->created_actions[ wp_json_encode( array( $hook, $args, $group ) ) ] = $created;
		return true;
	}

	/**
	 * A failed lock/read cannot become a successful future-work receipt.
	 *
	 * @return WP_Error Actionable refusal; callers must roll back before retrying.
	 */
	private function queue_coverage_failed() {
		return new WP_Error( 'beacon_queue_schedule_failed', __( 'Beacon could not retain the pending job through this write. No queue coverage was confirmed. Retry after the scheduler or connection operation finishes.', 'mantar-beacon-answer-readiness' ) );
	}

	/**
	 * Core cron removes an event before calling its callback. Retain the actual
	 * option row through commit, and parse its CURRENT uncached bytes instead of
	 * wp_next_scheduled filters/cache or the caller's older RR snapshot.
	 *
	 * @param string $hook Exact native hook.
	 * @param array  $args Exact native arguments, including integer post identity.
	 * @return bool|WP_Error Locked future event, absent coverage, or storage refusal.
	 */
	public function lock_pending_cron( $hook, array $args ) {
		global $wpdb;
		if ( ! $this->lifecycle_owned() || $this->transaction_failed ) {
			$this->fail_transaction();
			return $this->queue_coverage_failed();
		}
		$this->lifecycle_options['cron'] = true;
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'cron' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- SQLite's lifecycle write owns the database writer lock; FOR UPDATE is not supported.
		} else {
			$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, 'cron' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Current physical cron row retained before returning future-work coverage; no cache authority.
		}
		if ( '' !== $wpdb->last_error ) {
			$this->fail_transaction();
			return $this->queue_coverage_failed();
		}
		$this->prime_cron_cache( $raw );
		if ( null === $raw ) {
			return false;
		}
		$cron = maybe_unserialize( $raw );
		if ( ! is_array( $cron ) ) {
			$this->fail_transaction();
			return $this->queue_coverage_failed();
		}
		$key = md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Core cron's exact event key uses serialization of these fixed primitive native job arguments; JSON would address a different event.
		foreach ( $cron as $timestamp => $events ) {
			if ( 'version' === $timestamp || ! isset( $events[ $hook ][ $key ] ) ) {
				continue;
			}
			$event = $events[ $hook ][ $key ];
			if ( ! is_numeric( $timestamp ) || ! is_array( $event ) || ! isset( $event['args'] ) || $args !== $event['args'] ) {
				$this->fail_transaction();
				return $this->queue_coverage_failed();
			}
			return true;
		}
		return false;
	}

	/**
	 * Core's subsequent scheduling API must read the locked cron bytes too, not
	 * refill its cache from this transaction's older consistent-read snapshot.
	 * Keep other cached options intact and evict our priming on commit/rollback.
	 *
	 * @param string|null $raw Current locked serialized cron option.
	 */
	private function prime_cron_cache( $raw ) {
		// get_option checks alloptions BEFORE the individual option cache. Load
		// the whole baseline even on a cache miss, then replace its stale RR cron
		// entry with CURRENT locked bytes. Merely setting the individual cache
		// would let wp_load_alloptions refill and shadow it with the old snapshot.
		$alloptions = wp_load_alloptions();
		$alloptions = is_array( $alloptions ) ? $alloptions : array();
		if ( null === $raw ) {
			unset( $alloptions['cron'] );
		} else {
			$alloptions['cron'] = $raw;
		}
		wp_cache_set( 'alloptions', $alloptions, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		$notoptions = is_array( $notoptions ) ? $notoptions : array();
		if ( null === $raw ) {
			$notoptions['cron'] = true;
			wp_cache_delete( 'cron', 'options' );
		} else {
			unset( $notoptions['cron'] );
			wp_cache_set( 'cron', $raw, 'options' );
		}
		wp_cache_set( 'notoptions', $notoptions, 'options' );
	}

	/**
	 * Whether this exact blog's producer fence is already held by the transaction.
	 *
	 * @return bool
	 */
	public function lifecycle_owned() {
		return $this->transaction && $this->lifecycle_mutex && get_current_blog_id() === $this->lifecycle_blog;
	}

	/** Mark a failed inline producer so physical content and its job cannot split. */
	public function fail_transaction() {
		if ( $this->transaction ) {
			$this->transaction_failed = true;
		}
	}

	/**
	 * Serialize lifecycle writers even when no connection row exists. A unique
	 * insert/upsert owns an actual row, not an isolation-dependent absent gap.
	 * Always acquire this before the connection, consent or cleanup records.
	 *
	 * @return bool Whether the fixed v1 row is exclusively held until completion.
	 */
	public function lock_lifecycle() {
		global $wpdb;
		if ( ! $this->transaction ) {
			return false;
		}
		if ( $this->lifecycle_mutex ) {
			return $this->lifecycle_owned();
		}
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			// The adapter's INSERT IGNORE acquires SQLite's write transaction;
			// the following UPDATE locks the existing row through the same adapter.
			$ok = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, 'v1', 'no')", self::LIFECYCLE_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fixed non-secret row; the active blog table is supplied by core wpdb.
			if ( false !== $ok ) {
				$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name = %s AND option_value = 'v1'", self::LIFECYCLE_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A physical write, not an absent-key read, serializes SQLite lifecycle writers.
			}
		} else {
			// Duplicate-key UPDATE takes an exclusive existing-row lock directly,
			// avoiding a shared duplicate lock followed by a lock-upgrade deadlock.
			$ok = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, 'v1', 'no') ON DUPLICATE KEY UPDATE autoload = 'no'", self::LIFECYCLE_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- InnoDB unique-row serialization works under READ COMMITTED too; no caller SQL fragments.
		}
		$this->invalidate( self::LIFECYCLE_OPTION );
		if ( false === $ok ) {
			return false;
		}
		$raw                   = $this->raw( self::LIFECYCLE_OPTION );
		$this->lifecycle_mutex = '' === $wpdb->last_error && 'v1' === $raw;
		$this->lifecycle_blog  = $this->lifecycle_mutex ? get_current_blog_id() : null;
		return $this->lifecycle_mutex;
	}

	/**
	 * Delete a lifecycle-owned option and verify its uncached absence. Core's
	 * false return for an already-missing option is success, not a storage fault.
	 * A statement failure or failed verification is never successful cleanup.
	 *
	 * @param string $name Exact cleanup option name, never the stable mutex.
	 * @return bool Whether absence is established under the lifecycle lock.
	 */
	public function delete_option_verified( $name ) {
		global $wpdb;
		if ( ! $this->transaction || ! $this->lifecycle_mutex || self::LIFECYCLE_OPTION === $name ) {
			return false;
		}
		$this->lifecycle_options[ $name ] = true;
		delete_option( $name );
		$delete_error = $wpdb->last_error;
		$remaining    = $this->raw( $name );
		$this->invalidate( $name );
		wp_cache_delete( 'alloptions', 'options' );
		return '' === $delete_error && '' === $wpdb->last_error && null === $remaining;
	}

	/** Drop non-transactional caches after either lifecycle commit or rollback. */
	private function finish_lifecycle() {
		foreach ( array_keys( $this->lifecycle_options ) as $name ) {
			$this->invalidate( $name );
		}
		foreach ( $this->meta_cache_ids as $post_id ) {
			wp_cache_delete( $post_id, 'post_meta' );
		}
		$this->meta_cache_ids     = array();
		$this->created_actions    = array();
		$this->lifecycle_options  = array();
		$this->lifecycle_mutex    = false;
		$this->lifecycle_blog     = null;
		$this->transaction_failed = false;
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Fail closed on tables that cannot retain row locks or roll back a write.
	 * SQLite's WordPress adapter supplies transactional storage in Playground.
	 *
	 * @return bool
	 */
	protected function supports_transactions() {
		global $wpdb;
		if ( is_wp_error( $this->queue_storage_ready() ) ) {
			return false;
		}
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			return true;
		}
		$tables = array( $wpdb->options, $wpdb->posts, $wpdb->postmeta );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name IN (%s, %s, %s)', $tables[0], $tables[1], $tables[2] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Current physical table engines must not be read from cache.
		if ( ! is_array( $rows ) || count( $rows ) !== count( $tables ) ) {
			return false;
		}
		foreach ( $rows as $row ) {
			if ( ! isset( $row['Engine'] ) || 'innodb' !== strtolower( $row['Engine'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Only known native stores/loggers on this wpdb can join our rollback.
	 * The official hybrid is supported only with its actual native bindings.
	 * No fallback switches queues while another backend still owns pending work.
	 *
	 * @return true|WP_Error Explicit unsupported-storage refusal before effects.
	 */
	public function queue_storage_ready() {
		global $wpdb;
		if ( ! $this->action_scheduler_active() ) {
			return true;
		}
		try {
			if ( ! class_exists( 'ActionScheduler' ) || ! method_exists( 'ActionScheduler', 'is_initialized' ) || ! ActionScheduler::is_initialized() ) {
				return $this->queue_storage_failed();
			}
			$tables = $this->queue_tables();
			if ( is_wp_error( $tables ) ) {
				return $this->queue_storage_failed();
			}
			foreach ( $tables as $table ) {
				if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
					// The existing WordPress SQLite adapter executes native AS SQL on
					// the same transactional connection as options/content. SQLite
					// has no per-table MyISAM engine; verify each actual table exists,
					// while the lifecycle write retains its database writer lock.
					if ( false === $wpdb->query( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 0', $table ) ) || '' !== $wpdb->last_error ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify native adapter tables on the admitted connection, not a cached assertion.
						return $this->queue_storage_failed();
					}
					continue;
				}
				$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Exact live native table engines, not cached assertions or caller SQL.
				if ( '' !== $wpdb->last_error || ! is_array( $rows ) || 1 !== count( $rows ) || ! isset( $rows[0]['Name'], $rows[0]['Engine'] ) || $table !== $rows[0]['Name'] || 'innodb' !== strtolower( $rows[0]['Engine'] ) ) {
					return $this->queue_storage_failed();
				}
			}
			return true;
		} catch ( Throwable $error ) {
			return $this->queue_storage_failed();
		}
	}

	/**
	 * Inspect actual official hybrid bindings, not its configurable class name
	 * alone. AS exposes no public backend getters. Unknown layouts fail closed;
	 * reflection reads existing objects only and never instantiates another store.
	 *
	 * @return string[]|WP_Error Physical tables touched by native queue/migration IO.
	 */
	private function queue_tables() {
		global $wpdb;
		$store      = ActionScheduler::store();
		$logger     = ActionScheduler::logger();
		$legacy     = false;
		$properties = array( 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs' );
		if ( ! in_array( get_class( $logger ), array( 'ActionScheduler_DBLogger', 'ActionScheduler_wpCommentLogger' ), true ) ) {
			return $this->queue_storage_failed();
		}
		if ( 'ActionScheduler_HybridStore' === get_class( $store ) ) {
			$primary   = $this->native_property( $store, 'primary_store' );
			$secondary = $this->native_property( $store, 'secondary_store' );
			$runner    = $this->native_property( $store, 'migration_runner' );
			// The official migration Controller installs DBStoreMigrator, whose
			// sole override saves last-attempt dates via the same global wpdb.
			// Enumerate that exact native class; arbitrary subclasses remain unsafe.
			if ( ! is_object( $primary ) || ! is_object( $secondary ) || ! is_object( $runner ) || ! in_array( get_class( $primary ), array( 'ActionScheduler_DBStore', 'ActionScheduler_DBStoreMigrator' ), true ) || 'ActionScheduler_wpPostStore' !== get_class( $secondary ) || 'Action_Scheduler\\Migration\\Runner' !== get_class( $runner ) ) {
				return $this->queue_storage_failed();
			}
			$source_logger      = $this->native_property( $runner, 'source_logger' );
			$destination_logger = $this->native_property( $runner, 'destination_logger' );
			$migrator           = $this->native_property( $runner, 'action_migrator' );
			$log_migrator       = $this->native_property( $runner, 'log_migrator' );
			if ( $secondary !== $this->native_property( $runner, 'source_store' ) || $primary !== $this->native_property( $runner, 'destination_store' ) || ! is_object( $source_logger ) || ! is_object( $destination_logger ) || 'ActionScheduler_wpCommentLogger' !== get_class( $source_logger ) || 'ActionScheduler_DBLogger' !== get_class( $destination_logger ) || ! is_object( $migrator ) || 'Action_Scheduler\\Migration\\ActionMigrator' !== get_class( $migrator ) || ! is_object( $log_migrator ) || 'Action_Scheduler\\Migration\\LogMigrator' !== get_class( $log_migrator ) ) {
				return $this->queue_storage_failed();
			}
			$legacy = true;
		} elseif ( 'ActionScheduler_DBStore' !== get_class( $store ) ) {
			return $this->queue_storage_failed();
		}
		if ( $legacy ) {
			// Migration can delete legacy posts, metadata, terms and comments.
			$properties = array_merge( $properties, array( 'options', 'posts', 'postmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'comments', 'commentmeta' ) );
		} elseif ( 'ActionScheduler_wpCommentLogger' === get_class( $logger ) ) {
			$properties = array_merge( $properties, array( 'comments', 'commentmeta' ) );
		}
		$tables = array();
		foreach ( $properties as $property ) {
			if ( ! isset( $wpdb->$property ) || ! is_string( $wpdb->$property ) || '' === $wpdb->$property ) {
				return $this->queue_storage_failed();
			}
			$tables[] = $wpdb->$property;
		}
		return count( array_unique( $tables ) ) === count( $tables ) ? $tables : $this->queue_storage_failed();
	}

	/**
	 * Read one known native private binding across supported PHP versions.
	 *
	 * @param object $native_object Official native object whose class was checked above.
	 * @param string $name Fixed property name, never caller input.
	 * @return mixed Binding; missing/incompatible layouts throw and fail closed.
	 */
	private function native_property( $native_object, $name ) {
		$property = new ReflectionProperty( $native_object, $name );
		// PHP 8.1+ private properties are readable without setAccessible; avoid
		// its PHP 8.5 deprecation while retaining the supported PHP 7.4 path.
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		return $property->getValue( $native_object );
	}

	/**
	 * Whether any initialized AS queue can be touched by creation or cleanup.
	 *
	 * @return bool
	 */
	private function action_scheduler_active() {
		return did_action( 'action_scheduler_init' ) && ( function_exists( 'as_schedule_single_action' ) || function_exists( 'as_unschedule_all_actions' ) );
	}

	/**
	 * Retain native table metadata locks through the transaction, before effects.
	 * A concurrent ALTER cannot change an admitted InnoDB table to MyISAM between
	 * preflight and a later action write. Empty selects take no action-row locks.
	 *
	 * @return bool
	 */
	private function pin_queue_tables() {
		global $wpdb;
		if ( ! $this->action_scheduler_active() ) {
			return true;
		}
		try {
			$tables = $this->queue_tables();
		} catch ( Throwable $error ) {
			return false;
		}
		if ( is_wp_error( $tables ) ) {
			return false;
		}
		foreach ( $tables as $table ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 0', $table ) ) || '' !== $wpdb->last_error ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Native table metadata lock, no row lock or cached admission.
				return false;
			}
		}
		return true;
	}

	/**
	 * An unsafe queue must not partially create/cancel work or commit credentials.
	 *
	 * @return WP_Error
	 */
	private function queue_storage_failed() {
		return new WP_Error( 'beacon_queue_storage_unsupported', __( 'Beacon requires native Action Scheduler DB or supported Hybrid storage and native loggers on the same WordPress database: InnoDB tables or the transactional WordPress SQLite adapter. Custom or external stores are not supported. No local queue or connection change was committed. Restore supported transactional storage before retrying.', 'mantar-beacon-answer-readiness' ) );
	}

	/**
	 * Lock an existing claim row and verify ownership with uncached bytes.
	 * An UPDATE also locks the row when its value is unchanged. Keeping that lock
	 * through content mutation prevents lease recovery from racing an old writer.
	 *
	 * @param string $name Claim key.
	 * @param string $before Exact serialized owner.
	 * @return bool
	 */
	public function lock( $name, $before ) {
		global $wpdb;
		if ( ! $this->lifecycle_owned() || $this->transaction_failed ) {
			return false;
		}
		$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value WHERE option_name = %s AND BINARY option_value = %s", $name, $before ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $ok && $this->raw( $name ) === $before;
	}

	/**
	 * Lock actual WordPress targets, not only Beacon's cooperative claim rows.
	 * Posts are locked in numeric order, then ALL metadata rows/ranges for those
	 * objects. The post_id index range also fences inserts of currently absent
	 * meta keys; locking one existing meta_id would not protect that case.
	 *
	 * @param int[] $object_ids Post and physical attachment IDs.
	 * @return bool Whether every target exists and its physical rows are locked.
	 */
	public function lock_post_targets( array $object_ids ) {
		global $wpdb;
		if ( ! $this->transaction ) {
			return false;
		}
		$object_ids = array_values( array_unique( array_map( 'intval', $object_ids ) ) );
		if ( ! $object_ids || min( $object_ids ) < 1 || count( $object_ids ) > 2001 ) {
			return false;
		}
		sort( $object_ids, SORT_NUMERIC );
		$placeholders = implode( ', ', array_fill( 0, count( $object_ids ), '%d' ) );
		$sqlite       = defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE;
		if ( ! $sqlite ) {
			// READ COMMITTED suppresses InnoDB gap locks: an absent/duplicate meta
			// INSERT could pass the freshness check. Never silently assume otherwise.
			$isolation = $wpdb->get_row( "SHOW SESSION VARIABLES LIKE 'transaction_isolation'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fixed literal; current session isolation cannot be cached.
			if ( ! $isolation ) {
				$isolation = $wpdb->get_row( "SHOW SESSION VARIABLES LIKE 'tx_isolation'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fixed literal for older MySQL/MariaDB sessions.
			}
			if ( ! is_array( $isolation ) || ! isset( $isolation['Value'] ) || ! in_array( strtoupper( str_replace( ' ', '-', $isolation['Value'] ) ), array( 'REPEATABLE-READ', 'SERIALIZABLE' ), true ) ) {
				return false;
			}
		}
		$locking = $sqlite ? '' : ' FOR UPDATE';
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID IN ({$placeholders}) ORDER BY ID{$locking}", $object_ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- IN fragments contain only generated %d placeholders; every caller ID is an integer prepared parameter. The suffix is exactly empty or fixed FOR UPDATE; table names are core wpdb properties.
		if ( $wpdb->last_error || ! is_array( $rows ) || array_map( 'intval', array_column( $rows, 'ID' ) ) !== $object_ids ) {
			return false;
		}
		$meta = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$placeholders}) ORDER BY post_id, meta_id{$locking}", $object_ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- IN fragments contain only generated %d placeholders; every caller ID is an integer prepared parameter. The suffix is exactly empty or fixed FOR UPDATE; table names are core wpdb properties. No caller-supplied SQL fragment exists.
		if ( $wpdb->last_error || ! is_array( $meta ) ) {
			return false;
		}
		// A locking read sees the latest committed rows, but a subsequent plain
		// WP read may still see an OLD repeatable-read snapshot. Prime from the
		// actual locked bytes, not another consistent-read query or stale cache.
		$cached_meta = array_fill_keys( $object_ids, array() );
		foreach ( $meta as $entry ) {
			$cached_meta[ (int) $entry['post_id'] ][ $entry['meta_key'] ][] = $entry['meta_value'];
		}
		foreach ( $rows as $row ) {
			wp_cache_set( (int) $row['ID'], (object) $row, 'posts' );
			wp_cache_set( (int) $row['ID'], $cached_meta[ (int) $row['ID'] ], 'post_meta' );
		}
		return true;
	}

	/**
	 * Commit the field and its final journal record together.
	 *
	 * @return bool
	 */
	public function commit() {
		global $wpdb;
		if ( ! $this->lifecycle_owned() || $this->transaction_failed ) {
			return false;
		}
		$sql = 'savepoint' === $this->transaction_mode ? 'RELEASE SAVEPOINT beacon_local_write' : 'COMMIT';
		$ok  = false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed COMMIT or RELEASE SAVEPOINT beacon_local_write literals; no caller-supplied SQL or identifier.
		if ( $ok ) {
			$this->transaction = false;
			$this->finish_lifecycle();
		}
		return $ok;
	}

	/** Roll back an unfinished mutation while retaining the prepared journal. */
	public function rollback() {
		global $wpdb;
		if ( $this->transaction ) {
			$sql = 'savepoint' === $this->transaction_mode ? 'ROLLBACK TO SAVEPOINT beacon_local_write' : 'ROLLBACK';
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed ROLLBACK or ROLLBACK TO SAVEPOINT beacon_local_write literals; no caller-supplied SQL or identifier.
			if ( 'savepoint' === $this->transaction_mode ) {
				$wpdb->query( 'RELEASE SAVEPOINT beacon_local_write' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			$this->transaction = false;
			$this->finish_lifecycle();
			// Save hooks may have scheduled WP-Cron inside the rolled-back write.
			wp_cache_delete( 'cron', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/**
	 * Read the exact serialized value.
	 *
	 * @param string $name Key.
	 * @return string|null
	 */
	public function raw( $name ) {
		global $wpdb;
		// InnoDB's locking read sees the current committed row, not a stale
		// repeatable-read snapshot captured before waiting for another writer.
		if ( $this->transaction && ! ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) ) {
			return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Read a record.
	 *
	 * @param string $name Key.
	 * @return mixed
	 */
	public function get( $name ) {
		$raw = $this->raw( $name );
		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/**
	 * Insert only if absent.
	 *
	 * @param string $name Key.
	 * @param mixed  $value Record.
	 * @return bool
	 */
	public function insert( $name, $value ) {
		global $wpdb;
		$ok = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, maybe_serialize( $value ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->invalidate( $name );
		return 1 === $ok;
	}

	/**
	 * Replace only the version read.
	 *
	 * @param string $name Key.
	 * @param string $before Exact serialized record.
	 * @param mixed  $after Replacement.
	 * @return bool
	 */
	public function replace( $name, $before, $after ) {
		global $wpdb;
		$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", maybe_serialize( $after ), $name, $before ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->invalidate( $name );
		return 1 === $ok;
	}

	/**
	 * Remove only the version read.
	 *
	 * @param string $name Key.
	 * @param string $before Exact serialized record.
	 * @return bool
	 */
	public function remove( $name, $before ) {
		global $wpdb;
		$ok = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = %s", $name, $before ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->invalidate( $name );
		return 1 === $ok;
	}

	/**
	 * Bounded prefix scan.
	 *
	 * @param string $prefix Prefix.
	 * @param int    $limit Limit.
	 * @return array
	 */
	public function scan( $prefix, $limit = 200 ) {
		global $wpdb;
		$rows              = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT %d", $wpdb->esc_like( $prefix ) . '%', max( 1, min( 2000, (int) $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Durable journal discovery cannot use a cached replica.
		$this->scan_failed = '' !== $wpdb->last_error || ! is_array( $rows );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Whether the immediately preceding first-page scan failed.
	 *
	 * @return bool
	 */
	public function scan_failed() {
		return $this->scan_failed;
	}

	/**
	 * Fix the discovery high-water mark before paging. Concurrent insertions
	 * cannot extend this traversal indefinitely; they appear on the next call.
	 *
	 * @param string $prefix Exact option-name prefix.
	 * @return int|null Highest matching row ID, zero when empty, null on error.
	 */
	public function scan_ceiling( $prefix ) {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(option_id), 0) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Capture one uncached finite discovery boundary, not a measurement ordering authority.
		return '' === $wpdb->last_error && null !== $value ? (int) $value : null;
	}

	/**
	 * Read one bounded continuation strictly within the captured row-ID window.
	 *
	 * @param string $prefix Exact option-name prefix.
	 * @param int    $after Exclusive previous row ID.
	 * @param int    $ceiling Inclusive discovery high-water mark.
	 * @param int    $limit Bounded page size.
	 * @return array|null Uncached rows, or null on error.
	 */
	public function scan_after( $prefix, $after, $ceiling, $limit = 200 ) {
		global $wpdb;
		if ( (int) $after < 0 || (int) $ceiling < (int) $after ) {
			return null;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_id > %d AND option_id <= %d ORDER BY option_id LIMIT %d", $wpdb->esc_like( $prefix ) . '%', (int) $after, (int) $ceiling, max( 1, min( 2000, (int) $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Prepared keyset window; active/Undo/report journals must not be hidden by cached or offset-based history.
		return '' === $wpdb->last_error && is_array( $rows ) ? $rows : null;
	}

	/**
	 * Invalidate even a cached miss.
	 *
	 * @param string $name Key.
	 */
	private function invalidate( $name ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
