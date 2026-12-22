<?php
/**
 * Beacon's scan results for this site and its pages.
 *
 * The plugin shows exactly what Beacon reports. It never recomputes a score,
 * a grade or a count; it only checks types so that malformed data cannot
 * break the screen. Results use an uncached, generation-bound durable option;
 * transients are compatibility mirrors only. The last good site
 * result is kept so a Beacon outage shows an older result, marked as old,
 * rather than a blank or a zero.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Readiness cache.
 */
class Beacon_Readiness {

	const SITE_TRANSIENT  = 'beacon_readiness';
	const PAGES_TRANSIENT = 'beacon_readiness_pages';
	const LAST_OPTION     = 'beacon_readiness_last';
	const TTL             = 12 * HOUR_IN_SECONDS;
	// The current pull projection is at most 200 rows; signed pushes may hold 500.
	const MAX_PAGES   = 500;
	const PAGES_RETRY = 5 * MINUTE_IN_SECONDS;
	// Missing coverage metadata is conclusive only below the old server's cap.
	const LEGACY_PULL_LIMIT = 200;
	const COVERAGE_VERSION  = 1;

	/**
	 * Check statuses Beacon may send.
	 */
	const CHECK_STATUSES = array( 'pass', 'fail', 'warn', 'not_applicable' );

	/**
	 * Forget cached readiness.
	 *
	 * @param array|null $admitted Captured lifecycle baseline.
	 * @return true|WP_Error
	 */
	public function flush( $admitted = null ) {
		$connection = beacon()->connection;
		$admitted   = null === $admitted ? $connection->admission() : $admitted;
		$clear      = static function () use ( $connection ) {
			delete_transient( self::SITE_TRANSIENT );
			delete_transient( self::PAGES_TRANSIENT );
			delete_option( self::LAST_OPTION );
			return null === $connection->raw_option( self::LAST_OPTION ) ? true : new WP_Error( 'beacon_readiness_storage_failed', __( 'Beacon readiness could not be cleared safely.', 'mantar-beacon-answer-readiness' ) );
		};
		return $connection->lifecycle_locked( $admitted ) ? $clear() : $connection->with_admission( $admitted, $clear );
	}

	/**
	 * Drop the cached results so the next view fetches fresh ones. The last good
	 * site result is kept for outages.
	 *
	 * @param string|null $generation Optional admitted generation.
	 */
	public function invalidate( $generation = null ) {
		delete_transient( self::SITE_TRANSIENT );
		delete_transient( self::PAGES_TRANSIENT );
		$this->persist(
			array(
				'site_expires'   => 0,
				'pages_expires'  => 0,
				'pages_revision' => wp_generate_uuid4(),
			),
			$this->storage_generation( $generation )
		);
	}

	/**
	 * Durable, generation-bound cache; transients are mirrors, never authority.
	 *
	 * @param string $kind Site or pages.
	 * @param string $generation Admitted generation.
	 * @param bool   $allow_stale Include expired results on outage.
	 * @return array|null
	 */
	private function cached( $kind, $generation, $allow_stale = false ) {
		$connection = beacon()->connection;
		$raw        = $connection->raw_option( self::LAST_OPTION );
		$record     = null === $raw ? array() : maybe_unserialize( $raw );
		if ( ! is_array( $record ) || ! isset( $record['generation'] ) || ! hash_equals( (string) $generation, (string) $record['generation'] ) || ! $connection->is_current( $generation ) ) {
			return null;
		}
		if ( ! $allow_stale && ( $record[ $kind . '_expires' ] ?? 0 ) <= time() ) {
			return null;
		}
		return isset( $record[ $kind ] ) && is_array( $record[ $kind ] ) ? $record[ $kind ] : null;
	}

	/**
	 * A bounded CAS loop. The SQL write also checks the live connection row.
	 *
	 * @param array       $patch New result fields.
	 * @param string      $generation Admitted generation.
	 * @param bool        $merge_pages Merge page maps instead of replacing.
	 * @param string|null $pages_revision Expected page revision, or null without a revision fence.
	 * @param bool        $stale_omissions Mark unreturned old rows stale for an incomplete pull.
	 * @return bool|WP_Error True on storage, false on failure, or a superseded page revision receipt.
	 */
	private function persist( array $patch, $generation, $merge_pages = false, $pages_revision = null, $stale_omissions = false ) {
		$connection = beacon()->connection;
		if ( '' === (string) $generation ) {
			return false;
		}
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			if ( ! $connection->is_current( $generation ) || ( ( isset( $patch['pages'] ) || isset( $patch['pages_error'] ) ) && $connection->is_rejected() ) ) {
				return false;
			}
			$before = $connection->raw_option( self::LAST_OPTION );
			$record = null === $before ? array() : maybe_unserialize( $before );
			if ( ! is_array( $record ) || ( $record['generation'] ?? null ) !== $generation ) {
				$record = array( 'generation' => $generation );
			}
			if ( null !== $pages_revision && ( $record['pages_revision'] ?? '' ) !== $pages_revision ) {
				// Expected supersession is not a storage failure. The caller must
				// present the winning revision without overlaying this old error.
				// Missing/unreadable bytes do not prove a newer durable revision.
				return isset( $record['pages_revision'] ) && is_string( $record['pages_revision'] ) && '' !== $record['pages_revision'] ? new WP_Error( 'beacon_pages_superseded' ) : false;
			}
			$after = array_merge( $record, $patch );
			if ( $merge_pages && isset( $patch['pages'] ) ) {
				$old_pages = $record['pages'] ?? array();
				if ( $stale_omissions || ! empty( $record['pages_error'] ) || ( $record['pages_expires'] ?? 0 ) <= time() ) {
					foreach ( $old_pages as &$page ) {
						$page['stale'] = true;
					}
					unset( $page );
				}
				$after['pages'] = array_replace( $old_pages, $patch['pages'] );
			}
			if ( isset( $patch['pages'] ) && count( $after['pages'] ) > self::MAX_PAGES ) {
				return false; // Never silently truncate a last-good projection.
			}
			if ( $connection->compare_exchange_option( self::LAST_OPTION, $before, $after, $generation ) ) {
				return $connection->is_current( $generation );
			}
		}
		return false;
	}

	/**
	 * Use the caller's generation, otherwise the authenticated push or live one.
	 *
	 * @param string|null $generation Optional admitted generation.
	 * @return string
	 */
	private function storage_generation( $generation ) {
		$connection = beacon()->connection;
		return null !== $generation ? $generation : ( $connection->webhook_generation() ?? $connection->generation() );
	}

	/**
	 * The site's readiness.
	 *
	 * @param bool $refresh Skip the cache.
	 * @return array Always has 'status': scanned, not_scanned, scanning, unavailable or not_connected.
	 */
	public function site( $refresh = false ) {
		if ( ! beacon()->connection->is_connected() ) {
			return array( 'status' => 'not_connected' );
		}
		$generation = beacon()->connection->generation();
		if ( ! $refresh ) {
			$cached = $this->cached( 'site', $generation );
			if ( is_array( $cached ) && isset( $cached['status'] ) ) {
				return $cached;
			}
		}

		$response = beacon()->api->get( '/api/beacon/plugin/readiness', array( 'timeout' => 8 ) );
		if ( ! beacon()->connection->is_current( $generation ) ) {
			return array(
				'status' => 'unavailable',
				'error'  => __( 'The Beacon connection changed. Refresh the scan.', 'mantar-beacon-answer-readiness' ),
			);
		}
		if ( ! is_wp_error( $response ) && ( ! isset( $response['readiness'] ) || ! is_array( $response['readiness'] ) ) ) {
			$response = new WP_Error( 'beacon_bad_readiness', __( 'Beacon returned an incomplete scan. Try refreshing in a few minutes.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( is_wp_error( $response ) ) {
			$last = $this->cached( 'site', $generation, true );
			if ( is_array( $last ) && isset( $last['status'] ) ) {
				$last['stale'] = true;
				$last['error'] = $response->get_error_message();
				return $last;
			}
			return array(
				'status' => 'unavailable',
				'error'  => $response->get_error_message(),
			);
		}
		$stored = $this->store_site( $response['readiness'], $generation );
		return $stored ? $stored : array(
			'status' => 'unavailable',
			'error'  => __( 'The scan could not be saved for this connection. Refresh to retry.', 'mantar-beacon-answer-readiness' ),
		);
	}

	/**
	 * Cache a site result, from a fetch or a push.
	 *
	 * @param array       $raw Beacon's readiness payload.
	 * @param string|null $generation Optional admitted generation.
	 * @return array The normalised result.
	 */
	public function store_site( array $raw, $generation = null ) {
		$generation = $this->storage_generation( $generation );
		$data       = $this->normalize_site( $raw );
		if ( ! $this->persist(
			array(
				'site'         => $data,
				'site_expires' => time() + self::TTL,
			),
			$generation
		) ) {
			return array();
		}
		set_transient( self::SITE_TRANSIENT, $data, self::TTL );
		return $data;
	}

	/**
	 * Per-page results keyed by externalId (the post ID as a string).
	 *
	 * @param bool $refresh Skip the cache.
	 * @return array
	 */
	public function pages( $refresh = false ) {
		return $this->pages_state( $refresh )['pages'];
	}

	/**
	 * Page availability is independent of the site score and of an empty map.
	 * Manual refresh bypasses the per-batch backoff; rows and new instances do not.
	 *
	 * @param bool $refresh Skip the cache and retry deadline.
	 * @return array Status, last-good pages, error, fetchedAt and retryAt.
	 */
	public function pages_state( $refresh = false ) {
		$connection = beacon()->connection;
		if ( ! $connection->is_connected() || $connection->is_rejected() ) {
			return $this->pages_view( array(), $connection->is_rejected() ? __( 'Beacon no longer accepts this site’s key. Reconnect in Settings → Beacon.', 'mantar-beacon-answer-readiness' ) : '', $connection->is_rejected() ? 'unavailable' : 'not_connected' );
		}
		$generation = $connection->generation();
		$record     = $this->pages_record( $generation );
		if ( ! $refresh && ( ( $record['pages_retry_at'] ?? 0 ) > time() || ( ! empty( $record['pages_verified_at'] ) && ( $record['pages_expires'] ?? 0 ) > time() && ( $record['pages_coverage_version'] ?? null ) === self::COVERAGE_VERSION ) ) ) {
			return $this->pages_view( $record );
		}
		$revision = $record['pages_revision'] ?? '';
		$response = $this->fetch_pages();
		if ( ! $connection->is_current( $generation ) || $connection->is_rejected() || ! $connection->is_connected() ) {
			return $this->pages_view( array(), __( 'The Beacon connection changed or its key was rejected. Reconnect or refresh the scan.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( ! is_wp_error( $response ) && ( ! isset( $response['pages'] ) || ! is_array( $response['pages'] ) || ! $this->valid_pages( $response['pages'] ) || ( array_key_exists( 'complete', $response ) && ! is_bool( $response['complete'] ) ) ) ) {
			$response = new WP_Error( 'beacon_bad_pages', __( 'Beacon returned incomplete page scores. Try refreshing in a few minutes.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( is_wp_error( $response ) ) {
			return $this->pages_failure( $generation, $response->get_error_message(), $revision );
		}
		$pages    = $response['pages'];
		$complete = array_key_exists( 'complete', $response ) ? $response['complete'] : count( $pages ) < self::LEGACY_PULL_LIMIT;
		// Resolve ID-only failures from the shared site audit, at most once for
		// the entire page batch (including a cold editor or list screen).
		if ( ! $this->cached( 'site', $generation, true ) ) {
			foreach ( $pages as $page ) {
				if ( is_array( $page ) && ! empty( $page['failedChecks'] ) && is_array( $page['failedChecks'] ) && is_string( reset( $page['failedChecks'] ) ) ) {
					$this->site();
					break;
				}
			}
		}
		$stored = $this->save_pages( $pages, false, $generation, $revision, $complete );
		if ( is_wp_error( $stored ) ) {
			return $this->pages_view( $this->pages_record( $generation ) );
		}
		if ( null === $stored ) {
			return $this->pages_failure( $generation, __( 'Page scores could not be saved for this connection. Refresh to retry.', 'mantar-beacon-answer-readiness' ), $revision );
		}
		return $this->pages_view( $this->pages_record( $generation ) );
	}

	/**
	 * Preserve JSON list/object evidence before the frozen shared client decodes
	 * associatively. The two scoped hooks cover preempted and normal WP HTTP;
	 * neither alters other routes, credentials, or the transport's error policy.
	 */
	private function fetch_pages() {
		$url   = beacon()->api->base_url() . '/api/beacon/plugin/readiness/pages';
		$shape = static function ( $response, $args, $request_url ) use ( $url ) {
			if ( $request_url !== $url || 'GET' !== ( $args['method'] ?? 'GET' ) || ! is_array( $response ) ) {
				return $response;
			}
			$status = wp_remote_retrieve_response_code( $response );
			if ( $status < 200 || $status >= 300 ) {
				return $response;
			}
			$body = json_decode( wp_remote_retrieve_body( $response ) );
			return $body instanceof stdClass && isset( $body->pages ) && is_array( $body->pages ) ? $response : new WP_Error( 'beacon_bad_pages', __( 'Beacon returned incomplete page scores. Try refreshing in a few minutes.', 'mantar-beacon-answer-readiness' ) );
		};
		add_filter( 'pre_http_request', $shape, PHP_INT_MAX, 3 );
		add_filter( 'http_response', $shape, PHP_INT_MAX, 3 );
		try {
			return beacon()->api->get( '/api/beacon/plugin/readiness/pages', array( 'timeout' => 8 ) );
		} finally {
			remove_filter( 'pre_http_request', $shape, PHP_INT_MAX );
			remove_filter( 'http_response', $shape, PHP_INT_MAX );
		}
	}

	/**
	 * Read through SQL, never an object-cache or transient copy.
	 *
	 * @param string $generation Admitted connection generation.
	 * @return array Current generation's durable record, or an empty array.
	 */
	private function pages_record( $generation ) {
		$raw    = beacon()->connection->raw_option( self::LAST_OPTION );
		$record = null === $raw ? array() : maybe_unserialize( $raw );
		return is_array( $record ) && ( $record['generation'] ?? null ) === $generation && beacon()->connection->is_current( $generation ) && ! beacon()->connection->is_rejected() ? $record : array();
	}

	/**
	 * Keep last-good bytes, but persist a separate batch error and retry fence.
	 *
	 * @param string $generation Admitted connection generation.
	 * @param string $error Failed fetch or storage message.
	 * @param string $revision Expected page revision captured before fetching.
	 * @return array Winning page state, or a truthful storage-failure view.
	 */
	private function pages_failure( $generation, $error, $revision ) {
		$patch  = array(
			'pages_error'    => $error,
			'pages_retry_at' => time() + self::PAGES_RETRY,
			'pages_expires'  => 0,
			'pages_revision' => wp_generate_uuid4(),
		);
		$stored = $this->persist( $patch, $generation, false, $revision );
		return $this->pages_view( $this->pages_record( $generation ), false === $stored ? $error : '' );
	}

	/**
	 * Legacy empty misses lack verified_at and cannot prove a successful read.
	 *
	 * @param array  $record Durable page-readiness record.
	 * @param string $error Optional current storage-failure message.
	 * @param string $status Availability when no verified page map exists.
	 * @return array Page availability, verified values and retry information.
	 */
	private function pages_view( array $record, $error = '', $status = 'unavailable' ) {
		$verified = ! empty( $record['pages_verified_at'] ) && isset( $record['pages'] ) && is_array( $record['pages'] );
		$error    = '' !== $error ? $error : ( $record['pages_error'] ?? '' );
		if ( $verified ) {
			$status = '' === $error && ( $record['pages_expires'] ?? 0 ) > time() ? 'fresh' : 'stale';
		}
		return array(
			'status'    => $status,
			'pages'     => $verified ? $record['pages'] : array(),
			'error'     => $error,
			'fetchedAt' => $verified ? $record['pages_verified_at'] : 0,
			'retryAt'   => $record['pages_retry_at'] ?? 0,
			'complete'  => $verified && ( $record['pages_coverage_version'] ?? null ) === self::COVERAGE_VERSION && ! empty( $record['pages_complete'] ),
		);
	}

	/**
	 * Validate the entire batch before normalization, never silently drop a row.
	 *
	 * @param array $pages Page-result batch.
	 * @return bool Whether the complete batch is admissible.
	 */
	private function valid_pages( array $pages ) {
		if ( count( $pages ) > self::MAX_PAGES || ! self::is_list( $pages ) ) {
			return false;
		}
		$seen = array();
		foreach ( $pages as $page ) {
			if ( ! is_array( $page ) || ! isset( $page['externalId'] ) || ( ! is_string( $page['externalId'] ) && ! is_int( $page['externalId'] ) ) || strlen( (string) $page['externalId'] ) > 20 || ! preg_match( '/^[1-9][0-9]*$/', (string) $page['externalId'] ) || isset( $seen[ (string) $page['externalId'] ] ) || ! array_key_exists( 'score', $page ) ) {
				return false;
			}
			$seen[ (string) $page['externalId'] ] = true;
			foreach ( array( 'score', 'maxScore' ) as $key ) {
				if ( isset( $page[ $key ] ) && ( null === self::number( $page[ $key ] ) || ! is_finite( (float) self::number( $page[ $key ] ) ) ) ) {
					return false;
				}
			}
			foreach ( array( 'pageId', 'url', 'grade', 'reason', 'scannedAt' ) as $key ) {
				if ( isset( $page[ $key ] ) && ! is_string( $page[ $key ] ) ) {
					return false;
				}
			}
			foreach ( array( 'failedChecks', 'mentions', 'citations' ) as $key ) {
				if ( ! isset( $page[ $key ] ) ) {
					continue;
				}
				if ( ! is_array( $page[ $key ] ) || ! self::is_list( $page[ $key ] ) || count( $page[ $key ] ) > 500 ) {
					return false;
				}
				foreach ( $page[ $key ] as $row ) {
					if ( 'failedChecks' === $key && is_string( $row ) && '' !== $row ) {
						continue;
					}
					if ( ! is_array( $row ) || ( 'failedChecks' === $key ? ! isset( $row['id'] ) && ! isset( $row['label'] ) : ! isset( $row['engine'] ) ) ) {
						return false;
					}
					foreach ( array( 'id', 'label', 'title', 'fix', 'guidance', 'engine', 'url', 'prompt' ) as $text ) {
						if ( isset( $row[ $text ] ) && ! is_string( $row[ $text ] ) ) {
							return false;
						}
					}
					if ( isset( $row['count'] ) && ( null === self::number( $row['count'] ) || ! is_finite( (float) self::number( $row['count'] ) ) ) ) {
						return false;
					}
				}
			}
		}
		return true;
	}

	/**
	 * PHP 7.4-compatible list predicate.
	 *
	 * @param array $value Candidate list.
	 * @return bool Whether keys are consecutive integers starting at zero.
	 */
	private static function is_list( array $value ) {
		return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Cache per-page results, from a fetch or a push.
	 *
	 * @param array       $pages     List of Beacon page results.
	 * @param bool        $merge     Merge into the cached map instead of replacing it.
	 * @param string|null $generation Optional admitted generation.
	 * @return array Map keyed by externalId.
	 */
	public function store_pages( array $pages, $merge = false, $generation = null ) {
		$generation = $this->storage_generation( $generation );
		return $this->save_pages( $pages, $merge, $generation ) ?? array();
	}

	/**
	 * A null receipt is failed storage; WP_Error is supersession, not a failed write.
	 *
	 * @param array       $pages Candidate page-result batch.
	 * @param bool        $merge Merge into the existing page map.
	 * @param string      $generation Admitted connection generation.
	 * @param string|null $revision Expected page revision, or null without a revision fence.
	 * @param bool|null   $complete Resolved pull coverage, or null for existing callback semantics.
	 * @return array|null|WP_Error Stored map, failed storage, or supersession receipt.
	 */
	private function save_pages( array $pages, $merge, $generation, $revision = null, $complete = null ) {
		if ( ! $this->valid_pages( $pages ) || beacon()->connection->is_rejected() ) {
			return null;
		}
		if ( $merge && array() === $pages && null === $complete ) {
			return $this->cached( 'pages', $generation, true ) ?? array();
		}
		$partial_pull = false === $complete;
		$merge        = $merge || $partial_pull;
		$complete     = null === $complete ? ! $merge : $complete;
		$map          = array();
		foreach ( $pages as $page ) {
			$normalized                       = $this->normalize_page( $page );
			$normalized['fetchedAt']          = time();
			$normalized['stale']              = false;
			$map[ $normalized['externalId'] ] = $normalized;
		}
		$stored = $this->persist(
			array(
				'pages'                  => $map,
				'pages_expires'          => time() + self::TTL,
				'pages_verified_at'      => time(),
				'pages_error'            => '',
				'pages_retry_at'         => 0,
				'pages_complete'         => $complete,
				'pages_coverage_version' => self::COVERAGE_VERSION,
				'pages_revision'         => wp_generate_uuid4(),
			),
			$generation,
			$merge,
			$revision,
			$partial_pull
		);
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		if ( ! $stored ) {
			return null;
		}
		$map = $this->cached( 'pages', $generation ) ?? array();
		set_transient( self::PAGES_TRANSIENT, $map, self::TTL );
		return $map;
	}

	/**
	 * One post's result, or null when Beacon has none.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public function page( $post_id ) {
		$state = $this->pages_state();
		$pages = $state['pages'];
		$key   = (string) (int) $post_id;
		if ( isset( $pages[ $key ] ) ) {
			$page                 = $pages[ $key ];
			$fetched_at           = $page['fetchedAt'] ?? null;
			$now                  = time();
			$fresh_age            = is_int( $fetched_at ) && $fetched_at > 0 && $fetched_at <= $now && $now - $fetched_at < self::TTL;
			$page['availability'] = 'stale' === $state['status'] || ! empty( $page['stale'] ) || ! $fresh_age ? 'stale' : 'fresh';
			$page['error']        = $state['error'];
			return $page;
		}
		if ( 'fresh' === $state['status'] && $state['complete'] ) {
			return null;
		}
		return array(
			'externalId'   => $key,
			'score'        => null,
			'failedChecks' => array(),
			'mentions'     => null,
			'citations'    => null,
			'availability' => 'unavailable',
			'error'        => $state['error'],
		);
	}

	/** Eleven named services, preserving the difference between zero mentions and no assessment. */
	public function service_rows( $site = null ) {
		if ( null === $site ) {
			$site = $this->cached( 'site', beacon()->connection->generation(), true );
		}
		$names = array(
			'chatgpt' => 'ChatGPT',
			'gemini' => 'Gemini',
			'google_ai_overviews' => 'Google AI Overviews',
			'google_ai_mode' => 'Google AI Mode',
			'bing_ai_summaries' => 'Bing AI Overviews',
			'perplexity_api' => 'Perplexity',
			'claude_api' => 'Claude',
			'microsoft_copilot' => 'Bing AI Mode',
			'grok_api' => 'Grok',
			'muse_api' => 'Muse',
			'exa_api' => 'Exa',
		);
		$rows = array();
		$saved = is_array( $site ) && isset( $site['services'] ) && is_array( $site['services'] ) ? $site['services'] : array();
		$by_surface = array_column( $saved, null, 'surface' );
		foreach ( $names as $key => $name ) {
			$row = $by_surface[ $key ] ?? array();
			$known = isset( $row['named'], $row['assessed'] ) && is_int( $row['named'] ) && is_int( $row['assessed'] ) && $row['assessed'] > 0 && $row['named'] >= 0 && $row['named'] <= $row['assessed'];
			if ( $known ) {
				/* translators: 1: answers that named the business, 2: answers assessed. */
				$reading = sprintf( __( 'Named this business in %1$d of %2$d answers.', 'mantar-beacon-answer-readiness' ), $row['named'], $row['assessed'] );
			} else {
				$reason = isset( $row['reason'] ) && is_string( $row['reason'] ) && '' !== trim( $row['reason'] ) ? sanitize_text_field( $row['reason'] ) : __( 'No saved assessment is available.', 'mantar-beacon-answer-readiness' );
				/* translators: %s is the reason this service could not be checked. */
				$reading = sprintf( __( "Couldn't check — %s", 'mantar-beacon-answer-readiness' ), $reason );
			}
			$rows[] = array( 'name' => $name, 'reading' => $reading );
		}
		return $rows;
	}

	/**
	 * The site audit's failing checks, in Beacon's order. The audit grades the
	 * homepage, so the editor shows these as site-wide, never as a page's own.
	 * Reads the stored site result only (an older one is fine), so opening the
	 * editor never waits on an extra request to Beacon.
	 *
	 * @return array Normalized checks; empty when no scanned site result is stored.
	 */
	public function site_failed_checks() {
		$site = $this->cached( 'site', beacon()->connection->generation(), true );
		if ( ! is_array( $site ) || 'scanned' !== ( $site['status'] ?? '' ) || ! isset( $site['checks'] ) || ! is_array( $site['checks'] ) ) {
			return array();
		}
		return array_values(
			array_filter(
				$site['checks'],
				static function ( $check ) {
					return 'fail' === $check['status'];
				}
			)
		);
	}

	/**
	 * Type-check a site payload. Values are kept as Beacon sent them.
	 *
	 * @param array $raw Raw payload.
	 * @return array
	 */
	public function normalize_site( array $raw ) {
		$score  = self::number( isset( $raw['score'] ) ? $raw['score'] : null );
		$status = isset( $raw['status'] ) && in_array( $raw['status'], array( 'scanned', 'not_scanned', 'scanning' ), true ) ? $raw['status'] : 'scanned';
		if ( ( isset( $raw['scanned'] ) && false === $raw['scanned'] ) || ( null === $score && 'scanning' !== $status ) ) {
			$status = 'not_scanned';
		}

		$groups = array();
		foreach ( self::items( $raw, 'groups' ) as $group ) {
			$groups[] = array(
				'id'       => self::text( $group, 'id' ),
				'label'    => '' !== self::text( $group, 'label' ) ? self::text( $group, 'label' ) : self::text( $group, 'name' ),
				'score'    => self::number( isset( $group['score'] ) ? $group['score'] : null ),
				'maxScore' => self::number( isset( $group['maxScore'] ) ? $group['maxScore'] : null ),
			);
		}

		$checks = array();
		foreach ( self::items( $raw, 'checks' ) as $check ) {
			$checks[] = self::normalize_check( $check );
		}

		$next    = array();
		$actions = isset( $raw['nextActions'] ) && is_array( $raw['nextActions'] ) ? $raw['nextActions'] : array();
		foreach ( $actions as $action ) {
			$text = '';
			if ( is_string( $action ) || is_numeric( $action ) ) {
				$text = self::text( array( 'text' => $action ), 'text' );
			} elseif ( is_array( $action ) ) {
				$text = '' !== self::text( $action, 'fix' ) ? self::text( $action, 'fix' ) : self::text( $action, 'label' );
			}
			if ( '' !== $text ) {
				$next[] = $text;
			}
		}

		$summary = null;
		if ( isset( $raw['checksSummary'] ) && is_array( $raw['checksSummary'] ) ) {
			$summary = array(
				'passed' => self::number( isset( $raw['checksSummary']['passed'] ) ? $raw['checksSummary']['passed'] : null ),
				'failed' => self::number( isset( $raw['checksSummary']['failed'] ) ? $raw['checksSummary']['failed'] : null ),
				'total'  => self::number( isset( $raw['checksSummary']['total'] ) ? $raw['checksSummary']['total'] : null ),
			);
		}

		return array(
			'status'        => $status,
			'scanned'       => 'scanned' === $status,
			'planLabel'     => self::text( $raw, 'planLabel' ),
			'services'      => array_slice( self::items( $raw, 'services' ), 0, 11 ),
			'source'        => self::text( $raw, 'source' ),
			'measuredAt'    => self::text( $raw, 'measuredAt' ),
			'domain'        => self::text( $raw, 'domain' ),
			'businessName'  => self::text( $raw, 'businessName' ),
			'scannedAt'     => self::text( $raw, 'scannedAt' ),
			'score'         => 'not_scanned' === $status ? null : $score,
			'maxScore'      => self::number( isset( $raw['maxScore'] ) ? $raw['maxScore'] : null ),
			'grade'         => 'not_scanned' === $status ? '' : self::text( $raw, 'grade' ),
			'checksSummary' => $summary,
			'groups'        => $groups,
			'checks'        => $checks,
			'nextActions'   => $next,
			// Both URLs identify the scanned homepage. Neither is a report deep link.
			'auditUrl'      => isset( $raw['auditUrl'] ) && is_string( $raw['auditUrl'] ) ? esc_url_raw( $raw['auditUrl'] ) : '',
			'reportUrl'     => isset( $raw['reportUrl'] ) && is_string( $raw['reportUrl'] ) ? esc_url_raw( $raw['reportUrl'] ) : '',
			'fetchedAt'     => time(),
			'stale'         => false,
		);
	}

	/**
	 * Type-check one page result.
	 *
	 * @param array $page Raw page.
	 * @return array
	 */
	public function normalize_page( array $page ) {
		$failed = array();
		$checks = isset( $page['failedChecks'] ) && is_array( $page['failedChecks'] ) ? $page['failedChecks'] : array();
		$site   = $this->cached( 'site', beacon()->connection->generation(), true );
		foreach ( $checks as $check ) {
			if ( is_string( $check ) ) {
				$id    = $check;
				$check = array(
					'id'     => $id,
					'label'  => $id,
					'status' => 'fail',
				);
				foreach ( self::items( is_array( $site ) ? $site : array(), 'checks' ) as $known ) {
					if ( $id === $known['id'] ) {
						$check = $known;
						break;
					}
				}
			}
			if ( ! is_array( $check ) ) {
				continue;
			}
			$failed[] = self::normalize_check( $check );
		}
		return array(
			'externalId'   => (string) $page['externalId'],
			'pageId'       => self::text( $page, 'pageId' ),
			'url'          => isset( $page['url'] ) ? esc_url_raw( (string) $page['url'] ) : '',
			'score'        => self::number( isset( $page['score'] ) ? $page['score'] : null ),
			'maxScore'     => self::number( isset( $page['maxScore'] ) ? $page['maxScore'] : null ),
			'grade'        => self::text( $page, 'grade' ),
			'reason'       => self::text( $page, 'reason' ),
			'scoreStatus'  => isset( $page['scoreStatus'] ) && in_array( $page['scoreStatus'], array( 'scored', 'not_checked' ), true ) ? $page['scoreStatus'] : '',
			'scannedAt'    => self::text( $page, 'scannedAt' ),
			'failedChecks' => $failed,
			'mentions'     => self::engine_counts( $page, 'mentions' ),
			'citations'    => self::engine_counts( $page, 'citations' ),
		);
	}

	/**
	 * Type-check one check.
	 *
	 * @param array $check Raw check.
	 * @return array
	 */
	private static function normalize_check( array $check ) {
		$status = isset( $check['status'] ) && in_array( $check['status'], self::CHECK_STATUSES, true ) ? $check['status'] : 'fail';
		return array(
			'id'            => self::text( $check, 'id' ),
			'groupId'       => '' !== self::text( $check, 'groupId' ) ? self::text( $check, 'groupId' ) : self::text( $check, 'group' ),
			'label'         => '' !== self::text( $check, 'label' ) ? self::text( $check, 'label' ) : self::text( $check, 'title' ),
			'status'        => $status,
			'fix'           => '' !== self::text( $check, 'fix' ) ? self::text( $check, 'fix' ) : self::text( $check, 'guidance' ),
			'pagesAffected' => ! empty( $check['pagesAffected'] ) && is_array( $check['pagesAffected'] ) ? count( $check['pagesAffected'] ) : self::number( isset( $check['pagesAffected'] ) ? $check['pagesAffected'] : null ),
		);
	}

	/**
	 * AI mentions or citations by engine, or null when Beacon sent none.
	 *
	 * @param array  $page Page.
	 * @param string $key  mentions|citations.
	 * @return array|null
	 */
	private static function engine_counts( array $page, $key ) {
		if ( ! isset( $page[ $key ] ) || ! is_array( $page[ $key ] ) ) {
			return null;
		}
		$out = array();
		foreach ( $page[ $key ] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$out[] = array(
				'engine' => self::text( $row, 'engine' ),
				'count'  => self::number( isset( $row['count'] ) ? $row['count'] : null ),
				'url'    => isset( $row['url'] ) ? esc_url_raw( (string) $row['url'] ) : '',
				'prompt' => self::text( $row, 'prompt' ),
			);
		}
		return $out;
	}

	/**
	 * A list of arrays under a key.
	 *
	 * @param array  $raw Source.
	 * @param string $key Key.
	 * @return array[]
	 */
	private static function items( array $raw, $key ) {
		if ( ! isset( $raw[ $key ] ) || ! is_array( $raw[ $key ] ) ) {
			return array();
		}
		return array_values( array_filter( $raw[ $key ], 'is_array' ) );
	}

	/**
	 * A string field, bounded in length.
	 *
	 * @param array  $raw Source.
	 * @param string $key Key.
	 * @return string
	 */
	private static function text( array $raw, $key ) {
		if ( ! isset( $raw[ $key ] ) || ! is_scalar( $raw[ $key ] ) ) {
			return '';
		}
		$value = (string) $raw[ $key ];
		return strlen( $value ) > 4000 ? substr( $value, 0, 4000 ) : $value;
	}

	/**
	 * A number exactly as sent, or null.
	 *
	 * @param mixed $value Value.
	 * @return int|float|null
	 */
	private static function number( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && is_numeric( $value ) ) {
			return $value + 0;
		}
		return null;
	}
}
