<?php
/**
 * Sends published content to Beacon in batches.
 *
 * Batches run through Action Scheduler when WooCommerce provides it, otherwise
 * through WP-Cron. Progress (a cursor over post IDs) is saved after every
 * batch, so an import that dies mid-way resumes where it stopped: the hourly
 * maintenance run, and any visit to the Beacon screen, notices a stalled import
 * and queues the next batch. A failed batch retries itself with backoff.
 *
 * The importer reads published, public, non-password-protected posts, pages
 * and products only. It never queries drafts, users, orders or customers.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Importer.
 */
class Beacon_Importer {

	const STATE_OPTION     = 'beacon_import_state';
	const BATCH_HOOK       = 'beacon_import_batch';
	const POST_HOOK        = 'beacon_sync_post';
	const MAINT_HOOK       = 'beacon_maintenance';
	const GROUP            = 'beacon';
	const LOCK             = 'beacon_import_lock';
	const MAX_ATTEMPTS     = 5;
	const STALE_AFTER      = 10 * MINUTE_IN_SECONDS;
	const UNPUBLISH_OPTION = 'beacon_unpublish_queue';
	const MANUAL_OPTION    = 'beacon_manual_selection_state';
	const MANUAL_HOOK      = 'beacon_manual_selection_batch';
	const MANUAL_MAX_IDS   = 5000;
	const MANUAL_MAX_BYTES = 2097152;
	const MANUAL_STATE_MAX = 3145728;
	/** The API error code for a workspace whose Beacon plan has lapsed (403 beacon_plan_inactive). */
	const PLAN_INACTIVE = 'beacon_api_beacon_plan_inactive';
	/** Largest page upload in bytes: a third of Beacon's 24 MiB limit, at least 16 snapshots of 512 KiB. */
	const SEND_BYTES = 8388608;

	/**
	 * Read a checkpoint only in the current connection namespace.
	 *
	 * @param int $post_id Post.
	 * @return array
	 */
	private function checkpoint( $post_id ) {
		$value = get_post_meta( (int) $post_id, $this->checkpoint_key(), true );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Connection identity, not the rotating credential.
	 *
	 * @return string
	 */
	private function checkpoint_key() {
		return '_beacon_checkpoint_' . hash( 'sha256', beacon()->connection->connection_id() );
	}

	/**
	 * Current connection's page mapping; never fall back to another workspace.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	public function page_id( $post_id ) {
		$value = $this->checkpoint( $post_id );
		return isset( $value['page_id'] ) ? $value['page_id'] : '';
	}

	/**
	 * Whether this connection already accepted the snapshot.
	 *
	 * @param int    $post_id Post.
	 * @param string $hash Content hash.
	 * @return bool
	 */
	private function was_sent( $post_id, $hash ) {
		$value = $this->checkpoint( $post_id );
		return isset( $value['hash'] ) && $value['hash'] === $hash;
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( self::BATCH_HOOK, array( $this, 'run_batch' ) );
		add_action( self::POST_HOOK, array( $this, 'sync_post' ) );
		add_action( self::MAINT_HOOK, array( $this, 'maintenance' ) );
		add_action( self::MANUAL_HOOK, array( $this, 'run_manual' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( $this, 'on_post_saved' ), 20, 2 );
		add_action( 'before_delete_post', array( $this, 'queue_unpublished' ) );
		add_action( 'beacon_maintenance_tasks', array( $this, 'retry_unpublished' ) );
	}

	/**
	 * Which queue runs batches.
	 *
	 * @return string action-scheduler|wp-cron
	 */
	public function runner() {
		return function_exists( 'as_schedule_single_action' ) && did_action( 'action_scheduler_init' ) ? 'action-scheduler' : 'wp-cron';
	}

	/**
	 * Batch size (filterable, 1 to 200).
	 *
	 * @return int
	 */
	private function batch_size() {
		/**
		 * Filters how many pages go to Beacon per request.
		 *
		 * @param int $size Default 25.
		 */
		return max( 1, min( 200, (int) apply_filters( 'beacon_import_batch_size', 25 ) ) );
	}

	/**
	 * Seconds one batch may spend building snapshots before it stops and queues the next.
	 *
	 * @return float
	 */
	private function time_budget() {
		/**
		 * Filters the time budget for building one batch, in seconds.
		 *
		 * @param int $seconds Default 20.
		 */
		return (float) apply_filters( 'beacon_import_time_budget', 20 );
	}

	/**
	 * Admit only local queue/state writes under the canonical lifecycle fence.
	 * Writer hooks reuse the guard acquired BEFORE physical rows; never begin,
	 * relock or commit a nested transaction. Remote IO must stay outside this API.
	 *
	 * @param callable   $write Local production and verification.
	 * @param array|null $admitted Original admission, not a later connection.
	 * @param bool       $content Whether current content consent is required.
	 * @return bool|WP_Error Whether a durable job/state was produced.
	 */
	private function produce( $write, $admitted = null, $content = true ) {
		$connection = beacon()->connection;
		$store      = beacon()->local_store;
		$storage    = $store->queue_storage_ready();
		if ( is_wp_error( $storage ) ) {
			$store->fail_transaction();
			return $storage;
		}
		$admitted = null === $admitted ? $connection->admission() : $admitted;
		$produced = false;
		$run      = static function () use ( $connection, $store, $admitted, $content, $write, &$produced ) {
			global $wpdb;
			$raw = $store->raw( Beacon_Connection::OPTION );
			if ( '' !== $wpdb->last_error ) {
				return new WP_Error( 'beacon_connection_storage_failed', __( 'Beacon could not verify queue admission. Retry after the connection operation finishes.', 'mantar-beacon-answer-readiness' ) );
			}
			if ( ! isset( $admitted['blog_id'], $admitted['generation'] ) || ! array_key_exists( 'raw', $admitted ) || get_current_blog_id() !== (int) $admitted['blog_id'] || $raw !== $admitted['raw'] ) {
				return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed before this work could be queued. Retry under the current connection.', 'mantar-beacon-answer-readiness' ) );
			}
			if ( ! $connection->is_connected() || ( $content && ( $connection->is_rejected() || ! $connection->has_consent() ) ) ) {
				return true;
			}
			try {
				$produced = call_user_func( $write );
			} catch ( Throwable $error ) {
				$produced = new WP_Error( 'beacon_queue_schedule_failed', __( 'Beacon queue registration failed. Retry the sync after the scheduler operation finishes.', 'mantar-beacon-answer-readiness' ) );
			}
			return $produced;
		};
		if ( $store->in_transaction() ) {
			$result = $store->lifecycle_owned() ? $run() : new WP_Error( 'beacon_connection_busy', __( 'Beacon cannot safely queue work inside this transaction. Retry after it finishes.', 'mantar-beacon-answer-readiness' ) );
			if ( is_wp_error( $result ) || false === $result ) {
				$store->fail_transaction();
			}
		} else {
			$result = $connection->with_admission( $admitted, $run );
		}
		return is_wp_error( $result ) ? $result : $produced;
	}

	/**
	 * Require the real native scheduler result AND a registered job readback.
	 *
	 * @param string $hook Exact hook.
	 * @param array  $args Native arguments, unchanged for existing jobs.
	 * @param int    $delay Seconds from now.
	 * @return true|WP_Error Durable registration, never a short-circuit receipt.
	 */
	private function schedule_single( $hook, array $args, $delay ) {
		global $wpdb;
		if ( 'action-scheduler' === $this->runner() ) {
			return beacon()->local_store->create_pending_action( time() + $delay, $hook, $args, self::GROUP );
		} else {
			wp_cache_delete( 'cron', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			$pending = beacon()->local_store->lock_pending_cron( $hook, $args );
			if ( is_wp_error( $pending ) || $pending ) {
				return $pending;
			}
			$created = wp_schedule_single_event( time() + $delay, $hook, $args, true );
			$error   = $wpdb->last_error;
			wp_cache_delete( 'cron', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			$found = true === $created ? beacon()->local_store->lock_pending_cron( $hook, $args ) : false;
			if ( is_wp_error( $found ) ) {
				return $found;
			}
		}
		return ! is_wp_error( $created ) && $created && $found && '' === $error && '' === $wpdb->last_error ? true : $this->scheduling_failed();
	}

	/**
	 * Only a fresh AS action created inside this transaction covers required work.
	 * Neither an old pending row nor a running row is safe: native timeout/error
	 * handling can fail an old row even after a held lock is released. Coalesce
	 * repeated hooks/arguments only inside the same owned write. Cron instead
	 * retains and rechecks its physical option, including the scheduling baseline.
	 *
	 * @param string $hook Exact hook.
	 * @param array  $args Exact arguments.
	 * @return bool|WP_Error Whether a future job exists, never a running receipt.
	 */
	private function pending_job( $hook, array $args ) {
		try {
			if ( 'action-scheduler' === $this->runner() ) {
				return beacon()->local_store->owned_pending_action( $hook, $args, self::GROUP );
			}
			return beacon()->local_store->lock_pending_cron( $hook, $args );
		} catch ( Throwable $error ) {
			return $this->scheduling_failed();
		}
	}

	/**
	 * An explicit retry error is not a claim that already-running IO was cancelled.
	 *
	 * @return WP_Error
	 */
	private function scheduling_failed() {
		return new WP_Error( 'beacon_queue_schedule_failed', __( 'Beacon could not durably queue this work. Retry the sync after the connection or scheduler operation finishes.', 'mantar-beacon-answer-readiness' ) );
	}

	/**
	 * Schedule the hourly maintenance run under its original connection admission.
	 *
	 * @param array|null $admitted Original admission.
	 * @return bool|WP_Error Durable receipt, no connection, or explicit retry failure.
	 */
	public function schedule_maintenance( $admitted = null ) {
		return $this->produce(
			function () {
				global $wpdb;
				wp_cache_delete( 'cron', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				$pending = beacon()->local_store->lock_pending_cron( self::MAINT_HOOK, array() );
				if ( is_wp_error( $pending ) || $pending ) {
					return $pending;
				}
				$created = wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::MAINT_HOOK, array(), true );
				$error   = $wpdb->last_error;
				wp_cache_delete( 'cron', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				$pending = true === $created ? beacon()->local_store->lock_pending_cron( self::MAINT_HOOK, array() ) : false;
				return is_wp_error( $pending ) ? $pending : ( true === $created && '' === $error && $pending && '' === $wpdb->last_error ? true : $this->scheduling_failed() );
			},
			$admitted,
			false
		);
	}

	/**
	 * Start a full import.
	 *
	 * @param array|null $admitted Original admission.
	 * @return bool Whether progress and the actual next batch were admitted together.
	 */
	public function start( $admitted = null ) {
		$result = $this->produce(
			function () {
				$stored = $this->save_state(
					array(
						'connection_id' => beacon()->connection->connection_id(),
						'status'        => 'running',
						'cursor'        => 0,
						'total'         => $this->count_eligible(),
						'processed'     => 0,
						'sent'          => 0,
						'skipped'       => 0,
						'attempts'      => 0,
						'error'         => '',
						'retry_at'      => 0,
						'restarts'      => 0,
						'restarted_at'  => 0,
						'started_at'    => time(),
						'updated_at'    => time(),
						'finished_at'   => 0,
					)
				);
				return $stored ? $this->schedule_batch() : false;
			},
			$admitted
		);
		return true === $result;
	}

	/**
	 * Record that the import waits for the workspace's Beacon plan: nothing is sent, and
	 * hourly maintenance starts the import once Beacon reports the plan active again.
	 *
	 * @param array|null $admitted Original admission.
	 * @return bool Whether the waiting state is stored.
	 */
	public function hold_for_plan( $admitted = null ) {
		$lapsed = new WP_Error( self::PLAN_INACTIVE, beacon()->api->message_for( 403, 'beacon_plan_inactive' ) );
		$result = $this->produce(
			function () use ( $lapsed ) {
				return $this->save_state(
					array(
						'connection_id' => beacon()->connection->connection_id(),
						'status'        => 'failed',
						'cursor'        => 0,
						'total'         => $this->count_eligible(),
						'processed'     => 0,
						'sent'          => 0,
						'skipped'       => 0,
						'attempts'      => 0,
						'error'         => $lapsed->get_error_message(),
						'error_code'    => $lapsed->get_error_code(),
						'retry_at'      => 0,
						'restarts'      => 0,
						'restarted_at'  => 0,
						'started_at'    => time(),
						'updated_at'    => time(),
						'finished_at'   => 0,
					)
				);
			},
			$admitted
		);
		return true === $result;
	}

	/**
	 * Start an import that stopped only because the Beacon plan had lapsed, once a
	 * plan-gated read succeeds again. Any other stop waits for an administrator.
	 *
	 * @return bool Whether the import was started again.
	 */
	public function resume_after_plan() {
		$state = $this->state();
		if ( 'failed' !== $state['status'] || self::PLAN_INACTIVE !== $state['error_code'] ) {
			return false;
		}
		if ( is_wp_error( beacon()->api->get( '/api/beacon/plugin/readiness' ) ) ) {
			return false;
		}
		if ( ! $this->start() ) {
			return false;
		}
		$this->wake_runner();
		return true;
	}

	/**
	 * Run one batch.
	 */
	public function run_batch() {
		$admitted = beacon()->connection->admission();
		$state    = $this->state();
		if ( empty( $state['status'] ) || 'running' !== $state['status'] ) {
			return;
		}
		if ( ! beacon()->connection->can_send_content() ) {
			$state['status'] = 'stopped';
			$state['error']  = __( 'Stopped because the connection or consent was removed.', 'mantar-beacon-answer-readiness' );
			$this->finish_batch( $state, $admitted );
			return;
		}
		$claimed = false;
		$claim   = $this->produce(
			static function () use ( &$claimed ) {
				if ( get_transient( self::LOCK ) ) {
					return true;
				}
				set_transient( self::LOCK, time(), 5 * MINUTE_IN_SECONDS );
				$claimed = (bool) get_transient( self::LOCK );
				return $claimed;
			},
			$admitted
		);
		if ( true !== $claim || ! $claimed ) {
			return;
		}

		$size    = $this->batch_size();
		$budget  = $this->time_budget();
		$started = microtime( true );
		$ids     = $this->eligible_ids( (int) $state['cursor'], $size + 1 );
		$cursor  = (int) $state['cursor'];
		$done    = 0;
		$skipped = 0;
		$oversized = 0;
		$pages   = array();

		foreach ( array_slice( $ids, 0, $size ) as $id ) {
			$snapshot = beacon()->snapshot->build_for_import( $id );
			++$done;
			$cursor = $id;
			if ( is_wp_error( $snapshot ) ) {
				++$oversized;
			} elseif ( null !== $snapshot ) {
				if ( $this->was_sent( $id, $snapshot['contentHash'] ) ) {
					++$skipped;
				} else {
					$pages[] = $snapshot;
				}
			}
			if ( microtime( true ) - $started >= $budget ) {
				break;
			}
		}
		$more = count( $ids ) > $done;

		if ( $pages ) {
			$result = $this->send( $pages, $admitted );
			if ( is_wp_error( $result ) ) {
				++$state['attempts'];
				$state['error']      = $this->plain_error( $result );
				$state['error_code'] = $result->get_error_code();
				$state['updated_at'] = time();
				$status              = $result->get_error_data();
				$fatal               = beacon()->connection->is_rejected() || ( is_array( $status ) && isset( $status['status'] ) && in_array( (int) $status['status'], array( 400, 401, 403, 413 ), true ) );
				if ( $fatal || $state['attempts'] >= self::MAX_ATTEMPTS ) {
					$state['status'] = 'failed';
					$delay           = null;
				} else {
					$delay = MINUTE_IN_SECONDS * ( 2 ** $state['attempts'] );
					$delay = max( $delay, isset( $status['retry_after'] ) ? (int) $status['retry_after'] : 0 );
				}
				$state['retry_at'] = null === $delay ? 0 : time() + $delay;
				$this->finish_batch( $state, $admitted, $delay );
				return;
			}
			$state['sent']    += $result['upserted'];
			$state['skipped'] += $result['skipped'];
		}

		$state['oversized'] = (int) ( $state['oversized'] ?? 0 ) + $oversized;
		$state['skipped']   += $skipped;
		$state['processed'] += $done;
		$state['cursor']     = $cursor;
		$state['attempts']   = 0;
		$state['error']      = '';
		$state['error_code'] = '';
		$state['retry_at']   = 0;
		$state['updated_at'] = time();
		if ( $more ) {
			if ( true === $this->finish_batch( $state, $admitted, 0 ) ) {
				$this->wake_runner();
			}
		} else {
			$state['status']      = 'done';
			$state['finished_at'] = time();
			$this->finish_batch( $state, $admitted );
		}
	}

	/**
	 * Pin post-HTTP progress, lock removal and any continuation to the original
	 * admission. Never stamp an old runner's cursor or next job onto reconnect B.
	 *
	 * @param array    $state Progress from this runner.
	 * @param array    $admitted Original admission, captured before remote IO.
	 * @param int|null $delay Continuation delay, or null for a terminal batch.
	 * @return bool|WP_Error
	 */
	private function finish_batch( array $state, array $admitted, $delay = null ) {
		// API rejection is the one local terminal transition made by this runner's
		// response. It does not rotate the admission. Accept only that exact byte
		// transition so the failed state can persist, never a reconnect or rotation.
		if ( 'failed' === $state['status'] && null === $delay ) {
			$current           = beacon()->connection->admission();
			$rejected          = $admitted['record'];
			$rejected['state'] = 'rejected';
			if ( $current['blog_id'] === $admitted['blog_id'] && $current['generation'] === $admitted['generation'] && maybe_serialize( $rejected ) === $current['raw'] ) {
				$admitted = $current;
			}
		}
		return $this->produce(
			function () use ( $state, $delay ) {
				if ( ! $this->save_state( $state ) ) {
						return false;
				}
				delete_transient( self::LOCK );
				return null === $delay ? true : $this->schedule_batch( $delay );
			},
			$admitted,
			false
		);
	}

	/**
	 * Send snapshots in uploads that fit Beacon's size limit.
	 *
	 * A failed upload leaves the cursor in place, so a retry resends the
	 * earlier uploads too; Beacon stores the same snapshot once.
	 *
	 * @param array      $pages Snapshots.
	 * @param array|null $admitted Original admission, captured before building pages.
	 * @return array|WP_Error { upserted, skipped }
	 */
	private function send( array $pages, $admitted = null ) {
		$total = array(
			'upserted' => 0,
			'skipped'  => 0,
		);
		$chunk = array();
		$bytes = 0;
		foreach ( $pages as $page ) {
			$size = strlen( (string) wp_json_encode( $page ) ) + 1;
			if ( $chunk && $bytes + $size > self::SEND_BYTES ) {
				$result = $this->send_chunk( $chunk, $admitted );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$total['upserted'] += $result['upserted'];
				$total['skipped']  += $result['skipped'];
				$chunk              = array();
				$bytes              = 0;
			}
			$chunk[] = $page;
			$bytes  += $size;
		}
		$result = $this->send_chunk( $chunk, $admitted );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$total['upserted'] += $result['upserted'];
		$total['skipped']  += $result['skipped'];
		return $total;
	}

	/**
	 * Send one upload of snapshots and remember what Beacon accepted.
	 *
	 * @param array      $pages Snapshots.
	 * @param array|null $admitted Original admission, captured before building pages.
	 * @return array|WP_Error { upserted, skipped }
	 */
	private function send_chunk( array $pages, $admitted = null ) {
		$admitted       = null === $admitted ? beacon()->connection->admission() : $admitted;
		$connection_id  = beacon()->connection->connection_id();
		$checkpoint_key = $this->checkpoint_key();
		$response       = beacon()->api->post(
			'/api/beacon/plugin/pages',
			array( 'pages' => $pages ),
			array(
				'admitted' => $admitted,
				'content'  => true,
				'timeout'  => 30,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( beacon()->connection->connection_id() !== $connection_id ) {
			return new WP_Error( 'beacon_connection_changed', __( 'The connection changed during import. Retry in the new connection.', 'mantar-beacon-answer-readiness' ) );
		}

		$ids = array();
		if ( isset( $response['pages'] ) && is_array( $response['pages'] ) ) {
			foreach ( $response['pages'] as $row ) {
				if ( is_array( $row ) && isset( $row['externalId'], $row['id'] ) && is_scalar( $row['externalId'] ) && is_string( $row['id'] ) && preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $row['id'] ) ) {
					$ids[ (string) $row['externalId'] ] = $row['id'];
				}
			}
		}
		// A successful HTTP status is not an accepted snapshot without its mapping.
		// Keep the import cursor on this batch until every page can be checkpointed.
		$checkpointed = $this->produce(
			function () use ( $pages, $checkpoint_key, $ids ) {
				foreach ( $pages as $page ) {
					if ( ! isset( $ids[ $page['externalId'] ] ) ) {
						return new WP_Error( 'beacon_bad_response', __( 'Beacon did not confirm every page mapping. This batch will be retried.', 'mantar-beacon-answer-readiness' ), array( 'status' => 503 ) );
					}
				}
				foreach ( $pages as $page ) {
					$post_id = (int) $page['externalId'];
					// Register even an identical checkpoint: core may warm the full
					// meta cache before a later page refuses. Retain through nested
					// caller commit/rollback, not only this callback's return value.
					if ( ! beacon()->local_store->track_post_meta( $post_id ) ) {
						return new WP_Error( 'beacon_checkpoint_failed', __( 'Import progress could not be saved. This batch will be retried.', 'mantar-beacon-answer-readiness' ), array( 'status' => 503 ) );
					}
					$checkpoint = array(
						'hash'    => $page['contentHash'],
						'page_id' => $ids[ $page['externalId'] ],
					);
					update_post_meta( $post_id, $checkpoint_key, $checkpoint );
					wp_cache_delete( $post_id, 'post_meta' );
					if ( get_post_meta( $post_id, $checkpoint_key, true ) !== $checkpoint ) {
							return new WP_Error( 'beacon_checkpoint_failed', __( 'Import progress could not be saved. This batch will be retried.', 'mantar-beacon-answer-readiness' ), array( 'status' => 503 ) );
					}
					update_post_meta( $post_id, '_beacon_sent_hash', $page['contentHash'] );
					update_post_meta( $post_id, '_beacon_page_id', $ids[ $page['externalId'] ] );
				}
				return true;
			},
			$admitted
		);
		if ( true !== $checkpointed ) {
			return is_wp_error( $checkpointed ) ? $checkpointed : new WP_Error( 'beacon_connection_changed', __( 'The connection or consent changed before import progress could be saved.', 'mantar-beacon-answer-readiness' ) );
		}
		return array(
			'upserted' => isset( $response['upserted'] ) ? (int) $response['upserted'] : count( $pages ),
			'skipped'  => isset( $response['skipped'] ) ? (int) $response['skipped'] : 0,
		);
	}

	/**
	 * IDs of eligible posts after a cursor, in ID order.
	 *
	 * A direct query keeps the importer exact: only 'publish', no password,
	 * the configured public post types, and no filters from other plugins.
	 *
	 * @param int $after Cursor.
	 * @param int $limit Limit.
	 * @return int[]
	 */
	private function eligible_ids( $after, $limit ) {
		global $wpdb;
		$sql = $this->eligible_sql( 'ID', 'AND ID > %d ORDER BY ID ASC LIMIT %d', array( (int) $after, (int) $limit ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by eligible_sql().
		return '' === $sql ? array() : array_map( 'intval', (array) $wpdb->get_col( $sql ) );
	}

	/**
	 * How many posts a full import will check, for the progress line.
	 *
	 * @return int
	 */
	private function count_eligible() {
		global $wpdb;
		$sql = $this->eligible_sql( 'COUNT(*)', '', array() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by eligible_sql().
		return '' === $sql ? 0 : (int) $wpdb->get_var( $sql );
	}

	/**
	 * One prepared query over eligible posts, so batches and the total agree.
	 *
	 * @param string $select Column expression.
	 * @param string $tail   SQL after the eligibility filter, with placeholders.
	 * @param array  $args   Values for the tail placeholders.
	 * @return string Prepared SQL, or '' when no post type is eligible.
	 */
	private function eligible_sql( $select, $tail, array $args ) {
		global $wpdb;
		$types = beacon_post_types();
		if ( empty( $types ) ) {
			return '';
		}
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT {$select} FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_password = '' AND post_type IN ( {$placeholders} ) {$tail}",
			array_merge( $types, $args )
		);
		// phpcs:enable
		return $sql;
	}

	/**
	 * Queue the next batch.
	 *
	 * @param int        $delay Seconds from now.
	 * @param array|null $admitted Original runner admission, captured before HTTP.
	 * @return bool|WP_Error
	 */
	private function schedule_batch( $delay = 0, $admitted = null ) {
		return $this->produce(
			function () use ( $delay ) {
				$pending = $this->pending_job( self::BATCH_HOOK, array() );
				if ( is_wp_error( $pending ) || $pending ) {
					return $pending;
				}
				return $this->schedule_single( self::BATCH_HOOK, array(), $delay );
			},
			$admitted
		);
	}

	/**
	 * Whether a batch is queued.
	 *
	 * @return bool
	 */
	public function is_scheduled() {
		if ( 'action-scheduler' === $this->runner() ) {
			return (bool) as_has_scheduled_action( self::BATCH_HOOK, null, self::GROUP );
		}
		return (bool) wp_next_scheduled( self::BATCH_HOOK );
	}

	/**
	 * Resume an import whose next batch was lost (for example a PHP timeout),
	 * and record the restart so the progress line can say so.
	 *
	 * @return bool|WP_Error
	 */
	public function watchdog() {
		// Cheap unlocked read first: the Beacon screen calls this on every load.
		if ( ! $this->is_stalled( $this->state() ) ) {
			return true;
		}
		$restarted = false;
		$result    = $this->produce(
			function () use ( &$restarted ) {
				$state = $this->state();
				if ( ! $this->is_stalled( $state ) || $this->is_scheduled() ) {
						return true;
				}
				delete_transient( self::LOCK );
				$state['restarts']     = (int) $state['restarts'] + 1;
				$state['restarted_at'] = time();
				$state['updated_at']   = time();
				if ( ! $this->save_state( $state ) ) {
					return false;
				}
				$restarted = $this->schedule_batch();
				return $restarted;
			}
		);
		if ( true === $restarted ) {
			$this->wake_runner();
		}
		return $result;
	}

	/**
	 * A running import with no progress for longer than STALE_AFTER.
	 *
	 * @param array $state State.
	 * @return bool
	 */
	private function is_stalled( array $state ) {
		return 'running' === ( $state['status'] ?? '' ) && (int) $state['updated_at'] <= time() - self::STALE_AFTER;
	}

	/**
	 * Run a just-queued batch now instead of at the next cron visit.
	 *
	 * Action Scheduler claims newly due actions within the same queue run, so
	 * only WP-Cron needs a nudge: one loopback when this request ends.
	 */
	private function wake_runner() {
		if ( 'wp-cron' !== $this->runner() || ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
			return;
		}
		if ( false === has_action( 'shutdown', array( $this, 'spawn_cron_now' ) ) ) {
			add_action( 'shutdown', array( $this, 'spawn_cron_now' ) );
		}
	}

	/**
	 * Start a WP-Cron run. Core's spawn_cron() refuses inside a cron request,
	 * which is exactly where a finished batch queues its successor, so this
	 * makes the same non-blocking loopback with the same lock and filter.
	 */
	public function spawn_cron_now() {
		if ( ! wp_doing_cron() ) {
			spawn_cron();
			return;
		}
		$key = sprintf( '%.22F', microtime( true ) );
		set_transient( 'doing_cron', $key );
		/** This filter is documented in wp-includes/cron.php */
		$request = apply_filters(
			'cron_request', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, mirrors spawn_cron().
			array(
				'url'  => add_query_arg( 'doing_wp_cron', $key, site_url( 'wp-cron.php' ) ),
				'key'  => $key,
				'args' => array(
					'timeout'   => 0.01,
					'blocking'  => false,
					/** This filter is documented in wp-includes/class-wp-http-streams.php */
					'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, mirrors spawn_cron().
				),
			),
			$key
		);
		wp_remote_post( $request['url'], $request['args'] );
	}

	/**
	 * A short, plain error for the progress line. Transport detail stays out.
	 *
	 * @param WP_Error $error Send failure.
	 * @return string
	 */
	private function plain_error( WP_Error $error ) {
		$data = $error->get_error_data();
		if ( 'beacon_unreachable' === $error->get_error_code() ) {
			return __( 'Beacon could not be reached.', 'mantar-beacon-answer-readiness' );
		}
		if ( is_array( $data ) && isset( $data['status'] ) && (int) $data['status'] >= 500 ) {
			return __( 'Beacon was temporarily unavailable.', 'mantar-beacon-answer-readiness' );
		}
		return $error->get_error_message();
	}

	/**
	 * Hourly maintenance: resume stalled imports and let other services tidy up.
	 */
	public function maintenance() {
		$this->watchdog();
		$this->resume_after_plan();
		$this->manual_watchdog();
		/**
		 * Fires during Beacon's hourly maintenance run.
		 */
		do_action( 'beacon_maintenance_tasks' );
	}

	/**
	 * Queue a sync when an eligible post is saved.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public function on_post_saved( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! beacon()->snapshot->is_eligible( $post ) ) {
			return $this->queue_unpublished( $post_id );
		}
		// Republishing cancels a queued removal. Its sent hash was cleared when
		// it became private, so even identical content is imported again.
		$result = $this->produce(
			function () use ( $post_id ) {
				$edited = $this->mutate_unpublished(
					static function ( $queue ) use ( $post_id ) {
						unset( $queue[ $post_id ] );
						return $queue;
					}
				);
				return $edited ? $this->queue_post_sync( $post_id ) : $this->scheduling_failed();
			}
		);
		if ( is_wp_error( $result ) && get_current_user_id() && ! beacon()->local_store->in_transaction() ) {
			// Native save hooks ignore return values. Keep an actionable admin notice
			// too; do not report a sync that was never durably queued as successful.
			beacon_flash( 'error', $result->get_error_message() );
		}
		return $result;
	}

	/**
	 * Retain a tombstone before post meta is deleted, without sending content.
	 *
	 * @param int $post_id Post ID.
	 */
	public function queue_unpublished( $post_id ) {
		return $this->produce(
			function () use ( $post_id ) {
				if ( ! $this->checkpoint( $post_id ) ) {
						return true;
				}
				$entry  = array(
					'at'            => microtime( true ),
					'connection_id' => beacon()->connection->connection_id(),
				);
				$queued = $this->mutate_unpublished(
					static function ( $queue ) use ( $post_id, $entry ) {
						$queue[ (int) $post_id ] = $entry;
						return $queue;
					}
				);
				if ( ! $queued ) {
					return $this->scheduling_failed();
				}
				delete_post_meta( $post_id, '_beacon_sent_hash' );
				$checkpoint = $this->checkpoint( $post_id );
				unset( $checkpoint['hash'] );
				update_post_meta( $post_id, $this->checkpoint_key(), $checkpoint );
				beacon()->readiness->invalidate();
				return $this->schedule_maintenance();
			},
			null,
			false
		);
	}

	/**
	 * Retry a bounded batch of removals. Outages leave the tombstones intact.
	 */
	public function retry_unpublished() {
		$admitted = beacon()->connection->admission();
		if ( ! beacon()->connection->is_connected() || beacon()->connection->is_rejected() || beacon()->api->retry_after() > 0 ) {
			return;
		}
		$queue    = array();
		$prepared = $this->produce(
			static function () use ( &$queue ) {
				if ( get_transient( 'beacon_unpublish_lock' ) ) {
					return true;
				}
				$pending = beacon()->local_store->get( self::UNPUBLISH_OPTION );
				if ( ! is_array( $pending ) || ! $pending ) {
					return true;
				}
				set_transient( 'beacon_unpublish_lock', time(), MINUTE_IN_SECONDS );
				$queue = get_transient( 'beacon_unpublish_lock' ) ? $pending : array();
				return (bool) $queue;
			},
			$admitted,
			false
		);
		if ( true !== $prepared || ! $queue ) {
			return;
		}
		$batch = array_slice( $queue, 0, 200, true );
		$ids   = array();
		foreach ( $batch as $post_id => $queued_at ) {
			if ( is_array( $queued_at ) && isset( $queued_at['connection_id'] ) && beacon()->connection->connection_id() === $queued_at['connection_id'] && ! beacon()->snapshot->is_eligible( (int) $post_id ) ) {
				$ids[] = (string) $post_id;
			}
		}
		$result = $ids ? beacon()->api->post(
			'/api/beacon/plugin/pages/unpublish',
			array( 'externalIds' => $ids ),
			array(
				'timeout'  => 8,
				'admitted' => $admitted,
			)
		) : array();
		if ( ! is_wp_error( $result ) ) {
			$this->produce(
				function () use ( $batch ) {
					return $this->mutate_unpublished(
						static function ( $current ) use ( $batch ) {
							foreach ( $batch as $post_id => $queued_at ) {
								if ( isset( $current[ $post_id ] ) && $current[ $post_id ] === $queued_at ) {
									unset( $current[ $post_id ] );
								}
							}
							return $current;
						}
					);
				},
				$admitted,
				false
			);
		}
		$this->produce(
			static function () {
				delete_transient( 'beacon_unpublish_lock' );
				return true;
			},
			$admitted,
			false
		);
	}

	/**
	 * Compare-and-swap the queue so save hooks and maintenance never lose notices.
	 *
	 * @param callable $edit Edit against the latest uncached queue.
	 * @return bool
	 */
	private function mutate_unpublished( $edit ) {
		$store = beacon()->local_store;
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$raw   = $store->raw( self::UNPUBLISH_OPTION );
			$queue = null === $raw ? array() : maybe_unserialize( $raw );
			$queue = is_array( $queue ) ? $queue : array();
			$next  = $edit( $queue );
			if ( $next === $queue ) {
				return true;
			}
			if ( null === $raw ? $store->insert( self::UNPUBLISH_OPTION, $next ) : ( $next ? $store->replace( self::UNPUBLISH_OPTION, $raw, $next ) : $store->remove( self::UNPUBLISH_OPTION, $raw ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Queue a sync in 30 seconds, coalesced only within the owned content write.
	 *
	 * @param int        $post_id Post ID.
	 * @param array|null $admitted Original admission for a retry, never rebind it.
	 * @return bool|WP_Error Durable receipt, no consent, or explicit retry error.
	 */
	public function queue_post_sync( $post_id, $admitted = null ) {
		return $this->produce(
			function () use ( $post_id ) {
				$pending = $this->pending_job( self::POST_HOOK, array( (int) $post_id ) );
				if ( is_wp_error( $pending ) || $pending ) {
					return $pending;
				}
				return $this->schedule_single( self::POST_HOOK, array( (int) $post_id ), 30 );
			},
			$admitted
		);
	}

	/**
	 * Whether a sync is queued for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function is_post_sync_scheduled( $post_id ) {
		$args = array( (int) $post_id );
		if ( 'action-scheduler' === $this->runner() ) {
			return (bool) as_has_scheduled_action( self::POST_HOOK, $args, self::GROUP );
		}
		return (bool) wp_next_scheduled( self::POST_HOOK, $args );
	}

	/**
	 * Send one post now if it changed since Beacon last saw it.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $force   Send even when the hash is unchanged.
	 * @return bool|WP_Error True when sent, false when there was nothing to send.
	 */
	public function sync_post( $post_id, $force = false ) {
		$admitted = beacon()->connection->admission();
		if ( ! beacon()->connection->can_send_content() ) {
			return false;
		}
		$snapshot = beacon()->snapshot->build( (int) $post_id );
		if ( null === $snapshot ) {
			return false;
		}
		if ( ! $force && $this->was_sent( $post_id, $snapshot['contentHash'] ) ) {
			return false;
		}
		$result = $this->send( array( $snapshot ), $admitted );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Send several posts now (the bulk action), regardless of hash.
	 *
	 * @param int[]      $post_ids Post IDs.
	 * @param array|null $admitted Original caller admission; null captures it at entry.
	 * @return array|WP_Error { sent: int[] } Eligible IDs that were sent.
	 */
	public function sync_posts( array $post_ids, $admitted = null ) {
		$admitted = null === $admitted ? beacon()->connection->admission() : $admitted;
		// A selection belongs to its original blog/connection. Never recapture a
		// later baseline after native eligibility/consent callbacks have run.
		if ( ! is_array( $admitted ) || ! beacon()->connection->admission_is_current( $admitted ) ) {
			return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
		}
		$pages = array();
		$sent  = array();
		foreach ( $post_ids as $post_id ) {
			$snapshot = beacon()->snapshot->build( (int) $post_id );
			if ( null !== $snapshot ) {
				$pages[] = $snapshot;
				$sent[]  = (int) $post_id;
			}
		}
		if ( ! $pages ) {
			return array( 'sent' => array() );
		}
		foreach ( array_chunk( $pages, $this->batch_size() ) as $chunk ) {
			$result = $this->send( $chunk, $admitted );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return array( 'sent' => $sent );
	}

	/**
	 * Admit a bounded selection without constructing snapshots or performing IO.
	 *
	 * @param array $post_ids Raw selectors.
	 * @param array $admitted Original caller admission.
	 * @return array|WP_Error Local receipt, never server admission.
	 */
	public function queue_manual( array $post_ids, array $admitted ) {
		$started = microtime( true );
		$actor   = get_current_user_id();
		if ( count( $post_ids ) > self::MANUAL_MAX_IDS || strlen( maybe_serialize( $post_ids ) ) > 262144 ) {
			return $this->manual_error( 'selection_too_large', 413 );
		}
		if ( ! $actor || ! is_user_logged_in() ) {
			return $this->manual_error( 'not_logged_in', 401 );
		}
		$ids = array();
		foreach ( $post_ids as $id ) {
			if ( ! ( is_int( $id ) || is_string( $id ) ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $id ) || (string) (int) $id !== (string) $id ) {
				return $this->manual_error( 'invalid_selection', 400 );
			}
			$ids[ (int) $id ] = (int) $id;
		}
		sort( $ids, SORT_NUMERIC );
		$eligible = array();
		foreach ( $ids as $id ) {
			if ( microtime( true ) - $started >= 20 ) {
				return $this->manual_error( 'admission_timeout', 503 );
			}
			if ( ! current_user_can( 'edit_post', $id ) ) {
				return $this->manual_error( 'forbidden', 403 );
			}
			if ( beacon()->snapshot->is_eligible( $id ) ) {
				$eligible[] = $id;
			}
		}
		$connection = beacon()->connection;
		$consent    = $connection->can_send_content();
		// Keep WP04's pre-eligibility and pre-consent admission, including errors.
		if ( ! $connection->admission_is_current( $admitted ) ) {
			return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		if ( ! $eligible ) {
			return array(
				'localQueued'  => 0,
				'serverQueued' => 0,
				'requestId'    => null,
				'status'       => 'empty',
			);
		}
		if ( ! $consent ) {
			return $this->manual_error( 'no_consent', 403 );
		}
		$receipt = null;
		$result  = $this->produce(
			function () use ( $actor, $eligible, $admitted, &$receipt, $started ) {
				global $wpdb;
				$store = beacon()->local_store;
				$raw   = $store->raw( self::MANUAL_OPTION );
				$old   = null === $raw ? null : maybe_unserialize( $raw );
				if ( '' !== $wpdb->last_error || ( null !== $old && ! is_array( $old ) ) ) {
					return $this->manual_error( 'storage_failed', 503 );
				}
				if ( is_array( $old ) && 'running' === ( $old['status'] ?? '' ) ) {
					if ( 1 !== ( $old['version'] ?? 0 ) || $old['generation'] !== $admitted['generation'] || get_current_blog_id() !== $old['blog_id'] || $old['actor'] !== $actor || $old['ids'] !== $eligible ) {
						return $this->manual_error( 'selection_busy', 409 );
					}
					$receipt = $this->manual_receipt( $old );
					return true;
				}
				foreach ( $eligible as $id ) {
					if ( microtime( true ) - $started >= 20 || get_current_user_id() !== $actor || ! user_can( $actor, 'edit_post', $id ) || ! beacon()->snapshot->is_eligible( $id ) ) {
						return $this->manual_error( 'admission_changed', 409 );
					}
				}
				$state = array(
					'version'        => 1,
					'request_id'     => wp_generate_uuid4(),
					'blog_id'        => get_current_blog_id(),
					'connection_id'  => beacon()->connection->connection_id(),
					'generation'     => $admitted['generation'],
					'actor'          => $actor,
					'ids'            => $eligible,
					'cursor'         => 0,
					'slice'          => 0,
					'status'         => 'running',
					'single_id'      => 1 === count( $eligible ) ? $eligible[0] : 0,
					'lease'          => '',
					'lease_until'    => 0,
					'attempts'       => 0,
					'next_at'        => time(),
					'retry_deadline' => gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS ),
					'created_at'     => time(),
					'updated_at'     => time(),
					'finished_at'    => 0,
					'error'          => '',
					'local_queued'   => count( $eligible ),
					'server_queued'  => 0,
					'skipped'        => 0,
					'failed'         => 0,
					'inflight'       => null,
				);
				if ( ! $this->manual_store( $raw, $state ) || ! beacon()->connection->can_send_content() || ! beacon()->connection->admission_is_current( $admitted ) ) {
					return $this->manual_error( 'storage_failed', 503 );
				}
				$receipt = $this->manual_receipt( $state );
				return $this->manual_schedule( $state );
			},
			$admitted
		);
		return true === $result && null !== $receipt ? $receipt : ( is_wp_error( $result ) ? $result : $this->manual_error( 'storage_failed', 503 ) );
	}

	/**
	 * Safe public receipt; no IDs, credentials or other actors' selections.
	 *
	 * @param array $state Stored state.
	 * @return array
	 */
	private function manual_receipt( array $state ) {
		return array(
			'requestId'    => $state['request_id'],
			'localQueued'  => $state['local_queued'],
			'serverQueued' => $state['server_queued'],
			'status'       => $state['status'],
			'skipped'      => $state['skipped'],
			'failed'       => $state['failed'],
			'error'        => $state['error'],
		);
	}

	/**
	 * Per-post progress is visible only to the captured actor/current generation.
	 *
	 * @param int $post_id Post.
	 * @return array|null
	 */
	public function manual_progress( $post_id ) {
		$state     = beacon()->local_store->get( self::MANUAL_OPTION );
		$actor     = get_current_user_id();
		$post_id   = (int) $post_id;
		$single_id = is_array( $state ) ? ( $state['single_id'] ?? 0 ) : 0;
		// Unknown work is stopped, never interpreted as a new runnable format.
		// Its known, namespace-bound failure summary can still explain the stop.
		$unsupported = is_array( $state ) && 'failed' === ( $state['status'] ?? '' ) && 'unsupported_version' === ( $state['error'] ?? '' );
		$ids         = is_array( $state ) ? ( $state['selection_ids'] ?? $state['ids'] ?? array() ) : array();
		if ( ! is_array( $state ) || ( 1 !== ( $state['version'] ?? 0 ) && ! $unsupported ) || ! is_array( $ids ) || count( $ids ) > self::MANUAL_MAX_IDS || ( $state['actor'] ?? 0 ) !== $actor || ! current_user_can( 'edit_post', $post_id ) || ! $this->manual_namespace( $state ) || ( ! in_array( $post_id, $ids, true ) && $post_id !== $single_id ) ) {
			return null;
		}
		return $this->manual_receipt( $state );
	}

	/**
	 * Compare the durable namespace with the actual current blog/connection.
	 *
	 * @param array $state State.
	 * @return bool
	 */
	private function manual_namespace( array $state ) {
		$blog_id       = get_current_blog_id();
		$connection_id = beacon()->connection->connection_id();
		return isset( $state['blog_id'], $state['generation'], $state['connection_id'] ) && $state['blog_id'] === $blog_id && $state['connection_id'] === $connection_id && beacon()->connection->is_current( $state['generation'] );
	}

	/**
	 * Finite byte-CAS with exact readback and non-autoload storage.
	 *
	 * @param string|null $raw Original bytes.
	 * @param array       $state Replacement.
	 * @return bool
	 */
	private function manual_store( $raw, array $state ) {
		$store = beacon()->local_store;
		$bytes = maybe_serialize( $state );
		if ( strlen( $bytes ) > self::MANUAL_STATE_MAX ) {
			return false;
		}
		return ( $bytes === $raw || ( null === $raw ? $store->insert( self::MANUAL_OPTION, $state ) : $store->replace( self::MANUAL_OPTION, $raw, $state ) ) ) && $store->raw( self::MANUAL_OPTION ) === $bytes;
	}

	/**
	 * Verify native continuation and maintenance together. Due time and ordinal
	 * are job arguments so an earlier event cannot cover a later retry deadline.
	 *
	 * @param array $state Current state.
	 * @return bool|WP_Error
	 */
	private function manual_schedule( array $state ) {
		$due    = max( (int) $state['next_at'], (int) $state['lease_until'] );
		$result = $this->schedule_single( self::MANUAL_HOOK, array( $state['request_id'], $state['slice'], $due ), max( 0, $due - time() ) );
		return true === $result ? $this->schedule_maintenance() : $result;
	}

	/**
	 * SHA-256 of the exact wp_json_encode bytes sent by the existing API client.
	 * A different wire representation deliberately has a different identity.
	 *
	 * @param array $body Complete body.
	 * @return string
	 */
	public static function manual_fingerprint( array $body ) {
		return hash( 'sha256', wp_json_encode( $body ) );
	}

	/**
	 * Run one bounded slice. Construction and remote IO are outside locks.
	 *
	 * @param string|null $request_id Native job request identity.
	 * @param int|null    $slice Native job ordinal.
	 * @param int         $due Native job due time.
	 */
	public function run_manual( $request_id = null, $slice = null, $due = 0 ) {
		if ( (int) $due > time() ) {
			return;
		}
		$started  = microtime( true );
		$budget   = max( 0.001, min( 20.0, (float) apply_filters( 'beacon_manual_time_budget', 20 ) ) );
		$admitted = beacon()->connection->admission();
		$claimed  = null;
		$result   = $this->produce(
			function () use ( $request_id, $slice, &$claimed ) {
				$raw   = beacon()->local_store->raw( self::MANUAL_OPTION );
				$state = null === $raw ? null : maybe_unserialize( $raw );
				if ( ! is_array( $state ) || 'running' !== ( $state['status'] ?? '' ) || ! $this->manual_namespace( $state ) || ( null !== $request_id && $request_id !== $state['request_id'] ) || ( null !== $slice && (int) $slice !== $state['slice'] ) ) {
					return true;
				}
				if ( 1 !== ( $state['version'] ?? 0 ) || strtotime( $state['retry_deadline'] ) <= time() || $state['attempts'] >= self::MAX_ATTEMPTS || ! beacon()->connection->can_send_content() ) {
					$unsupported = 1 !== ( $state['version'] ?? 0 );
					return $this->manual_store( $raw, $this->manual_terminal( $state, $unsupported ? 'unsupported_version' : 'authority_or_retry_expired' ) );
				}
				if ( $state['lease_until'] > time() || $state['next_at'] > time() ) {
					return true;
				}
				$state['lease']       = wp_generate_uuid4();
				$state['lease_until'] = time() + MINUTE_IN_SECONDS;
				$state['updated_at']  = time();
				if ( ! $this->manual_store( $raw, $state ) ) {
					return false;
				}
				$claimed = $state;
				return true;
			},
			$admitted,
			false
		);
		if ( true !== $result || null === $claimed ) {
			return;
		}
		$state = $claimed;
		if ( null === $state['inflight'] ) {
			$pages   = array();
			$cursor  = $state['cursor'];
			$skipped = 0;
			$limit   = min( count( $state['ids'] ), $cursor + $this->batch_size() );
			for ( ; $cursor < $limit; ++$cursor ) {
				if ( microtime( true ) - $started >= $budget ) {
					break;
				}
				$id = $state['ids'][ $cursor ];
				if ( ! user_can( $state['actor'], 'edit_post', $id ) ) {
					$this->manual_complete( $claimed, $admitted, $this->manual_terminal( $state, 'actor_forbidden' ) );
					return;
				}
				$page = beacon()->snapshot->build( $id );
				if ( null === $page ) {
					++$skipped;
					continue;
				}
				if ( strlen( wp_json_encode( $page ) ) > Beacon_Snapshot::MAX_SNAPSHOT_BYTES ) {
					++$skipped;
					continue;
				}
				$candidate   = $pages;
				$candidate[] = $page;
				$body        = $this->manual_body( $state, $candidate );
				if ( strlen( wp_json_encode( $body ) ) > self::MANUAL_MAX_BYTES ) {
					break;
				}
				$pages = $candidate;
			}
			if ( ! $pages ) {
				$state['cursor']   = $cursor;
				$state['skipped'] += $skipped;
				$this->manual_complete( $claimed, $admitted, $state );
				return;
			}
			$body              = $this->manual_body( $state, $pages );
			$state['inflight'] = array(
				'body'        => wp_json_encode( $body ),
				'fingerprint' => self::manual_fingerprint( $body ),
				'cursor'      => $cursor,
				'skipped'     => $skipped,
			);
			if ( true !== $this->manual_complete( $claimed, $admitted, $state, false ) ) {
				return;
			}
			$claimed = $state;
		}
		// Keep nested objects as stdClass: associative decoding changes {} to [].
		$decoded = json_decode( $state['inflight']['body'] );
		$body    = is_object( $decoded ) ? get_object_vars( $decoded ) : null;
		if ( ! is_array( $body ) || self::manual_fingerprint( $body ) !== $state['inflight']['fingerprint'] || wp_json_encode( $body ) !== $state['inflight']['body'] ) {
			$this->manual_complete( $claimed, $admitted, $this->manual_terminal( $state, 'inflight_invalid' ) );
			return;
		}
		$valid = $this->manual_sendable( $state, $body['pages'], $admitted, $started, $budget );
		if ( 'yield' === $valid || $budget - ( microtime( true ) - $started ) < 1 ) {
			$this->manual_complete( $claimed, $admitted, $state );
			return;
		}
		if ( true !== $valid ) {
			$this->manual_complete( $claimed, $admitted, $this->manual_terminal( $state, 'authority_or_source_changed' ) );
			return;
		}
		// Reserve the attempt before dispatch, so a killed process consumes it.
		++$state['attempts'];
		if ( true !== $this->manual_complete( $claimed, $admitted, $state, false ) ) {
			return;
		}
		$claimed = $state;
		$valid   = $this->manual_sendable( $state, $body['pages'], $admitted, $started, $budget );
		if ( true !== $valid || $budget - ( microtime( true ) - $started ) < 1 ) {
			$this->manual_complete( $claimed, $admitted, false === $valid ? $this->manual_terminal( $state, 'authority_or_source_changed' ) : $state );
			return;
		}
		$response = beacon()->api->post(
			'/api/beacon/plugin/pages',
			$body,
			array(
				'content'  => true,
				'admitted' => $admitted,
				'timeout'  => min( 8, max( 1, (int) floor( $budget - ( microtime( true ) - $started ) ) ) ),
			)
		);
		if ( ! beacon()->connection->admission_is_current( $admitted ) ) {
			return;
		}
		$maps       = $this->manual_ack( $response, $state, $body['pages'] );
		$postflight = is_wp_error( $maps ) ? null : $this->manual_sendable( $state, $body['pages'], $admitted, $started, $budget );
		if ( ! is_wp_error( $maps ) && true === $postflight ) {
			$state['server_queued'] += $response['queued'];
			$state['cursor']         = $state['inflight']['cursor'];
			$state['skipped']       += $state['inflight']['skipped'];
			$state['inflight']       = null;
			$state['attempts']       = 0;
			++$state['slice'];
			$state['error']   = '';
			$state['next_at'] = time();
			$this->manual_complete( $claimed, $admitted, $state, true, $body['pages'], $maps );
			return;
		}
		if ( ! is_wp_error( $maps ) && false === $postflight ) {
			$state = $this->manual_terminal( $state, 'acceptance_uncertain' );
		} else {
			$data             = is_wp_error( $response ) ? $response->get_error_data() : array();
			$state['error']   = 'acceptance_uncertain';
			$state['next_at'] = time() + max( MINUTE_IN_SECONDS * ( 2 ** $state['attempts'] ), is_array( $data ) ? (int) ( $data['retry_after'] ?? 0 ) : 0, beacon()->api->retry_after( $state['generation'] ) );
			if ( $state['attempts'] >= self::MAX_ATTEMPTS || $state['next_at'] >= strtotime( $state['retry_deadline'] ) || ( is_array( $data ) && in_array( $data['status'] ?? 0, array( 400, 401, 403, 409, 413, 422 ), true ) ) ) {
				$state = $this->manual_terminal( $state, 'acceptance_uncertain' );
			}
		}
		$this->manual_complete( $claimed, $admitted, $state );
	}

	/**
	 * Exact optional envelope on the existing ingestion route.
	 *
	 * @param array $state State.
	 * @param array $pages Snapshots.
	 * @return array
	 */
	private function manual_body( array $state, array $pages ) {
		return array(
			'pages'           => $pages,
			'manualSelection' => array(
				'requestId'     => $state['request_id'],
				'sliceOrdinal'  => $state['slice'],
				'retryDeadline' => $state['retry_deadline'],
			),
		);
	}

	/**
	 * Revalidate original actor, consent, namespace and source outside locks.
	 *
	 * @param array $state State.
	 * @param array $pages Immutable snapshots.
	 * @param array $admitted Original admission.
	 * @param float $started Start time.
	 * @param float $budget Ceiling.
	 * @return bool|string True, false, or cooperative yield.
	 */
	private function manual_sendable( array $state, array $pages, array $admitted, $started, $budget ) {
		if ( ! $this->manual_namespace( $state ) ) {
			return false;
		}
		$this->manual_refresh_actor( $state['actor'] );
		foreach ( $pages as $page ) {
			$page = (array) $page;
			if ( microtime( true ) - $started >= $budget ) {
				return 'yield';
			}
			$id = (int) $page['externalId'];
			if ( ! $this->manual_refresh_source( $page ) ) {
				return false;
			}
			if ( microtime( true ) - $started >= $budget ) {
				return 'yield';
			}
			if ( ! user_can( $state['actor'], 'edit_post', $id ) || ! beacon()->snapshot->is_eligible( $id ) || beacon()->snapshot->current_hash( $id ) !== $page['contentHash'] ) {
				return false;
			}
		}
		return $this->manual_namespace( $state ) && beacon()->connection->admission_is_current( $admitted ) && beacon()->connection->can_send_content() && strtotime( $state['retry_deadline'] ) > time();
	}

	/**
	 * Another PHP request cannot evict this worker's request-local cache. Refresh
	 * the captured actor and site's role definitions at each authority decision.
	 * Explicit runtime role/super-admin overrides remain the site's authority.
	 *
	 * @param int $actor Original actor ID.
	 */
	private function manual_refresh_actor( $actor ) {
		clean_user_cache( (int) $actor );
		$roles = wp_roles();
		wp_cache_delete( $roles->role_key, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$roles->for_site( get_current_blog_id() );
		if ( is_multisite() ) {
			$network = get_current_network_id();
			wp_cache_delete( $network . ':site_admins', 'site-options' );
			wp_cache_delete( $network . ':notoptions', 'site-options' );
		}
	}

	/**
	 * Refresh only the selected source and its bounded, captured image targets.
	 * Direct object eviction also works when bulk tools suspend invalidation.
	 * No global object-cache flush or transport occurs here.
	 *
	 * @param array $page Captured immutable snapshot.
	 * @return bool Whether source caches were refreshed without a lookup failure.
	 */
	private function manual_refresh_source( array $page ) {
		$id = (int) $page['externalId'];
		wp_cache_delete( $id, 'posts' );
		wp_cache_delete( $id, 'post_meta' );
		$post = get_post( $id );
		if ( $post ) {
			foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
				wp_cache_delete( $id, $taxonomy . '_relationships' );
			}
			// Core's cleanup skips these when bulk invalidation is suspended.
			// Keep that setting intact, but do not reuse a prior term query.
			wp_cache_set_terms_last_changed();
			if ( 'product' === $post->post_type && class_exists( 'WC_Cache_Helper' ) ) {
				WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
				$term_ids = wp_get_object_terms( $id, 'product_cat', array( 'fields' => 'ids' ) );
				if ( is_wp_error( $term_ids ) || ! is_array( $term_ids ) ) {
					return false;
				}
				foreach ( $term_ids as $term_id ) {
					if ( ( ! is_int( $term_id ) && ( ! is_string( $term_id ) || ! ctype_digit( $term_id ) ) ) || (int) $term_id < 1 ) {
						return false;
					}
					wp_cache_delete( (int) $term_id, 'terms' );
				}
				// Newer Woo may return a request-local product object before
				// reading the refreshed core rows. Remove only this product.
				$cache_class = '\\Automattic\\WooCommerce\\Internal\\Caches\\ProductCache';
				if ( function_exists( 'wc_get_container' ) && class_exists( $cache_class ) ) {
					try {
						$product_cache = wc_get_container()->get( $cache_class );
						$product_cache->remove( $id );
						if ( $product_cache->is_cached( $id ) ) {
							return false;
						}
					} catch ( Throwable $error ) {
						return false;
					}
				}
			}
		}
		$fields = (array) ( $page['fields'] ?? array() );
		foreach ( array_slice( (array) ( $fields['images'] ?? array() ), 0, Beacon_Snapshot::MAX_IMAGES ) as $image ) {
			$image  = (array) $image;
			$target = (int) ( $image['attachmentId'] ?? 0 );
			if ( $target > 0 ) {
				wp_cache_delete( $target, 'posts' );
				wp_cache_delete( $target, 'post_meta' );
			}
		}
		return true;
	}

	/**
	 * Strict receipt: exact identity/fingerprint/deadline and every unique mapping.
	 *
	 * @param array|WP_Error $response Remote receipt.
	 * @param array          $state State.
	 * @param array          $pages Sent snapshots.
	 * @return array|WP_Error Mapping by external ID.
	 */
	private function manual_ack( $response, array $state, array $pages ) {
		$bad = $this->manual_error( 'invalid_receipt', 502 );
		if ( is_wp_error( $response ) || ! is_array( $response ) || ! isset( $response['queued'], $response['manualSelection'], $response['pages'] ) || ! is_int( $response['queued'] ) || $response['queued'] < 0 || $response['queued'] > count( $pages ) || ! is_array( $response['manualSelection'] ) || ! is_array( $response['pages'] ) || count( $response['pages'] ) !== count( $pages ) ) {
			return $bad;
		}
		$echo = $response['manualSelection'];
		if ( ( $echo['requestId'] ?? null ) !== $state['request_id'] || ( $echo['sliceOrdinal'] ?? null ) !== $state['slice'] || ( $echo['retryDeadline'] ?? null ) !== $state['retry_deadline'] || ( $echo['fingerprint'] ?? null ) !== $state['inflight']['fingerprint'] ) {
			return $bad;
		}
		$maps   = array();
		$counts = array(
			'upserted' => 0,
			'skipped'  => 0,
		);
		foreach ( $response['pages'] as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['externalId'], $row['id'], $row['status'] ) || ! is_string( $row['externalId'] ) || ! is_string( $row['id'] ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $row['id'] ) || ! in_array( $row['status'], array( 'upserted', 'skipped' ), true ) || isset( $maps[ $row['externalId'] ] ) ) {
				return $bad;
			}
			$maps[ $row['externalId'] ] = $row['id'];
			++$counts[ $row['status'] ];
		}
		if ( ( $response['received'] ?? null ) !== count( $pages ) || ( $response['upserted'] ?? null ) !== $counts['upserted'] || ( $response['skipped'] ?? null ) !== $counts['skipped'] ) {
			return $bad;
		}
		foreach ( $pages as $page ) {
			$page = (array) $page;
			if ( ! isset( $maps[ $page['externalId'] ] ) ) {
				return $bad;
			}
		}
		return $maps;
	}

	/**
	 * CAS completion owns only its UUID lease. Local state, mappings and native
	 * successor commit together; a failure leaves the previous immutable slice.
	 *
	 * @param array $claimed Lease owner.
	 * @param array $admitted Original admission.
	 * @param array $next Proposed state.
	 * @param bool  $release Release lease and schedule successor.
	 * @param array $pages Confirmed snapshots.
	 * @param array $maps Confirmed mappings.
	 * @return bool|WP_Error
	 */
	private function manual_complete( array $claimed, array $admitted, array $next, $release = true, array $pages = array(), array $maps = array() ) {
		return $this->produce(
			function () use ( $claimed, $next, $release, $pages, $maps ) {
				$raw     = beacon()->local_store->raw( self::MANUAL_OPTION );
				$current = null === $raw ? null : maybe_unserialize( $raw );
				if ( ! is_array( $current ) || $current['request_id'] !== $claimed['request_id'] || $current['lease'] !== $claimed['lease'] || $current['lease_until'] <= time() || $current['slice'] !== $claimed['slice'] || ! $this->manual_namespace( $current ) ) {
					return $this->manual_error( 'lease_changed', 409 );
				}
				if ( ( $pages || $next['cursor'] > $current['cursor'] ) && ! beacon()->connection->can_send_content() ) {
					return $this->manual_error( 'authority_changed', 403 );
				}
				if ( $pages ) {
					$this->manual_refresh_actor( $current['actor'] );
				}
				foreach ( $pages as $page ) {
					$page = (array) $page;
					$id   = (int) $page['externalId'];
					if ( ! $this->manual_refresh_source( $page ) || ! user_can( $current['actor'], 'edit_post', $id ) || ! beacon()->snapshot->is_eligible( $id ) || beacon()->snapshot->current_hash( $id ) !== $page['contentHash'] || ! beacon()->local_store->track_post_meta( $id ) ) {
						return $this->manual_error( 'authority_changed', 403 );
					}
					$checkpoint = array(
						'hash'    => $page['contentHash'],
						'page_id' => $maps[ $page['externalId'] ],
					);
					update_post_meta( $id, $this->checkpoint_key(), $checkpoint );
					wp_cache_delete( $id, 'post_meta' );
					if ( get_post_meta( $id, $this->checkpoint_key(), true ) !== $checkpoint ) {
						return $this->manual_error( 'checkpoint_failed', 503 );
					}
				}
				if ( $release ) {
					$next['lease']       = '';
					$next['lease_until'] = 0;
					if ( 'running' === $next['status'] && $next['cursor'] >= count( $next['ids'] ) && null === $next['inflight'] ) {
						$next['status']        = 'done';
						$next['finished_at']   = time();
						$next['selection_ids'] = $next['ids'];
						$next['ids']           = array();
					}
				}
				$next['updated_at'] = time();
				if ( ! $this->manual_store( $raw, $next ) ) {
					return $this->manual_error( 'storage_failed', 503 );
				}
				return $release && 'running' === $next['status'] ? $this->manual_schedule( $next ) : true;
			},
			$admitted,
			false
		);
	}

	/**
	 * Compact terminal summary. Do not retain completed content indefinitely.
	 *
	 * @param array  $state State.
	 * @param string $error Safe local error code.
	 * @return array
	 */
	private function manual_terminal( array $state, $error ) {
		// Retain only bounded membership metadata, not completed page content.
		$ids                    = is_array( $state['ids'] ?? null ) ? $state['ids'] : array();
		$state['selection_ids'] = count( $ids ) <= self::MANUAL_MAX_IDS ? $ids : array();
		$state['status']        = 'failed';
		$state['error']         = $error;
		$state['failed']        = max( 0, count( $ids ) - (int) ( $state['cursor'] ?? 0 ) );
		$state['ids']           = array();
		$state['inflight']      = null;
		$state['finished_at']   = time();
		$state['lease']         = '';
		$state['lease_until']   = 0;
		return $state;
	}

	/** Recover lost native work using persisted lease/backoff, never a running hint. */
	public function manual_watchdog() {
		return $this->produce(
			function () {
				$state = beacon()->local_store->get( self::MANUAL_OPTION );
				return is_array( $state ) && 'running' === ( $state['status'] ?? '' ) && $this->manual_namespace( $state ) ? $this->manual_schedule( $state ) : true;
			},
			null,
			false
		);
	}

	/**
	 * Verified manual cancellation inside the existing lifecycle transaction.
	 * Deactivation uses unschedule_all instead, retaining current-generation state.
	 *
	 * @return bool|WP_Error
	 */
	public function cancel_manual() {
		$clear    = function () {
			global $wpdb;
			wp_cache_delete( 'cron', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			$result = wp_unschedule_hook( self::MANUAL_HOOK, true );
			if ( is_wp_error( $result ) || ! is_int( $result ) || $result < 0 ) {
				return $this->manual_error( 'cleanup_failed', 503 );
			}
			$cron = beacon()->local_store->raw( 'cron' );
			$cron = null === $cron ? array() : maybe_unserialize( $cron );
			if ( '' !== $wpdb->last_error || ! is_array( $cron ) ) {
				return $this->manual_error( 'cleanup_failed', 503 );
			}
			foreach ( $cron as $events ) {
				if ( is_array( $events ) && isset( $events[ self::MANUAL_HOOK ] ) ) {
					return $this->manual_error( 'cleanup_failed', 503 );
				}
			}
			if ( 'action-scheduler' === $this->runner() ) {
				$result = $this->cancel_pending_actions( self::MANUAL_HOOK, self::GROUP );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			return beacon()->local_store->delete_option_verified( self::MANUAL_OPTION ) ? true : $this->manual_error( 'cleanup_failed', 503 );
		};
		$admitted = beacon()->connection->admission();
		$storage  = beacon()->local_store->queue_storage_ready();
		if ( is_wp_error( $storage ) ) {
			beacon()->local_store->fail_transaction();
			return $storage;
		}
		return beacon()->connection->lifecycle_locked( $admitted ) ? $clear() : beacon()->connection->with_admission( $admitted, $clear );
	}

	/**
	 * Safe errors never persist a remote response body.
	 *
	 * @param string $code Local code.
	 * @param int    $status HTTP status.
	 * @return WP_Error
	 */
	private function manual_error( $code, $status ) {
		return new WP_Error( 'beacon_manual_' . $code, __( 'Beacon could not confirm this selection. Refresh its status before requesting it again.', 'mantar-beacon-answer-readiness' ), array( 'status' => $status ) );
	}

	/**
	 * Stop pending work under the canonical lifecycle lock. Already-running
	 * actions are not cancellable remote IO; their captured admission stays fenced.
	 *
	 * @return true|WP_Error Verified cleanup, or a failure that aborts the lifecycle.
	 */
	public function unschedule_all() {
		$storage = beacon()->local_store->queue_storage_ready();
		if ( is_wp_error( $storage ) ) {
			beacon()->local_store->fail_transaction();
			return $storage;
		}
		$connection = beacon()->connection;
		$admitted   = $connection->admission();
		$clear      = function () {
			global $wpdb;
			$hooks = array( self::BATCH_HOOK, self::POST_HOOK, self::MAINT_HOOK, self::MANUAL_HOOK, 'beacon_pull_drafts' );
			// Core's cron array cache is not a durable cancellation receipt.
			wp_cache_delete( 'cron', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			foreach ( $hooks as $hook ) {
				$result = wp_unschedule_hook( $hook, true );
				if ( is_wp_error( $result ) || false === $result || ! is_int( $result ) || $result < 0 ) {
					return new WP_Error( 'beacon_queue_cleanup_failed', __( 'Beacon scheduled work could not be cleared safely. The local connection change was not committed.', 'mantar-beacon-answer-readiness' ) );
				}
			}
			$raw  = beacon()->local_store->raw( 'cron' );
			$cron = null === $raw ? array() : maybe_unserialize( $raw );
			if ( '' !== $wpdb->last_error || ! is_array( $cron ) ) {
				return new WP_Error( 'beacon_queue_cleanup_failed', __( 'Beacon could not verify the scheduled event list.', 'mantar-beacon-answer-readiness' ) );
			}
			foreach ( $cron as $events ) {
				if ( is_array( $events ) && array_intersect( $hooks, array_keys( $events ) ) ) {
					return new WP_Error( 'beacon_queue_cleanup_failed', __( 'Beacon scheduled work remains registered. The local connection change was not committed.', 'mantar-beacon-answer-readiness' ) );
				}
			}
			if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
				foreach ( $hooks as $hook ) {
					// Post actions historically may use another group; preserve that
					// cancellation scope, without cancelling another group's batches.
					$group  = self::POST_HOOK === $hook ? null : self::GROUP;
					$result = $this->cancel_pending_actions( $hook, $group );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
			}
			delete_transient( self::LOCK );
			foreach ( array( '_transient_' . self::LOCK, '_transient_timeout_' . self::LOCK ) as $name ) {
				if ( ! beacon()->local_store->delete_option_verified( $name ) ) {
					return new WP_Error( 'beacon_queue_cleanup_failed', __( 'Beacon import scheduling state could not be cleared safely.', 'mantar-beacon-answer-readiness' ) );
				}
			}
			return true;
		};
		return $connection->lifecycle_locked( $admitted ) ? $clear() : $connection->with_admission( $admitted, $clear );
	}

	/**
	 * Cancel a finite set of pending actions through the supported store API and
	 * verify no pending action remains. The public bulk helper returns void and
	 * some stores loop indefinitely on a failed write, so it is not a receipt.
	 *
	 * @param string      $hook Exact Beacon hook.
	 * @param string|null $group Exact group, or null for legacy post actions.
	 * @return true|WP_Error Verified pending-action cancellation only.
	 */
	private function cancel_pending_actions( $hook, $group ) {
		global $wpdb;
		$query = array(
			'hook'     => $hook,
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 100,
			'orderby'  => 'action_id',
			'order'    => 'ASC',
		);
		if ( null !== $group ) {
			$query['group'] = $group;
		}
		try {
			$store = ActionScheduler::store();
			// Admit a finite work budget from the actual pending snapshot, not an
			// arbitrary ceiling that rolls back every retry of a larger backlog.
			// Racing producers cannot extend this request indefinitely; if matching
			// work remains at the final read, the local lifecycle still fails closed.
			$count = $store->query_actions( $query, 'count' );
			if ( '' !== $wpdb->last_error || ( ! is_int( $count ) && ! is_string( $count ) ) || ! preg_match( '/^(0|[1-9][0-9]*)$/', (string) $count ) ) {
				return $this->cancellation_failed();
			}
			$budget = (int) $count;
			if ( $budget < 0 || (string) $budget !== (string) $count ) {
				return $this->cancellation_failed();
			}
			while ( $budget > 0 ) {
				$query['per_page'] = min( 100, $budget );
				$ids               = $store->query_actions( $query );
				if ( '' !== $wpdb->last_error || ! is_array( $ids ) || count( $ids ) > $query['per_page'] ) {
					return $this->cancellation_failed();
				}
				if ( ! $ids ) {
					break;
				}
				$budget -= count( $ids );
				foreach ( $ids as $id ) {
					// Leave actions observed already running alone. A native pending
					// cancellation cannot unexecute IO admitted by a racing runner.
					$status = $store->get_status( $id );
					if ( '' !== $wpdb->last_error ) {
						return $this->cancellation_failed();
					}
					if ( ActionScheduler_Store::STATUS_PENDING !== $status ) {
						continue;
					}
					$store->cancel_action( $id );
					if ( '' !== $wpdb->last_error ) {
						return $this->cancellation_failed();
					}
					$status = $store->get_status( $id );
					if ( '' !== $wpdb->last_error || ActionScheduler_Store::STATUS_PENDING === $status ) {
						return $this->cancellation_failed();
					}
				}
			}
			// Even an exactly-full final page needs a last absence check.
			$query['per_page'] = 1;
			$remaining         = $store->query_actions( $query );
			if ( '' === $wpdb->last_error && is_array( $remaining ) && ! $remaining ) {
				return true;
			}
		} catch ( Throwable $error ) {
			// Store-specific failures are actionable, not successful void returns.
			return $this->cancellation_failed();
		}
		return $this->cancellation_failed();
	}

	/**
	 * A failed or unverified pending-action cancellation aborts local cleanup.
	 *
	 * @return WP_Error Actionable cleanup error without remote-cancellation claims.
	 */
	private function cancellation_failed() {
		return new WP_Error( 'beacon_queue_cleanup_failed', __( 'Beacon pending actions remain or cancellation could not be verified. The local connection change was not committed.', 'mantar-beacon-answer-readiness' ) );
	}

	/**
	 * Forget import progress.
	 *
	 * @return true|WP_Error Whether durable absence is verified.
	 */
	public function reset_state() {
		$connection = beacon()->connection;
		$admitted   = $connection->admission();
		$clear      = static function () {
			return beacon()->local_store->delete_option_verified( self::STATE_OPTION ) ? true : new WP_Error( 'beacon_import_storage_failed', __( 'Beacon import progress could not be cleared safely.', 'mantar-beacon-answer-readiness' ) );
		};
		return $connection->lifecycle_locked( $admitted ) ? $clear() : $connection->with_admission( $admitted, $clear );
	}

	/**
	 * Import progress.
	 *
	 * @return array
	 */
	public function state() {
		$raw   = beacon()->connection->raw_option( self::STATE_OPTION );
		$state = null === $raw ? array() : maybe_unserialize( $raw );
		if ( ! is_array( $state ) || empty( $state ) || empty( $state['connection_id'] ) || beacon()->connection->connection_id() !== $state['connection_id'] ) {
			return array( 'status' => '' );
		}
		return array_merge(
			array(
				'status'       => '',
				'cursor'       => 0,
				'total'        => 0,
				'processed'    => 0,
				'sent'         => 0,
				'skipped'      => 0,
				'attempts'     => 0,
				'error'        => '',
				'error_code'   => '',
				'retry_at'     => 0,
				'restarts'     => 0,
				'restarted_at' => 0,
				'started_at'   => 0,
				'updated_at'   => 0,
				'finished_at'  => 0,
			),
			$state
		);
	}

	/**
	 * Save progress with autoload off.
	 *
	 * @param array $state State.
	 * @return bool Whether the exact state is durably stored for the current connection.
	 */
	private function save_state( array $state ) {
		if ( isset( $state['connection_id'] ) && beacon()->connection->connection_id() !== $state['connection_id'] ) {
			return false;
		}
		$connection = beacon()->connection;
		$generation = $connection->generation();
		$before     = $connection->raw_option( self::STATE_OPTION );
		return $connection->compare_exchange_option( self::STATE_OPTION, $before, $state, $generation )
			&& $connection->raw_option( self::STATE_OPTION ) === maybe_serialize( $state );
	}

	/**
	 * Describe progress in words.
	 *
	 * @param array $state State.
	 * @return string
	 */
	public function describe_state( array $state ) {
		switch ( isset( $state['status'] ) ? $state['status'] : '' ) {
			case 'running':
				return $this->describe_running( $state );
			case 'done':
				$message = sprintf(
					/* translators: 1: pages sent, 2: pages unchanged, 3: date and time. */
					__( 'Last import finished %3$s: %1$s sent, %2$s unchanged.', 'mantar-beacon-answer-readiness' ),
					number_format_i18n( (int) $state['sent'] ),
					number_format_i18n( (int) $state['skipped'] ),
					beacon_format_time( $state['finished_at'] )
				);
				if ( ! empty( $state['oversized'] ) ) {
					/* translators: %s: number of pages larger than the snapshot limit. */
					$message .= ' ' . sprintf( _n( '%s page exceeded the size limit and was skipped.', '%s pages exceeded the size limit and were skipped.', $state['oversized'], 'mantar-beacon-answer-readiness' ), number_format_i18n( $state['oversized'] ) );
				}
				return $message;
			case 'failed':
			case 'stopped':
				/* translators: %s: error message. */
				return sprintf( __( 'The last import stopped: %s', 'mantar-beacon-answer-readiness' ), $state['error'] );
			default:
				return __( 'No pages have been sent yet.', 'mantar-beacon-answer-readiness' );
		}
	}

	/**
	 * Progress, the last error with its retry time, and any restart, in words.
	 *
	 * @param array $state Running state.
	 * @return string
	 */
	private function describe_running( array $state ) {
		$total = max( (int) $state['total'], (int) $state['processed'] );
		if ( $total > 0 ) {
			$text = sprintf(
				/* translators: 1: pages checked, 2: pages to check, 3: pages sent, 4: pages unchanged. */
				__( 'Sending pages to Beacon: %1$s of %2$s pages checked, %3$s sent, %4$s unchanged.', 'mantar-beacon-answer-readiness' ),
				number_format_i18n( (int) $state['processed'] ),
				number_format_i18n( $total ),
				number_format_i18n( (int) $state['sent'] ),
				number_format_i18n( (int) $state['skipped'] )
			);
		} else {
			$text = sprintf(
				/* translators: 1: pages sent, 2: pages unchanged. */
				__( 'Sending pages to Beacon: %1$s sent, %2$s unchanged.', 'mantar-beacon-answer-readiness' ),
				number_format_i18n( (int) $state['sent'] ),
				number_format_i18n( (int) $state['skipped'] )
			);
		}
		if ( '' !== (string) $state['error'] && (int) $state['retry_at'] > 0 ) {
			/* translators: 1: error message, 2: date and time of the next try. */
			$text .= ' ' . sprintf( __( 'Last try failed: %1$s Beacon tries again %2$s.', 'mantar-beacon-answer-readiness' ), $state['error'], beacon_format_time( $state['retry_at'] ) );
		} elseif ( '' !== (string) $state['error'] ) {
			/* translators: %s: error message. */
			$text .= ' ' . sprintf( __( 'Last try failed: %s', 'mantar-beacon-answer-readiness' ), $state['error'] );
		}
		if ( (int) $state['restarted_at'] > 0 ) {
			/* translators: %s: date and time. */
			$text .= ' ' . sprintf( __( 'Restarted %s after it stopped moving.', 'mantar-beacon-answer-readiness' ), beacon_format_time( $state['restarted_at'] ) );
		}
		return $text;
	}
}
