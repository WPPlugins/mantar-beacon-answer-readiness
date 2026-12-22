<?php
/**
 * The push receiver: POST /wp-json/beacon/v1/push.
 *
 * Beacon calls this route without a WordPress login. Every request must carry
 *   X-Beacon-Timestamp: Unix seconds, within five minutes of this server's clock
 *   X-Beacon-Signature: v1=<hex HMAC-SHA256 of "<timestamp>.<raw body>" with the webhook secret>
 * and a JSON body naming this site's connectionId and a unique dedupeKey.
 * The signature is compared with hash_equals. A dedupeKey is claimed with an
 * atomic insert, so a replayed or retried delivery is processed once.
 *
 * Existing pages receive pending suggestions. New articles are saved as drafts. Nothing is
 * published. Beacon can also be asked for drafts (pull) when pushes cannot
 * reach the site, for example behind a firewall.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Push receiver.
 */
class Beacon_Push {

	const WINDOW         = 300;
	const MAX_BODY_BYTES = 2097152;
	const CLAIM_PREFIX   = 'beacon_push_';
	const LAST_OPTION    = 'beacon_last_push';
	const TYPES          = array( 'ping', 'drafts', 'score', 'results', 'topic_page_draft', 'topic_page_draft_status' );
	const LEASE_SECONDS  = 120;
	/**
	 * Verification contexts bound to the exact admitted request objects.
	 *
	 * @var SplObjectStorage|null
	 */
	private $admissions;

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'beacon_pull_drafts', array( $this, 'pull_drafts' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'beacon_maintenance_tasks', array( $this, 'cleanup' ) );
		add_action( 'beacon_maintenance_tasks', array( $this, 'maybe_pull' ) );
	}

	/**
	 * Register the route.
	 */
	public function register_routes() {
		register_rest_route(
			Beacon_Rest::NAMESPACE_V1,
			'/push',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'verify' ),
			)
		);
	}

	/**
	 * Verify the request came from Beacon for this connection.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function verify( WP_REST_Request $request ) {
		$connection = beacon()->connection;
		$secret     = $connection->webhook_secret();
		if ( ! $connection->is_connected() || '' === $secret ) {
			return new WP_Error( 'beacon_push_not_enabled', 'This site does not accept Beacon pushes.', array( 'status' => 403 ) );
		}

		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY_BYTES ) {
			return new WP_Error( 'beacon_push_too_large', 'Request body too large.', array( 'status' => 413 ) );
		}

		$timestamp = (string) $request->get_header( 'X-Beacon-Timestamp' );
		if ( ! ctype_digit( $timestamp ) || abs( time() - (int) $timestamp ) > self::WINDOW ) {
			return new WP_Error( 'beacon_stale_timestamp', 'Missing or stale timestamp.', array( 'status' => 401 ) );
		}

		$expected = hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
		$valid    = false;
		foreach ( explode( ',', (string) $request->get_header( 'X-Beacon-Signature' ) ) as $part ) {
			$part = trim( $part );
			if ( 0 === strpos( $part, 'v1=' ) && hash_equals( $expected, strtolower( substr( $part, 3 ) ) ) ) {
				$valid = true;
			}
		}
		if ( ! $valid ) {
			return new WP_Error( 'beacon_bad_signature', 'Invalid signature.', array( 'status' => 401 ) );
		}

		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'beacon_bad_payload', 'Body is not JSON.', array( 'status' => 400 ) );
		}
		$connection_id = isset( $payload['connectionId'] ) && is_string( $payload['connectionId'] ) ? $payload['connectionId'] : '';
		if ( ! hash_equals( $connection->connection_id(), $connection_id ) ) {
			return new WP_Error( 'beacon_wrong_connection', 'This push is for a different connection.', array( 'status' => 403 ) );
		}
		$admitted = $connection->admission();
		if ( ! hash_equals( (string) $connection->webhook_generation(), $admitted['generation'] ) ) {
			return new WP_Error( 'beacon_connection_changed', 'Connection changed during push verification.', array( 'status' => 403 ) );
		}
		if ( null === $this->admissions ) {
			$this->admissions = new SplObjectStorage(); }
		$this->admissions[ $request ] = array(
			'connection' => $admitted,
			'body_hash'  => hash( 'sha256', $body ),
		);
		return true;
	}

	/**
	 * Process a verified push.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( WP_REST_Request $request ) {
		if ( null === $this->admissions || ! $this->admissions->offsetExists( $request ) ) {
			$verified = $this->verify( $request );
			if ( is_wp_error( $verified ) ) {
				return $verified; }
		}
		$verification = $this->admissions[ $request ];
		$this->admissions->offsetUnset( $request );
		$admitted = $verification['connection'];
		if ( ! beacon()->connection->admission_is_current( $admitted ) || ! hash_equals( $verification['body_hash'], hash( 'sha256', (string) $request->get_body() ) ) ) {
			return new WP_Error( 'beacon_connection_changed', 'Connection or request changed after verification.', array( 'status' => 403 ) );
		}
		$payload = json_decode( (string) $request->get_body(), true );
		$dedupe  = isset( $payload['dedupeKey'] ) && is_string( $payload['dedupeKey'] ) ? $payload['dedupeKey'] : '';
		$type    = isset( $payload['type'] ) && is_string( $payload['type'] ) ? $payload['type'] : '';
		if ( '' === $dedupe || strlen( $dedupe ) > 200 ) {
			return new WP_Error( 'beacon_bad_payload', 'A dedupeKey is required.', array( 'status' => 400 ) );
		}

		$tally = array(
			'duplicate' => false,
			'received'  => 0,
			'stored'    => 0,
			'stale'     => 0,
			'skipped'   => 0,
		);

		if ( ! in_array( $type, self::TYPES, true ) ) {
			return new WP_Error( 'beacon_unknown_type', 'Unknown push type.', array( 'status' => 400 ) );
		}
		if ( 'topic_page_draft_status' === $type ) {
			require_once __DIR__ . '/class-beacon-topic-handoff.php';
			$service = new Beacon_Topic_Handoff();
			$result  = $service->read( $payload['handoffId'] ?? '', $admitted, $payload['artifactKind'] ?? null );
			if ( ! beacon()->connection->admission_is_current( $admitted ) ) {
				return new WP_Error( 'beacon_connection_changed', 'Connection changed while reading the handoff.', array( 'status' => 403 ) );
			}
			return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'handoff' => $result ) );
		}
		$claim = $this->claim( $dedupe, $verification['body_hash'], $admitted['generation'], $admitted['record']['connection_id'] );
		if ( is_wp_error( $claim ) ) {
			return $claim; }
		if ( 'completed' === $claim['state'] ) {
			$tally['duplicate'] = true;
			if ( 'topic_page_draft' === $type ) {
				require_once __DIR__ . '/class-beacon-topic-handoff.php';
				$service = new Beacon_Topic_Handoff();
				$result  = $service->read( $payload['draft']['handoffId'] ?? '', $admitted, $payload['draft']['artifactKind'] ?? null );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$tally['handoff'] = $result;
			}
			return rest_ensure_response( $tally );
		}
		// The lease is durable before this boundary. A process death here is
		// retried after expiry; it is never mistaken for a completed ingestion.
		do_action( 'beacon_push_claimed', $request, $claim );

		$processed = beacon()->connection->with_admission(
			$admitted,
			function () use ( $payload, $type, $dedupe, $claim, $admitted, &$tally ) {
				$store = beacon()->local_store;
				$name  = $this->claim_name( $dedupe, $claim['connection_id'] );
				if ( ! $store->lock( $name, maybe_serialize( $claim ) ) ) {
					return new WP_Error( 'beacon_push_busy', 'Push ownership changed. Retry this delivery.', array( 'status' => 503 ) );
				}
				if ( 'topic_page_draft' === $type ) {
					require_once __DIR__ . '/class-beacon-topic-handoff.php';
					$service = new Beacon_Topic_Handoff();
					$result  = $service->create( isset( $payload['draft'] ) && is_array( $payload['draft'] ) ? $payload['draft'] : array(), $admitted );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$tally['handoff'] = $result;
				} elseif ( 'drafts' === $type ) {
					$drafts            = isset( $payload['drafts'] ) && is_array( $payload['drafts'] ) ? $payload['drafts'] : array();
					$tally['received'] = count( $drafts );
					foreach ( array_slice( $drafts, 0, 500 ) as $draft ) {
						$result = is_array( $draft ) ? beacon()->changes->ingest_draft( $draft ) : array( 'status' => 'skipped' );
						if ( 'retry' === $result['status'] ) {
							return new WP_Error( 'beacon_storage_failed', 'Draft storage failed. Retry this delivery.', array( 'status' => 503 ) );
						}
						$this->count( $tally, $result );
						do_action( 'beacon_push_item_ingested', $draft, $result );
					}
				} elseif ( 'score' === $type ) {
					if ( isset( $payload['readiness'] ) && is_array( $payload['readiness'] ) ) {
						$site = beacon()->readiness->store_site( $payload['readiness'], $admitted['generation'] );
						if ( ! $site || ! $this->readiness_receipt( $admitted['generation'], 'site', $site ) ) {
							return new WP_Error( 'beacon_storage_failed', 'Readiness storage failed. Retry this delivery.', array( 'status' => 503 ) );
						}
					} elseif ( ! isset( $payload['pages'] ) ) {
						beacon()->readiness->invalidate( $admitted['generation'] );
						if ( ! $this->readiness_receipt( $admitted['generation'], 'invalidated', null ) ) {
							return new WP_Error( 'beacon_storage_failed', 'Readiness invalidation failed. Retry this delivery.', array( 'status' => 503 ) );
						}
					}
				} elseif ( 'results' === $type ) {
					$results           = isset( $payload['results'] ) && is_array( $payload['results'] ) ? $payload['results'] : array();
					$tally['received'] = count( $results );
					foreach ( array_slice( $results, 0, 500 ) as $result ) {
						if ( is_array( $result ) && array_key_exists( 'lift', $result ) && isset( $result['pageId'] ) ) {
							$saved = beacon()->changes->ingest_page_result( $result );
							if ( 'retry' === $saved['status'] ) {
								return new WP_Error( 'beacon_storage_failed', 'Measurement storage failed. Retry this delivery.', array( 'status' => 503 ) );
							}
							$this->count( $tally, $saved );
						} elseif ( is_array( $result ) && isset( $result['externalId'], $result['draftId'] ) ) {
							$saved = beacon()->changes->set_result_checked( absint( $result['externalId'] ), (string) $result['draftId'], $result );
							if ( 'retry' === $saved['status'] ) {
								return new WP_Error( 'beacon_storage_failed', 'Draft result storage failed. Retry this delivery.', array( 'status' => 503 ) );
							}
							$this->count( $tally, $saved );
						} else {
							++$tally['skipped'];
						}
					}
				}
				if ( in_array( $type, array( 'drafts', 'results' ), true ) && ( ! empty( $payload['pullRequired'] ) || $tally['received'] > 500 ) ) {
					if ( ! $this->require_pull() ) {
						return new WP_Error( 'beacon_storage_failed', 'Catch-up progress could not be stored. Retry this delivery.', array( 'status' => 503 ) );
					}
				}
				if ( isset( $payload['pages'] ) && is_array( $payload['pages'] ) ) {
					$pages = beacon()->readiness->store_pages( $payload['pages'], true, $admitted['generation'] );
					foreach ( $payload['pages'] as $page ) {
						if ( is_array( $page ) && isset( $page['externalId'] ) && is_scalar( $page['externalId'] ) && preg_match( '/^[1-9][0-9]*$/', (string) $page['externalId'] ) && ! array_key_exists( (string) $page['externalId'], $pages ) ) {
							return new WP_Error( 'beacon_storage_failed', 'Page readiness storage failed. Retry this delivery.', array( 'status' => 503 ) );
						}
					}
					if ( ! $this->readiness_receipt( $admitted['generation'], 'pages', $pages ) ) {
						return new WP_Error( 'beacon_storage_failed', 'Page readiness storage failed. Retry this delivery.', array( 'status' => 503 ) );
					}
				}
				$completed                 = $claim;
				$completed['state']        = 'completed';
				$completed['completed_at'] = time();
				if ( ! $store->replace( $name, maybe_serialize( $claim ), $completed ) ) {
					return new WP_Error( 'beacon_storage_failed', 'Push completion could not be saved. Retry this delivery.', array( 'status' => 503 ) );
				}
				$before = $store->raw( self::LAST_OPTION );
				$now    = time();
				// Scalar option values are stored as SQL strings: maybe_serialize()
				// intentionally returns an integer unchanged. Compare stored bytes.
				return (string) maybe_serialize( $now ) === $before || ( null === $before ? $store->insert( self::LAST_OPTION, $now ) : $store->replace( self::LAST_OPTION, $before, $now ) );
			}
		);
		if ( is_wp_error( $processed ) ) {
			$this->release( $dedupe, $claim );
			return $processed;
		}
		return rest_ensure_response( $tally );
	}

	/**
	 * Verify canonical readiness, never a transient mirror, before completion.
	 *
	 * @param string $generation Admitted connection generation.
	 * @param string $kind Receipt kind: site, pages or invalidated.
	 * @param mixed  $value Expected canonical readiness value.
	 * @return bool Whether the durable receipt matches.
	 */
	private function readiness_receipt( $generation, $kind, $value ) {
		$raw     = beacon()->connection->raw_option( Beacon_Readiness::LAST_OPTION );
		$receipt = null === $raw ? null : maybe_unserialize( $raw );
		if ( ! is_array( $receipt ) || ( $receipt['generation'] ?? '' ) !== $generation ) {
			return false;
		}
		if ( 'invalidated' === $kind ) {
			return 0 === ( $receipt['site_expires'] ?? null ) && 0 === ( $receipt['pages_expires'] ?? null );
		}
		return isset( $receipt[ $kind ], $receipt[ $kind . '_expires' ] ) && $receipt[ $kind ] === $value && $receipt[ $kind . '_expires' ] > time();
	}

	/**
	 * Add an ingest result to the tally.
	 *
	 * @param array $tally  Tally.
	 * @param array $result Ingest result.
	 */
	private function count( array &$tally, array $result ) {
		switch ( $result['status'] ) {
			case 'stored':
				++$tally['stored'];
				break;
			case 'stale':
				++$tally['stale'];
				break;
			case 'duplicate':
				break;
			default:
				++$tally['skipped'];
		}
	}

	/**
	 * Claim a payload-bound lease or read its verified completed receipt.
	 *
	 * @param string $dedupe Dedupe key.
	 * @param string $body_hash Exact signed payload hash.
	 * @param string $generation Admitted connection generation.
	 * @param string $identity Admitted connection ID.
	 * @return array|WP_Error Owned lease, completed receipt or retryable error.
	 */
	private function claim( $dedupe, $body_hash, $generation, $identity ) {
		$store = beacon()->local_store;
		$name  = $this->claim_name( $dedupe, $identity );
		$next  = array(
			'version'       => 2,
			'token'         => wp_generate_uuid4(),
			'state'         => 'processing',
			'created_at'    => time(),
			'expires'       => time() + self::LEASE_SECONDS,
			'body_hash'     => $body_hash,
			'generation'    => $generation,
			'connection_id' => $identity,
		);
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$raw = $store->raw( $name );
			if ( null === $raw ) {
				if ( $store->insert( $name, $next ) ) {
					return $next; }
				continue;
			}
			$old = maybe_unserialize( $raw );
			if ( ! is_array( $old ) || ! isset( $old['body_hash'], $old['generation'], $old['state'], $old['expires'] ) ) {
				return new WP_Error( 'beacon_push_state_invalid', 'Push state is unreadable; retry with a new delivery key.', array( 'status' => 503 ) );
			}
			if ( ! hash_equals( $body_hash, (string) $old['body_hash'] ) ) {
				return new WP_Error( 'beacon_push_key_conflict', 'This delivery key belongs to another payload.', array( 'status' => 409 ) );
			}
			if ( 'completed' === $old['state'] ) {
				return $old; }
			if ( 'processing' !== $old['state'] ) {
				return new WP_Error( 'beacon_push_state_invalid', 'Push completion is unverified.', array( 'status' => 503 ) );
			}
			if ( $old['expires'] > time() && hash_equals( $generation, (string) $old['generation'] ) ) {
				return new WP_Error(
					'beacon_push_busy',
					'Delivery is still in progress; retry after its lease.',
					array(
						'status'      => 503,
						'retry_after' => max( 1, $old['expires'] - time() ),
					)
				);
			}
			if ( $store->replace( $name, $raw, $next ) ) {
				return $next; }
		}
		return new WP_Error( 'beacon_storage_failed', 'Push ownership could not be stored.', array( 'status' => 503 ) );
	}

	/**
	 * Release a claim so a failed delivery can be retried.
	 *
	 * @param string $dedupe Dedupe key.
	 * @param array  $claim Exact owned lease, including its admitted connection ID.
	 */
	private function release( $dedupe, array $claim ) {
		beacon()->local_store->remove( $this->claim_name( $dedupe, $claim['connection_id'] ), maybe_serialize( $claim ) );
	}

	/**
	 * The option name holding a claim.
	 *
	 * @param string      $dedupe Dedupe key.
	 * @param string|null $identity Pinned connection ID, or the current identity.
	 * @return string
	 */
	private function claim_name( $dedupe, $identity = null ) {
		$identity = null === $identity ? beacon()->connection->connection_id() : $identity;
		return self::CLAIM_PREFIX . substr( hash( 'sha256', $identity . ':' . $dedupe ), 0, 40 );
	}

	/**
	 * Delete claims older than two days (well past the five-minute replay window).
	 */
	public function cleanup() {
		$cutoff = time() - 2 * DAY_IN_SECONDS;
		$store  = beacon()->local_store;
		foreach ( $store->scan( self::CLAIM_PREFIX, 1000 ) as $row ) {
			$claim = maybe_unserialize( $row['option_value'] );
			$age   = is_array( $claim ) ? ( $claim['completed_at'] ?? $claim['created_at'] ?? time() ) : ( is_numeric( $claim ) ? (int) $claim : time() );
			if ( $age < $cutoff ) {
				$store->remove( $row['option_name'], $row['option_value'] ); }
		}
	}

	/**
	 * Hourly: pull drafts when Beacon cannot push to this site.
	 */
	public function maybe_pull() {
		$connection = beacon()->connection;
		$record     = $connection->get();
		$last_push  = (int) get_option( self::LAST_OPTION, isset( $record['connected_at'] ) ? $record['connected_at'] : 0 );
		$cursor     = beacon()->local_store->get( 'beacon_pull_cursor_' . hash( 'sha256', $connection->connection_id() ) );
		// The cursor itself survives a crash before the cron/continuation flag save.
		$resume = is_array( $cursor ) && isset( $cursor['after'] );
		if ( $connection->is_connected() && ! $connection->is_rejected() && ( $resume || get_option( 'beacon_pull_required' ) === $connection->connection_id() || ! $connection->push_enabled() || $last_push <= time() - HOUR_IN_SECONDS ) ) {
			$this->pull_drafts();
		}
	}

	/**
	 * Ask Beacon for its ranked pages and store any proposed drafts.
	 *
	 * @return array|WP_Error { stored, stale, skipped }
	 */
	public function pull_drafts() {
		$connection = beacon()->connection;
		$admitted   = $connection->admission();
		$identity   = $admitted['record']['connection_id'] ?? '';
		if ( '' === $identity || ! $connection->is_connected() || $connection->is_rejected() ) {
			return new WP_Error( 'beacon_not_connected', 'Reconnect Beacon before pulling drafts.' );
		}
		$store       = beacon()->local_store;
		$name        = 'beacon_pull_cursor_' . hash( 'sha256', $identity );
		$lock        = 'beacon_pull_lock_' . hash( 'sha256', $identity );
		$claim       = array(
			'token'      => wp_generate_uuid4(),
			'expires'    => time() + 5 * MINUTE_IN_SECONDS,
			'generation' => $admitted['generation'],
		);
		$initialized = $connection->with_admission(
			$admitted,
			function () use ( $store, $lock, $claim, $name, $admitted ) {
				$raw     = $store->raw( $lock );
				$old     = null === $raw ? null : maybe_unserialize( $raw );
				$expired = is_array( $old ) && isset( $old['expires'] ) && ( $old['expires'] < time() || ( isset( $old['generation'] ) && $old['generation'] !== $admitted['generation'] ) );
				$held    = null === $raw ? $store->insert( $lock, $claim ) : ( $expired && $store->replace( $lock, $raw, $claim ) );
				if ( ! $held ) {
					return new WP_Error( 'beacon_pull_busy', 'Another pull is in progress.' );
				}
				$cursor = $store->raw( $name );
				return null === $cursor ? $store->insert( $name, array( 'after' => null ) ) : true;
			}
		);
		if ( is_wp_error( $initialized ) ) {
			return $initialized;
		}
		try {
			$started = microtime( true );
			$total   = array(
				'received' => 0,
				'stored'   => 0,
				'stale'    => 0,
				'skipped'  => 0,
			);
			for ( $request = 0; $request < 3; ++$request ) {
				if ( microtime( true ) - $started >= 20 ) {
					break;
				}
				$raw   = $store->raw( $name );
				$state = null === $raw ? null : maybe_unserialize( $raw );
				if ( ! is_array( $state ) || ! array_key_exists( 'after', $state ) ) {
					return new WP_Error( 'beacon_cursor_failed', 'Pull progress could not be stored.' );
				}
				$after = $state['after'];
				if ( ! $connection->admission_is_current( $admitted ) ) {
					return new WP_Error( 'beacon_connection_changed', 'Connection changed before pull.' );
				}
				// Keep the same durable cursor/atomic admission with smaller complete
				// page batches. The server bounds encoded bytes without splitting drafts.
				$url      = '/api/beacon/plugin/pages?pageSize=10' . ( null === $after ? '' : '&after=' . rawurlencode( $after ) );
				$response = beacon()->api->get( $url, array( 'timeout' => 8 ) );
				if ( is_wp_error( $response ) ) {
					return $response;
				}
				if ( ! $connection->admission_is_current( $admitted ) ) {
					return new WP_Error( 'beacon_connection_changed', 'Connection changed during pull.' );
				}
				if ( ! isset( $response['pages'] ) || ! is_array( $response['pages'] ) || count( $response['pages'] ) > 10 || ! array_key_exists( 'nextCursor', $response ) ) {
					return new WP_Error( 'beacon_bad_response', 'Invalid paginated pages response.' );
				}
				$next = $response['nextCursor'];
				if ( null !== $next && ( ! is_string( $next ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $next ) || ( null !== $after && strcmp( $next, $after ) <= 0 ) ) ) {
					return new WP_Error( 'beacon_bad_cursor', 'Invalid or non-advancing pull cursor.' );
				}
				$tally = null;
				// HTTP has finished. Hold the admitted connection, exact lease and
				// cursor through ALL local ingestion and progress effects together.
				$saved = $connection->with_admission(
					$admitted,
					function () use ( $connection, $admitted, $store, $lock, $claim, $name, $raw, $next, $response, $identity, &$tally ) {
						if ( ! $store->lock( $lock, maybe_serialize( $claim ) ) || $store->raw( $name ) !== $raw ) {
							return new WP_Error( 'beacon_pull_busy', 'Pull ownership or cursor changed; retry the batch.' );
						}
						$tally = $this->ingest_pages( $response['pages'] );
						if ( is_wp_error( $tally ) ) {
							return $tally;
						}
						if ( ! $connection->admission_is_current( $admitted ) ) {
							return new WP_Error( 'beacon_connection_changed', 'Connection changed during local ingestion.' );
						}
						$cursor = array( 'after' => $next );
						if ( maybe_serialize( $cursor ) !== $raw && ! $store->replace( $name, $raw, $cursor ) ) {
							return new WP_Error( 'beacon_cursor_failed', 'Pull progress could not be saved; this batch will be replayed.' );
						}
						if ( null === $next ) {
							$nudge = $store->raw( 'beacon_pull_required' );
							if ( null !== $nudge && maybe_unserialize( $nudge ) === $identity && ! $store->remove( 'beacon_pull_required', $nudge ) ) {
								return new WP_Error( 'beacon_cursor_failed', 'Catch-up completion could not be saved.' );
							}
							return true;
						}
						return $this->require_pull();
					}
				);
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
				foreach ( $total as $key => $value ) {
					$total[ $key ] += $tally[ $key ];
				}
				if ( null === $next ) {
					return $total;
				}
			}
			return $total;
		} finally {
			// An old lease must never be removed from a different blog's table.
			if ( get_current_blog_id() === (int) $admitted['blog_id'] ) {
				$store->remove( $lock, maybe_serialize( $claim ) );
			}
		}
	}

	/** Schedule bounded continuation; maintenance also resumes after a crash. */
	private function schedule_pull() {
		if ( ! wp_next_scheduled( 'beacon_pull_drafts' ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'beacon_pull_drafts' );
		}
	}

	/**
	 * Persist the catch-up nudge before acknowledging a bounded push.
	 *
	 * @return bool Whether the nudge is durable.
	 */
	private function require_pull() {
		$store    = beacon()->local_store;
		$identity = beacon()->connection->connection_id();
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$raw = $store->raw( 'beacon_pull_required' );
			if ( ( null !== $raw && maybe_unserialize( $raw ) === $identity ) || ( null === $raw ? $store->insert( 'beacon_pull_required', $identity ) : $store->replace( 'beacon_pull_required', $raw, $identity ) ) ) {
				$this->schedule_pull();
				return true;
			}
		}
		return false;
	}

	/**
	 * Store a complete batch before its cursor advances. Duplicate replay is safe.
	 *
	 * @param array $pages Server pages.
	 * @return array|WP_Error
	 */
	private function ingest_pages( array $pages ) {
		$tally = array(
			'duplicate' => false,
			'received'  => 0,
			'stored'    => 0,
			'stale'     => 0,
			'skipped'   => 0,
		);
		foreach ( $pages as $page ) {
			if ( ! is_array( $page ) || empty( $page['externalId'] ) ) {
				continue;
			}
			if ( isset( $page['result'] ) && is_array( $page['result'] ) && array_key_exists( 'lift', $page['result'] ) ) {
				++$tally['received'];
				$wire = array(
					'pageId'     => isset( $page['id'] ) ? $page['id'] : '',
					'externalId' => $page['externalId'],
					'lift'       => $page['result']['lift'],
				);
				if ( array_key_exists( 'resultRevision', $page['result'] ) ) {
					$wire['resultRevision'] = $page['result']['resultRevision'];
				}
				$result = beacon()->changes->ingest_page_result( $wire );
				if ( 'retry' === $result['status'] ) {
					return new WP_Error( 'beacon_storage_failed', 'Measurement storage failed; the pull cursor was retained.' );
				}
				$this->count( $tally, $result );
			}
			if ( empty( $page['drafts'] ) || ! is_array( $page['drafts'] ) ) {
				continue;
			}
			foreach ( $page['drafts'] as $draft ) {
				if ( ! is_array( $draft ) || ( isset( $draft['state'] ) && 'proposed' !== $draft['state'] ) ) {
					continue;
				}
				++$tally['received'];
				$result = beacon()->changes->ingest_draft(
					array(
						'draftId'           => isset( $draft['id'] ) ? $draft['id'] : '',
						'pageId'            => isset( $page['id'] ) ? $page['id'] : '',
						'externalId'        => $page['externalId'],
						'field'             => isset( $draft['field'] ) ? $draft['field'] : '',
						'target'            => isset( $draft['target'] ) ? $draft['target'] : null,
						'proposedValue'     => isset( $draft['proposedValue'] ) ? $draft['proposedValue'] : null,
						'snapshotHash'      => isset( $draft['snapshotHash'] ) ? $draft['snapshotHash'] : '',
						'reason'            => isset( $draft['reason'] ) ? $draft['reason'] : '',
						'checks'            => isset( $draft['checks'] ) ? $draft['checks'] : array(),
					)
				);
				if ( 'retry' === $result['status'] ) {
					return new WP_Error( 'beacon_storage_failed', 'Draft storage failed; the pull cursor was retained.' );
				}
				$this->count( $tally, $result );
			}
		}
		return $tally;
	}
}
