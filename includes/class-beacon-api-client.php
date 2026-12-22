<?php
/**
 * Talks to Beacon's plugin API. Every request is authenticated with the
 * connection key; requests that carry page content also need consent.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Beacon plugin API client.
 */
class Beacon_Api_Client {

	const DEFAULT_BASE = 'https://prompeteer.ai';
	const RETRY_OPTION = 'beacon_api_retry_after';
	// Matches the opt-in complete-page server envelope, not legacy capacity.
	// Actual acceptance can be smaller when PHP memory headroom is low.
	const MAX_RESPONSE_BYTES   = 4 * 1024 * 1024;
	const MAX_JSON_VALUES      = 16384;
	const MAX_JSON_DEPTH       = 64;
	const MEMORY_RESERVE_BYTES = 16 * 1024 * 1024;

	/**
	 * The API origin. Filterable for a staging Beacon; must be https.
	 *
	 * @return string
	 */
	public function base_url() {
		/**
		 * Filters the Beacon API origin (for example a staging server).
		 *
		 * @param string $base Origin, without a trailing slash.
		 */
		$base = (string) apply_filters( 'beacon_api_base', self::DEFAULT_BASE );
		if ( 'https' !== wp_parse_url( $base, PHP_URL_SCHEME ) ) {
			$base = self::DEFAULT_BASE;
		}
		return untrailingslashit( $base );
	}

	/**
	 * GET a path.
	 *
	 * @param string $path Path under the origin.
	 * @param array  $args See request().
	 * @return array|WP_Error
	 */
	public function get( $path, array $args = array() ) {
		return $this->request( 'GET', $path, null, $args );
	}

	/**
	 * POST JSON to a path.
	 *
	 * @param string $path Path under the origin.
	 * @param array  $body Body.
	 * @param array  $args See request().
	 * @return array|WP_Error
	 */
	public function post( $path, array $body, array $args = array() ) {
		return $this->request( 'POST', $path, $body, $args );
	}

	/**
	 * One generation/expiry predicate shared by HTTP and background retry callers.
	 *
	 * @param string|null $generation Optional admitted generation.
	 * @return int Seconds until retry, or zero.
	 */
	public function retry_after( $generation = null ) {
		$generation = null === $generation ? beacon()->connection->generation() : (string) $generation;
		$raw        = beacon()->connection->raw_option( self::RETRY_OPTION );
		$retry      = null === $raw ? null : maybe_unserialize( $raw );
		if ( '' === $generation || ! is_array( $retry ) || ! isset( $retry['generation'], $retry['until'] ) || ! hash_equals( $generation, (string) $retry['generation'] ) || ! beacon()->connection->is_current( $generation ) ) {
			return 0;
		}
		return max( 0, (int) $retry['until'] - time() );
	}

	/**
	 * Save backoff with the same SQL generation fence as other durable results.
	 * Keep the later deadline when concurrent responses belong to one generation.
	 *
	 * @param string $generation Admitted generation.
	 * @param int    $delay Retry delay in seconds.
	 * @return bool
	 */
	public function store_retry_after( $generation, $delay ) {
		$connection = beacon()->connection;
		$until      = time() + max( MINUTE_IN_SECONDS, min( DAY_IN_SECONDS, (int) $delay ) );
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			if ( ! $connection->is_current( $generation ) ) {
				return false;
			}
			$before = $connection->raw_option( self::RETRY_OPTION );
			$old    = null === $before ? null : maybe_unserialize( $before );
			if ( is_array( $old ) && ( $old['generation'] ?? null ) === $generation ) {
				$until = max( $until, (int) ( $old['until'] ?? 0 ) );
			}
			if ( $connection->compare_exchange_option(
				self::RETRY_OPTION,
				$before,
				array(
					'generation' => $generation,
					'until'      => $until,
				),
				$generation
			) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Make a request.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path.
	 * @param array|null $body   JSON body.
	 * @param array      $args   {
	 *     Optional.
	 *
	 *     @type string $key     Use this key instead of the stored one (connect).
	 *     @type bool   $content The body carries page content, so consent is required. Default false.
	 *     @type int    $timeout Seconds. Default 15.
	 * }
	 * @return array|WP_Error Decoded JSON on 2xx.
	 */
	public function request( $method, $path, $body = null, array $args = array() ) {
		$connection = beacon()->connection;
		$admitted   = isset( $args['admitted'] ) ? $args['admitted'] : $connection->admission();
		if ( ! is_array( $admitted ) || ! $connection->admission_is_current( $admitted ) ) {
			return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
		}
		$generation = $admitted['generation'];
		if ( isset( $args['key'] ) ) {
			$preflight = $connection->storage_preflight();
			if ( is_wp_error( $preflight ) ) {
				return $preflight;
			}
			$key = (string) $args['key'];
		} else {
			if ( '/api/beacon/plugin/connection/rotate' === $path ) {
				$preflight = $connection->storage_preflight();
				if ( is_wp_error( $preflight ) ) {
					return $preflight;
				}
			}
			$context = $connection->request_context();
			if ( is_wp_error( $context ) ) {
				return $context;
			}
			$key = $context['key'];
			if ( $context['raw'] !== $admitted['raw'] ) {
				return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
			}
		}

		if ( '' === $key ) {
			return new WP_Error( 'beacon_not_connected', __( 'This site is not connected to Beacon.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( ! isset( $args['key'] ) && 'rejected' === $context['state'] ) {
			return new WP_Error( 'beacon_api_invalid_key', $this->message_for( 401, 'invalid_key' ), array( 'status' => 401 ) );
		}
		$retry_after = $this->retry_after( $generation );
		if ( $retry_after > 0 && ! isset( $args['key'] ) ) {
			return new WP_Error(
				'beacon_api_rate_limited',
				$this->message_for( 429, 'rate_limited' ),
				array(
					'status'      => 429,
					'retry_after' => $retry_after,
				)
			);
		}
		if ( ! empty( $args['content'] ) && ! $connection->can_send_content() ) {
			return new WP_Error( 'beacon_no_consent', __( 'Beacon may not receive page content until an administrator gives consent.', 'mantar-beacon-answer-readiness' ) );
		}

		$request = array(
			'method'              => $method,
			'timeout'             => isset( $args['timeout'] ) ? (int) $args['timeout'] : 15,
			'redirection'         => 0,
			// Core silently clips at this limit; retain one byte beyond acceptance.
			'limit_response_size' => self::MAX_RESPONSE_BYTES + 1,
			'decompress'          => false,
			'user-agent'          => 'Beacon-WordPress/' . BEACON_VERSION . '; ' . home_url( '/' ),
			'headers'             => array(
				'Authorization'   => 'Bearer ' . $key,
				'Accept'          => 'application/json',
				'Accept-Encoding' => 'identity',
			),
		);
		if ( null !== $body ) {
			$request['headers']['Content-Type'] = 'application/json';
			$request['body']                    = wp_json_encode( $body );
		}

		if ( ! $connection->admission_is_current( $admitted ) ) {
			return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( ! isset( $args['key'] ) ) {
			// Recheck the runtime host immediately before sending the stored key.
			$current = $connection->request_context();
			if ( is_wp_error( $current ) ) {
				return $current;
			}
			if ( ! hash_equals( $generation, $current['generation'] ) ) {
				return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
			}
		}
		$response_limit = min( self::MAX_RESPONSE_BYTES, (int) floor( $this->memory_headroom() / 8 ) );
		if ( $response_limit < 1 ) {
			return $this->response_budget_error( 0 );
		}
		$request['limit_response_size'] = $response_limit + 1;
		$url                            = $this->base_url() . $path;
		$curl_identity                  = static function ( $handle ) {
			// This adjusts WordPress's existing transport, not a separate cURL request.
			// Core Requests can decode despite decompress=false; bound encoded bytes first.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Native per-request transport guard; all HTTP still uses wp_remote_request().
			if ( ! curl_setopt( $handle, CURLOPT_HTTP_CONTENT_DECODING, false ) ) {
				throw new WpOrg\Requests\Exception( 'Beacon response decoding could not be disabled.', 'beacon_response_budget' );
			}
		};
		$before_parse                   = function ( $wire ) use ( $response_limit ) {
			// Core Requests can ignore decompress=false and removes chunk framing.
			// Check retained wire bytes before either transformation. Throw for
			// THIS parse only: nested progress cannot set an outer response flag.
			$end = strpos( $wire, "\r\n\r\n" );
			if ( false === $end || $end > 65536 || strlen( $wire ) - $end - 4 > min( $response_limit, (int) floor( $this->memory_headroom() / 8 ) ) || preg_match( '/^content-encoding[ \t]*:/mi', substr( $wire, 0, $end ) ) ) {
				throw new WpOrg\Requests\Exception( 'Beacon response exceeded the safe response budget.', 'beacon_response_budget' );
			}
		};
		// Core normalizes the URL before Requests hooks run. Correlate this
		// operation, not its URL (a nested operation may have the same URL).
		// This internal marker is removed BEFORE the transport sees headers.
		$guard_header                        = 'X-Beacon-Internal-Response-Guard';
		$guard_id                            = wp_generate_uuid4();
		$request['headers'][ $guard_header ] = $guard_id;
		$install_guard                       = static function ( &$request_url, &$headers, &$data, &$type, &$options ) use ( $guard_header, $guard_id, $before_parse, $curl_identity ) {
			foreach ( $headers as $name => $value ) {
				if ( 0 === strcasecmp( (string) $name, $guard_header ) && is_string( $value ) && hash_equals( $guard_id, $value ) ) {
					unset( $headers[ $name ] );
					// Throwing inside a global WP action corrupts its bookkeeping.
					// Native per-request hooks execute before the WP action bridge.
					$options['hooks']->register( 'requests.before_parse', $before_parse, -PHP_INT_MAX );
					$options['hooks']->register( 'curl.before_send', $curl_identity, -PHP_INT_MAX );
					return;
				}
			}
		};
		add_action( 'requests-requests.before_request', $install_guard, PHP_INT_MAX, 5 );
		try {
			$response = wp_remote_request( $url, $request );
		} finally {
			remove_action( 'requests-requests.before_request', $install_guard, PHP_INT_MAX );
		}
		// Covers both successful and rejected responses, including late transport errors.
		if ( ! $connection->admission_is_current( $admitted ) ) {
			return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'beacon_unreachable',
				__( 'Beacon could not be reached. Try again in a few minutes.', 'mantar-beacon-answer-readiness' ),
				array( 'detail' => $response->get_error_message() )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		// pre_http_request can bypass Core's network cap. Check bytes before
		// parsing, acknowledging a mutation, rejecting a key or saving backoff.
		if ( strlen( $raw ) > $response_limit || '' !== wp_remote_retrieve_header( $response, 'content-encoding' ) || ! $this->json_fits_memory( $raw ) ) {
			return $this->response_budget_error( $status );
		}
		$decoded = json_decode( $raw, true, self::MAX_JSON_DEPTH + 1 );
		// Associative decoding preserves the existing return shape, including
		// nested empty objects. The first JSON token distinguishes {} from [].
		$offset  = strspn( $raw, " \t\r\n" );
		$valid   = JSON_ERROR_NONE === json_last_error() && isset( $raw[ $offset ] ) && '{' === $raw[ $offset ] && is_array( $decoded ) && count( $decoded ) > 0 && ! array_key_exists( 'error', $decoded );
		$decoded = is_array( $decoded ) ? $decoded : array();

		if ( $status >= 200 && $status < 300 ) {
			if ( ! $valid || ! $this->valid_acknowledgement( $method, $path, $decoded ) ) {
				// A transport success is ambiguous without a receipt. Keep it
				// retryable and never include the remote body (which may be private).
				return new WP_Error(
					'beacon_api_invalid_response',
					__( 'Beacon returned an invalid acknowledgement. The request will need to be retried.', 'mantar-beacon-answer-readiness' ),
					array( 'status' => $status )
				);
			}
			return $decoded;
		}

		$code = isset( $decoded['error'] ) && is_string( $decoded['error'] ) ? sanitize_key( $decoded['error'] ) : 'http_' . $status;
		if ( ( 401 === $status || 403 === $status ) && ! isset( $args['key'] ) && in_array( $code, array( 'invalid_key', 'connection_revoked', 'unauthorized', 'http_401' ), true ) ) {
			$connection->mark_rejected( $generation );
		}
		$data = array( 'status' => $status );
		if ( 429 === $status ) {
			$header              = wp_remote_retrieve_header( $response, 'retry-after' );
			$delay               = is_numeric( $header ) ? (int) $header : ( strtotime( (string) $header ) - time() );
			$data['retry_after'] = max( MINUTE_IN_SECONDS, min( DAY_IN_SECONDS, $delay ) );
			if ( ! $this->store_retry_after( $generation, $data['retry_after'] ) && ! $connection->is_current( $generation ) ) {
				return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ) );
			}
		}
		return new WP_Error(
			'beacon_api_' . $code,
			$this->message_for( $status, $code ),
			$data
		);
	}

	/** Remaining allocator headroom after a reserve for WordPress/error handling. */
	private function memory_headroom() {
		$setting = trim( (string) ini_get( 'memory_limit' ) );
		if ( '-1' === $setting ) {
			return PHP_INT_MAX;
		}
		if ( ! preg_match( '/^([0-9]+)\s*([KMG]?)$/iD', $setting, $match ) ) {
			return 0;
		}
		$scale = array(
			''  => 1,
			'K' => 1024,
			'M' => 1048576,
			'G' => 1073741824,
		);
		$limit = (float) $match[1] * $scale[ strtoupper( $match[2] ) ];
		return max( 0, min( PHP_INT_MAX, $limit ) - memory_get_usage( true ) - self::MEMORY_RESERVE_BYTES );
	}

	/**
	 * Constant-space structural preflight; no JSON strings/arrays are allocated.
	 * Count keys, scalar values and containers, including duplicate object keys.
	 * JSON syntax/UTF-8 validation still belongs to the single bounded decoder.
	 * 1 KiB per token, four copies of string bytes and 1 MiB parser slack are a
	 * conservative allocation allowance, not a universal PHP peak-memory proof.
	 *
	 * @param string $raw Bounded encoded JSON body.
	 * @return bool Whether the structural allocation estimate fits headroom.
	 */
	private function json_fits_memory( $raw ) {
		$bytes     = strlen( $raw );
		$values    = 0;
		$depth     = 0;
		$string    = false;
		$primitive = false;
		$budget    = min( self::MAX_JSON_VALUES, (int) floor( ( $this->memory_headroom() - 4 * $bytes - 1048576 ) / 1024 ) );
		if ( $budget < 1 ) {
			return false;
		}
		for ( $i = 0; $i < $bytes; ++$i ) {
			$char = $raw[ $i ];
			if ( $string ) {
				if ( '\\' === $char ) {
					++$i;
				} elseif ( '"' === $char ) {
					$string = false;
				}
				continue;
			}
			if ( '"' === $char ) {
				$string    = true;
				$primitive = false;
				++$values;
			} elseif ( '{' === $char || '[' === $char ) {
				$primitive = false;
				++$values;
				if ( ++$depth > self::MAX_JSON_DEPTH ) {
					return false;
				}
			} elseif ( '}' === $char || ']' === $char ) {
				--$depth;
				$primitive = false;
			} elseif ( false !== strpos( ",: \t\r\n", $char ) ) {
				$primitive = false;
			} elseif ( ! $primitive ) {
				$primitive = true;
				++$values;
			}
			if ( $values > $budget ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Resource refusals stay retryable even for otherwise terminal HTTP codes.
	 *
	 * @param int $status Observed HTTP status.
	 * @return WP_Error Retryable resource-budget refusal.
	 */
	private function response_budget_error( $status ) {
		return new WP_Error(
			'beacon_api_response_too_large',
			__( 'Beacon returned a response that exceeded the safe response budget. The request will need to be retried.', 'mantar-beacon-answer-readiness' ),
			array( 'http_status' => (int) $status )
		);
	}

	/**
	 * Validate the three durable-report receipts from plugin/router.ts/store.ts.
	 * Approve and writes return only {id: UUID}; they do not echo page/field/value.
	 * Reject returns {rejected: boolean, draftId: UUID}, including false on replay.
	 * Other routes receive the JSON-object check above, not full schema validation.
	 *
	 * @param string $method HTTP method.
	 * @param string $path Request path, possibly with a query string.
	 * @param array  $payload Decoded object.
	 * @return bool
	 */
	private function valid_acknowledgement( $method, $path, array $payload ) {
		if ( 'POST' !== strtoupper( $method ) ) {
			return true;
		}
		$route = (string) wp_parse_url( $path, PHP_URL_PATH );
		$uuid  = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';
		if ( preg_match( '#^/api/beacon/plugin/writes/?$#', $route ) || preg_match( '#^/api/beacon/plugin/pages/[^/]+/approve/?$#', $route ) ) {
			return isset( $payload['id'] ) && is_string( $payload['id'] ) && 1 === preg_match( $uuid, $payload['id'] );
		}
		if ( preg_match( '#^/api/beacon/plugin/pages/[^/]+/drafts/([^/]+)/reject/?$#', $route, $match ) ) {
			return isset( $payload['rejected'], $payload['draftId'] ) && is_bool( $payload['rejected'] ) && is_string( $payload['draftId'] ) && 1 === preg_match( $uuid, $payload['draftId'] ) && rawurldecode( $match[1] ) === $payload['draftId'];
		}
		if ( preg_match( '#^/api/beacon/plugin/crawler-hits/?$#', $route ) ) {
			return isset( $payload['counted'], $payload['dropped'], $payload['duplicate'] ) && is_int( $payload['counted'] ) && is_int( $payload['dropped'] ) && is_bool( $payload['duplicate'] );
		}
		return true;
	}

	/**
	 * A plain-language message for a failed request.
	 *
	 * @param int    $status HTTP status.
	 * @param string $code   Beacon error code.
	 * @return string
	 */
	public function message_for( $status, $code ) {
		if ( 'test_workspace_expired' === $code ) {
			return __( 'Beacon could not confirm this test site’s access. Ask your Beacon administrator to check it before reconnecting.', 'mantar-beacon-answer-readiness' );
		}
		if ( 'authentication_required' === $code ) {
			return __( 'Beacon could not verify access for this request. Ask your Beacon administrator to check the connection before replacing its key.', 'mantar-beacon-answer-readiness' );
		}
		if ( 401 === $status || in_array( $code, array( 'invalid_key', 'connection_revoked' ), true ) ) {
			return __( 'Beacon did not accept this connection key. Check that you copied the whole key, or create a new one in Beacon.', 'mantar-beacon-answer-readiness' );
		}
		if ( 'domain_mismatch' === $code ) {
			return __( 'This key belongs to a different website in Beacon.', 'mantar-beacon-answer-readiness' );
		}
		if ( 'beacon_plan_inactive' === $code ) {
			return __( 'Your Beacon workspace has no active plan. Renew it in Beacon, or talk to us about Beacon for Business or Beacon for Agencies. Beacon picks up where it left off once the plan is active.', 'mantar-beacon-answer-readiness' );
		}
		if ( 403 === $status ) {
			return __( 'Your Beacon workspace does not allow this. Check the workspace plan and your role in Beacon.', 'mantar-beacon-answer-readiness' );
		}
		if ( 429 === $status ) {
			return __( 'Beacon is receiving too many requests from this site. It will try again shortly.', 'mantar-beacon-answer-readiness' );
		}
		if ( 409 === $status || 'stage_not_applicable' === $code ) {
			return __( 'This page has moved to another stage in Beacon. Refresh its drafts before trying again. Your saved WordPress content is unchanged by this response.', 'mantar-beacon-answer-readiness' );
		}
		if ( $status >= 500 ) {
			return __( 'Beacon is temporarily unavailable. Try again in a few minutes.', 'mantar-beacon-answer-readiness' );
		}
		/* translators: %d: HTTP status code. */
		return sprintf( __( 'Beacon returned an unexpected response (%d).', 'mantar-beacon-answer-readiness' ), $status );
	}
}
