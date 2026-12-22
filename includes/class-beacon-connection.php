<?php
/**
 * Stores the Beacon connection: the connection key, the webhook secret used to
 * verify pushes, the workspace details and the admin's content consent.
 *
 * Every option is stored with autoload off. The key and secret are encrypted
 * at rest with a key derived from this site's secret salts, so a database dump
 * alone does not reveal them. If the salts change, the stored key can no longer
 * be read and the settings screen asks the admin to reconnect.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connection storage.
 */
class Beacon_Connection {

	const OPTION         = 'beacon_connection';
	const CONSENT_OPTION = 'beacon_consent';

	/**
	 * Bumped when the meaning of consent changes, so admins are asked again.
	 */
	const CONSENT_VERSION = 1;

	/**
	 * Decrypted credentials for this request.
	 *
	 * @var array|null
	 */
	private $credentials = null;
	/**
	 * Generation captured when a webhook was authenticated.
	 *
	 * @var string|null
	 */
	private $webhook_generation = null;
	/**
	 * Whether this instance holds the lifecycle transaction.
	 *
	 * @var bool
	 */
	private $lifecycle_lock = false;
	/**
	 * Site whose connection row is held by the lifecycle transaction.
	 *
	 * @var int|null
	 */
	private $lifecycle_blog = null;

	/** Capture one uncached, blog-bound baseline BEFORE any remote lifecycle IO. */
	public function admission() {
		$raw    = $this->raw_option( self::OPTION );
		$record = null === $raw ? array() : maybe_unserialize( $raw );
		$record = is_array( $record ) ? $record : array();
		return array(
			'raw'        => $raw,
			'record'     => $record,
			'generation' => $this->generation( $record ),
			'blog_id'    => get_current_blog_id(),
		);
	}

	/**
	 * Verify the original site and exact uncached connection bytes.
	 *
	 * @param array $admitted Captured lifecycle baseline.
	 * @return bool
	 */
	public function admission_is_current( array $admitted ) {
		return isset( $admitted['blog_id'], $admitted['generation'] ) && array_key_exists( 'raw', $admitted ) && get_current_blog_id() === (int) $admitted['blog_id'] && $this->raw_option( self::OPTION ) === $admitted['raw'];
	}

	/**
	 * For inline follow-up effects only; never admits a nested lifecycle write.
	 *
	 * @param array $admitted Captured lifecycle baseline.
	 * @return bool
	 */
	public function lifecycle_locked( array $admitted ) {
		return $this->lifecycle_lock && get_current_blog_id() === $this->lifecycle_blog && $this->admission_is_current( $admitted );
	}

	/**
	 * Hold the stable per-blog lifecycle row through mutation AND cleanup,
	 * then read the admitted connection. Absence never relies on a gap lock.
	 *
	 * @param array    $admitted Captured lifecycle baseline.
	 * @param callable $callback Local mutation and cleanup, with no remote IO.
	 * @return true|WP_Error
	 */
	public function with_admission( array $admitted, $callback ) {
		if ( $this->lifecycle_lock ) {
			return new WP_Error( 'beacon_connection_busy', __( 'A Beacon connection change is already in progress. Retry after it finishes.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( ! class_exists( 'Beacon_Local_Store' ) ) {
			require_once __DIR__ . '/class-beacon-local-store.php';
		}
		$store = function_exists( 'beacon' ) ? beacon()->local_store : new Beacon_Local_Store();
		if ( ! $store->begin() ) {
			return new WP_Error( 'beacon_connection_storage_failed', __( 'Beacon needs transactional storage before changing this connection.', 'mantar-beacon-answer-readiness' ) );
		}
		$this->lifecycle_blog = get_current_blog_id();
		try {
			if ( ! $store->lock_lifecycle() ) {
				return new WP_Error( 'beacon_connection_storage_failed', __( 'The Beacon connection lifecycle could not be locked safely. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
			}
			$this->lifecycle_lock = true;
			global $wpdb;
			$locked = $store->raw( self::OPTION );
			if ( '' !== $wpdb->last_error ) {
				return new WP_Error( 'beacon_connection_storage_failed', __( 'The Beacon connection could not be read safely.', 'mantar-beacon-answer-readiness' ) );
			}
			if ( ! isset( $admitted['blog_id'], $admitted['generation'] ) || ! array_key_exists( 'raw', $admitted ) || get_current_blog_id() !== (int) $admitted['blog_id'] || $locked !== $admitted['raw'] ) {
				return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
			}
			$result = call_user_func( $callback );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( get_current_blog_id() !== $this->lifecycle_blog ) {
				return new WP_Error( 'beacon_connection_changed', __( 'The WordPress site changed during this Beacon operation. Retry on the original site.', 'mantar-beacon-answer-readiness' ) );
			}
			if ( false === $result || ! $store->commit() ) {
				return new WP_Error( 'beacon_connection_storage_failed', __( 'The Beacon connection change could not be committed safely.', 'mantar-beacon-answer-readiness' ) );
			}
			return true;
		} catch ( Throwable $error ) {
			return new WP_Error( 'beacon_connection_storage_failed', __( 'The Beacon connection change failed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
		} finally {
			if ( $store->in_transaction() ) {
				$store->rollback();
			}
			$this->lifecycle_lock = false;
			$this->lifecycle_blog = null;
			$this->credentials    = null;
			// WP option caches are not transactional, including rolled-back consent/work.
			foreach ( array( self::OPTION, self::CONSENT_OPTION, 'beacon_import_state', 'beacon_manual_selection_state', 'beacon_readiness_last', 'beacon_report_queue', 'beacon_unpublish_queue', 'beacon_last_push', 'beacon_api_retry_after', 'cron', 'alloptions', 'notoptions' ) as $name ) {
				wp_cache_delete( $name, 'options' );
			}
		}
	}

	/**
	 * Forget per-request caches.
	 */
	public function reset() {
		$this->credentials        = null;
		$this->webhook_generation = null;
	}

	/**
	 * The stored connection record (without credentials).
	 *
	 * @return array
	 */
	public function get() {
		$raw    = $this->raw_option( self::OPTION );
		$record = null === $raw ? array() : maybe_unserialize( $raw );
		return is_array( $record ) ? $record : array();
	}

	/**
	 * Read directly from the active blog's database, never an object-cache replica.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	public function raw_option( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live database bytes, not an object-cache replica, are the lifecycle authority.
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}

	/**
	 * Stable identity for legacy encrypted records; new saves always mint a UUID.
	 *
	 * @param array|null $record Stored connection, or null to read it.
	 * @return string
	 */
	public function generation( $record = null ) {
		$record = null === $record ? $this->get() : $record;
		if ( ! $record ) {
			return '';
		}
		return ! empty( $record['generation'] ) ? (string) $record['generation'] : hash( 'sha256', get_current_blog_id() . ':' . wp_json_encode( array( $record['connection_id'] ?? '', $record['domain'] ?? '', $record['credentials'] ?? '' ) ) );
	}

	/**
	 * Whether the admitted generation is still current.
	 *
	 * @param string $generation Admitted generation.
	 * @return bool
	 */
	public function is_current( $generation ) {
		return hash_equals( (string) $generation, $this->generation() );
	}

	/**
	 * Atomic byte-CAS, optionally fenced by the live connection in the same SQL.
	 *
	 * @param string      $name Option name.
	 * @param string|null $before Expected serialized bytes, or null if absent.
	 * @param mixed       $value New value.
	 * @param string|null $generation Optional admitted generation.
	 * @return bool
	 */
	public function compare_exchange_option( $name, $before, $value, $generation = null ) {
		global $wpdb;
		$serialized     = maybe_serialize( $value );
		$connection_raw = $this->raw_option( self::OPTION );
		if ( null !== $generation && ( null === $connection_raw || ! $this->is_current( $generation ) ) ) {
			return false;
		}
		if ( null !== $before && $before === $serialized ) {
			return $this->raw_option( $name ) === $before && ( null === $generation || $this->is_current( $generation ) );
		}
		if ( null === $before ) {
			$sql = null === $generation
				? $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $serialized )
				: $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) SELECT %s, %s, 'no' FROM {$wpdb->options} AS connection_row WHERE connection_row.option_name = %s AND BINARY connection_row.option_value = BINARY %s", $name, $serialized, self::OPTION, $connection_raw );
		} elseif ( null === $generation ) {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND BINARY option_value = BINARY %s", $serialized, $name, $before );
		} else {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->options} AS cached INNER JOIN {$wpdb->options} AS connection_row ON connection_row.option_name = %s SET cached.option_value = %s, cached.autoload = 'no' WHERE cached.option_name = %s AND BINARY cached.option_value = BINARY %s AND BINARY connection_row.option_value = BINARY %s", self::OPTION, $serialized, $name, $before, $connection_raw );
		}
		$changed = 1 === $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Every branch prepares all values above; this CAS is atomic and invalidates option caches below.
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		return $changed;
	}

	/** Kept on this request so a push authenticated before rotation cannot store new readiness. */
	public function webhook_generation() {
		return $this->webhook_generation;
	}

	/**
	 * Enforce the stored site's exact normalized host.
	 *
	 * @param array $record Stored connection.
	 * @return bool
	 */
	private function host_matches( array $record ) {
		// Also works during inactive-plugin uninstall, where helpers are not loaded.
		$normalize = static function ( $host ) {
			$host = trim( (string) $host );
			if ( false !== strpos( $host, '://' ) ) {
				$host = (string) wp_parse_url( $host, PHP_URL_HOST );
			}
			$host = rtrim( preg_replace( '/:\\d+$/', '', strtolower( $host ) ), '.' );
			return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		};
		$domain    = $normalize( $record['domain'] ?? '' );
		return '' !== $domain && hash_equals( $domain, $normalize( home_url() ) );
	}

	/** Snapshot the key and generation together, with an actionable local error. */
	public function request_context() {
		$admitted = $this->admission();
		$record   = $admitted['record'];
		if ( ! $record ) {
			return new WP_Error( 'beacon_not_connected', __( 'This site is not connected to Beacon.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( ! $this->host_matches( $record ) ) {
			return new WP_Error( 'beacon_domain_drift', __( 'This site address no longer matches its Beacon connection. Reconnect with a key for this exact website.', 'mantar-beacon-answer-readiness' ) );
		}
		$credentials = $this->credentials( $record );
		if ( empty( $credentials['key'] ) ) {
			return new WP_Error( 'beacon_credentials_unreadable', __( 'Beacon credentials cannot be securely read. Enable authenticated encryption and reconnect this site; changed salts or legacy hex credentials require a new connection.', 'mantar-beacon-answer-readiness' ) );
		}
		return array_merge(
			$admitted,
			array(
				'key'   => (string) $credentials['key'],
				'state' => $record['state'] ?? '',
			)
		);
	}

	/**
	 * Require authenticated encryption before a remote connection mutation.
	 *
	 * @return true|WP_Error
	 */
	public function storage_preflight() {
		$result = $this->encrypt( '{}' );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Save a connection. Accepts key and webhook_secret in plain text and
	 * encrypts them.
	 *
	 * @param array         $data connection_id, domain, workspace, key, webhook_secret, connected_by.
	 * @param array|null    $admitted Captured pre-HTTP baseline.
	 * @param callable|null $after Follow-up local effects inside the transaction.
	 * @return true|WP_Error Callers must stop before granting consent or scheduling import on failure.
	 */
	public function save( array $data, $admitted = null, $after = null ) {
		$admitted = null === $admitted ? $this->admission() : $admitted;
		if ( ! is_array( $admitted ) || ! $this->admission_is_current( $admitted ) ) {
			return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
		}
		$before          = $admitted['raw'];
		$existing        = null === $before ? array() : maybe_unserialize( $before );
		$existing        = is_array( $existing ) ? $existing : array();
		$connection_id   = isset( $data['connection_id'] ) ? (string) $data['connection_id'] : ( isset( $existing['connection_id'] ) ? $existing['connection_id'] : '' );
		$same_connection = isset( $existing['connection_id'] ) && (string) $existing['connection_id'] === (string) $connection_id;
		// A replacement connection starts a new date; metadata updates and rotations do not.
		$record = array(
			'connection_id' => $connection_id,
			'domain'        => isset( $data['domain'] ) ? beacon_normalize_host( $data['domain'] ) : ( isset( $existing['domain'] ) ? $existing['domain'] : '' ),
			'workspace'     => isset( $data['workspace'] ) ? sanitize_text_field( $data['workspace'] ) : ( isset( $existing['workspace'] ) ? $existing['workspace'] : '' ),
			'connected_at'  => $same_connection && isset( $existing['connected_at'] ) ? $existing['connected_at'] : time(),
			'connected_by'  => isset( $data['connected_by'] ) ? (int) $data['connected_by'] : ( isset( $existing['connected_by'] ) ? (int) $existing['connected_by'] : 0 ),
			'rotated_at'    => isset( $data['rotated_at'] ) ? (int) $data['rotated_at'] : ( isset( $existing['rotated_at'] ) ? (int) $existing['rotated_at'] : 0 ),
			'push_enabled'  => isset( $data['push_enabled'] ) ? true === $data['push_enabled'] : ( isset( $existing['push_enabled'] ) ? true === $existing['push_enabled'] : false ),
			'state'         => 'active',
			'generation'    => wp_generate_uuid4(),
		);
		if ( ! $this->host_matches( $record ) ) {
			return new WP_Error( 'beacon_domain_drift', __( 'Reconnect with a Beacon key for this exact website address.', 'mantar-beacon-answer-readiness' ) );
		}

		$previous    = $this->credentials( $existing );
		$credentials = array(
			'key'            => isset( $data['key'] ) ? (string) $data['key'] : ( $previous['key'] ?? '' ),
			'webhook_secret' => isset( $data['webhook_secret'] ) ? (string) $data['webhook_secret'] : ( $previous['webhook_secret'] ?? '' ),
		);
		if ( '' === $credentials['key'] || '' === $credentials['webhook_secret'] ) {
			return new WP_Error( 'beacon_credentials_unreadable', __( 'Reconnect to replace unreadable Beacon credentials.', 'mantar-beacon-answer-readiness' ) );
		}
		$record['credentials'] = $this->encrypt( wp_json_encode( $credentials ) );
		if ( is_wp_error( $record['credentials'] ) ) {
			return $record['credentials'];
		}
		return $this->with_admission(
			$admitted,
			function () use ( $before, $record, $after ) {
				if ( ! $this->compare_exchange_option( self::OPTION, $before, $record ) ) {
					return new WP_Error( 'beacon_connection_storage_failed', __( 'The Beacon connection changed or could not be saved securely. Refresh and reconnect.', 'mantar-beacon-answer-readiness' ) );
				}
				$this->credentials = null;
				$result            = null === $after ? true : call_user_func( $after );
				if ( is_wp_error( $result ) || false === $result ) {
					return $result;
				}
				return $this->raw_option( self::OPTION ) === maybe_serialize( $record );
			}
		);
	}

	/**
	 * Remove the connection and consent.
	 *
	 * @param array|null    $admitted Captured pre-HTTP baseline.
	 * @param callable|null $after Follow-up cleanup while the original row is locked.
	 * @return true|WP_Error
	 */
	public function clear( $admitted = null, $after = null ) {
		$admitted = null === $admitted ? $this->admission() : $admitted;
		return $this->with_admission(
			$admitted,
			function () use ( $admitted, $after ) {
				// Cleanup while the admitted row still exists and remains locked.
				if ( null !== $after ) {
					$result = call_user_func( $after );
					if ( is_wp_error( $result ) || false === $result ) {
						return $result;
					}
				}
				$store = beacon()->local_store;
				if ( ! $store->delete_option_verified( self::CONSENT_OPTION ) || ! $store->delete_option_verified( 'beacon_api_retry_after' ) ) {
					return false;
				}
				delete_transient( 'beacon_api_retry_after' );
				if ( ! $store->delete_option_verified( '_transient_beacon_api_retry_after' ) || ! $store->delete_option_verified( '_transient_timeout_beacon_api_retry_after' ) ) {
					return false;
				}
				if ( null !== $admitted['raw'] ) {
					global $wpdb;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Compare-and-delete under the lifecycle lock; its transaction invalidates caches on completion.
					$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = BINARY %s", self::OPTION, $admitted['raw'] ) );
					if ( 1 !== $removed ) {
						return false;
					}
				}
				return true;
			}
		);
	}

	/**
	 * Whether a usable key is stored.
	 *
	 * @return bool
	 */
	public function is_connected() {
		return '' !== $this->key();
	}

	/**
	 * Whether Beacon has rejected the stored key (revoked or rotated elsewhere).
	 *
	 * @return bool
	 */
	public function is_rejected() {
		$record = $this->get();
		return isset( $record['state'] ) && 'rejected' === $record['state'];
	}

	/**
	 * Mark the key as rejected by Beacon.
	 *
	 * @param string|null $generation Admitted generation.
	 * @return bool
	 */
	public function mark_rejected( $generation = null ) {
		$admitted = $this->admission();
		$before   = $admitted['raw'];
		$record   = null === $before ? array() : maybe_unserialize( $before );
		if ( ! is_array( $record ) || ! $record || null === $generation || ! hash_equals( (string) $generation, $this->generation( $record ) ) ) {
			return false;
		}
		$record['state'] = 'rejected';
		$write           = function () use ( $before, $record ) {
			return $this->compare_exchange_option( self::OPTION, $before, $record );
		};
		return $this->lifecycle_locked( $admitted ) ? $write() : true === $this->with_admission( $admitted, $write );
	}

	/**
	 * Whether a connection exists but its key can no longer be decrypted (salts changed).
	 *
	 * @return bool
	 */
	public function needs_reconnect() {
		$record = $this->get();
		return ! empty( $record['credentials'] ) && '' === $this->key();
	}

	/**
	 * The connection key, or ''.
	 *
	 * @return string
	 */
	public function key() {
		$credentials = $this->credentials();
		return isset( $credentials['key'] ) ? (string) $credentials['key'] : '';
	}

	/**
	 * The webhook secret for push signatures, or ''.
	 *
	 * @return string
	 */
	public function webhook_secret() {
		$record      = $this->get();
		$credentials = $this->credentials( $record );
		if ( ! empty( $credentials['webhook_secret'] ) ) {
			$this->webhook_generation = $this->generation( $record );
		}
		return isset( $credentials['webhook_secret'] ) ? (string) $credentials['webhook_secret'] : '';
	}

	/**
	 * Whether Beacon confirmed a usable push address (independent of its secret).
	 *
	 * @return bool
	 */
	public function push_enabled() {
		$record = $this->get();
		return isset( $record['push_enabled'] ) && true === $record['push_enabled'];
	}

	/**
	 * Best-effort revocation, also usable when the plugin is inactive at uninstall.
	 * Uses this instance's credentials so switching blogs cannot reuse another key.
	 *
	 * @param array|null $admitted Captured pre-HTTP baseline.
	 * @return array|WP_Error|null HTTP response, or null without a key.
	 */
	public function revoke_remote( $admitted = null ) {
		$admitted = null === $admitted ? $this->admission() : $admitted;
		if ( ! $this->admission_is_current( $admitted ) ) {
			return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
		}
		$credentials = $this->credentials( $admitted['record'] );
		$key         = $credentials['key'] ?? '';
		if ( '' === $key ) {
			return null;
		}
		$api = new Beacon_Api_Client();
		return wp_remote_post(
			$api->base_url() . '/api/beacon/plugin/connection/revoke',
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $key,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'        => wp_json_encode( array( 'platform' => 'wordpress' ) ),
			)
		);
	}

	/**
	 * The key with everything but its prefix and last four characters hidden.
	 *
	 * @return string
	 */
	public function masked_key() {
		$key = $this->key();
		if ( '' === $key ) {
			return '';
		}
		return 'bpk_…' . substr( $key, -4 );
	}

	/**
	 * Beacon's connection ID.
	 *
	 * @return string
	 */
	public function connection_id() {
		$record = $this->get();
		return isset( $record['connection_id'] ) ? (string) $record['connection_id'] : '';
	}

	/**
	 * The workspace domain Beacon confirmed.
	 *
	 * @return string
	 */
	public function domain() {
		$record = $this->get();
		return isset( $record['domain'] ) ? (string) $record['domain'] : '';
	}

	/**
	 * The workspace name Beacon reported.
	 *
	 * @return string
	 */
	public function workspace() {
		$record = $this->get();
		return isset( $record['workspace'] ) ? (string) $record['workspace'] : '';
	}

	/**
	 * Record the admin's consent to send published content to Beacon.
	 *
	 * @param int           $user_id User who consented.
	 * @param array|null    $admitted Captured lifecycle baseline.
	 * @param callable|null $after Follow-up local effects inside the transaction.
	 * @return true|WP_Error
	 */
	public function give_consent( $user_id, $admitted = null, $after = null ) {
		$admitted = null === $admitted ? $this->admission() : $admitted;
		$write    = function () use ( $user_id, $admitted, $after ) {
			$value  = array(
				'given_at' => time(),
				'user_id'  => (int) $user_id,
				'version'  => self::CONSENT_VERSION,
			);
			$before = $this->raw_option( self::CONSENT_OPTION );
			if ( ! $this->compare_exchange_option( self::CONSENT_OPTION, $before, $value, $admitted['generation'] ) ) {
				return new WP_Error( 'beacon_consent_storage_failed', __( 'Beacon consent could not be saved safely.', 'mantar-beacon-answer-readiness' ) );
			}
			return null === $after ? true : call_user_func( $after );
		};
		return $this->lifecycle_locked( $admitted ) ? $write() : $this->with_admission( $admitted, $write );
	}

	/**
	 * Withdraw consent. The key stays; no page content is sent until consent is given again.
	 *
	 * @param array|null    $admitted Captured lifecycle baseline.
	 * @param callable|null $after Follow-up local effects inside the transaction.
	 * @return true|WP_Error
	 */
	public function withdraw_consent( $admitted = null, $after = null ) {
		$admitted = null === $admitted ? $this->admission() : $admitted;
		$remove   = function () use ( $after ) {
			if ( ! beacon()->local_store->delete_option_verified( self::CONSENT_OPTION ) ) {
				return new WP_Error( 'beacon_consent_storage_failed', __( 'Beacon consent could not be withdrawn safely.', 'mantar-beacon-answer-readiness' ) );
			}
			return null === $after ? true : call_user_func( $after );
		};
		return $this->lifecycle_locked( $admitted ) ? $remove() : $this->with_admission( $admitted, $remove );
	}

	/**
	 * The consent record, or an empty array.
	 *
	 * @return array
	 */
	public function consent() {
		$raw     = $this->raw_option( self::CONSENT_OPTION );
		$consent = null === $raw ? array() : maybe_unserialize( $raw );
		return is_array( $consent ) ? $consent : array();
	}

	/**
	 * Whether current consent exists.
	 *
	 * @return bool
	 */
	public function has_consent() {
		$consent = $this->consent();
		return ! empty( $consent['given_at'] ) && isset( $consent['version'] ) && (int) $consent['version'] >= self::CONSENT_VERSION;
	}

	/**
	 * Whether page content may be sent: connected, key accepted, consent given.
	 *
	 * @return bool
	 */
	public function can_send_content() {
		return $this->is_connected() && ! $this->is_rejected() && $this->has_consent();
	}

	/**
	 * Write an option with autoload off, whether or not it exists yet.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 */
	private function write_option( $name, $value ) {
		if ( false === get_option( $name, false ) ) {
			add_option( $name, $value, '', false );
			return;
		}
		update_option( $name, $value, false );
	}

	/**
	 * Decrypted credentials.
	 *
	 * @param array|null $record Stored connection, or null to read it.
	 * @return array
	 */
	private function credentials( $record = null ) {
		$record = null === $record ? $this->get() : $record;
		if ( ! $this->host_matches( $record ) ) {
			return array();
		}
		try {
			$plain = empty( $record['credentials'] ) ? '' : $this->decrypt( (string) $record['credentials'] );
		} catch ( Throwable $error ) {
			$plain = '';
		}
		$data = '' === $plain ? array() : json_decode( $plain, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * The 32-byte encryption key, derived from this site's salts.
	 *
	 * @return string
	 */
	private function secret_key() {
		return hash_hmac( 'sha256', 'beacon-credentials-v1', wp_salt( 'secure_auth' ), true );
	}

	/**
	 * Encrypt a string for storage.
	 *
	 * @param string $plain Plain text.
	 * @return string|WP_Error
	 */
	protected function encrypt( $plain ) {
		try {
			if ( function_exists( 'sodium_crypto_secretbox' ) ) {
				$nonce = random_bytes( 24 );
				return 'sodium:' . bin2hex( $nonce . sodium_crypto_secretbox( $plain, $nonce, $this->secret_key() ) );
			}
			if ( function_exists( 'openssl_encrypt' ) ) {
				$iv     = random_bytes( 12 );
				$tag    = '';
				$cipher = openssl_encrypt( $plain, 'aes-256-gcm', $this->secret_key(), OPENSSL_RAW_DATA, $iv, $tag );
				if ( false !== $cipher && 16 === strlen( $tag ) ) {
					return 'gcm:' . bin2hex( $iv . $tag . $cipher );
				}
			}
		} catch ( Throwable $error ) {
			return new WP_Error( 'beacon_crypto_failed', __( 'Beacon could not encrypt credentials. Check this server’s authenticated-encryption support and reconnect.', 'mantar-beacon-answer-readiness' ) );
		}
		return new WP_Error( 'beacon_crypto_unavailable', __( 'Beacon requires Sodium or AES-256-GCM encryption. Enable one on this server before connecting.', 'mantar-beacon-answer-readiness' ) );
	}

	/**
	 * Decrypt a stored string.
	 *
	 * @param string $stored Stored value.
	 * @return string Plain text, or '' when it cannot be decrypted.
	 */
	private function decrypt( $stored ) {
		$parts = explode( ':', $stored, 2 );
		if ( 2 !== count( $parts ) || ! ctype_xdigit( $parts[1] ) || 0 !== strlen( $parts[1] ) % 2 ) {
			return '';
		}
		$raw = hex2bin( $parts[1] );
		if ( false === $raw ) {
			return '';
		}
		if ( 'sodium' === $parts[0] && function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $raw ) > 24 ) {
			$plain = sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), $this->secret_key() );
			return false === $plain ? '' : $plain;
		}
		if ( 'gcm' === $parts[0] && function_exists( 'openssl_decrypt' ) && strlen( $raw ) > 28 ) {
			$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $this->secret_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $plain ? '' : $plain;
		}
		// Legacy hex is plaintext, not an encrypted format. Require explicit reconnect.
		return '';
	}
}
