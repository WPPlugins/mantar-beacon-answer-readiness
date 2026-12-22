<?php
/**
 * AI crawler visits, counted on this site and sent to Beacon as counts.
 *
 * Every front-end request first meets one cheap string check on the user agent.
 * A visitor who is not a known AI crawler returns at once: no query, no option,
 * no remote call. A crawler visit adds one to a counter with a single atomic SQL
 * statement. The hourly maintenance run sends the counts through the API client.
 * Only the crawler's roster token, the page path without its query string, the
 * day and a count ever leave the site. No address, no cookie, no page content.
 *
 * Beacon counts them only after the owner chooses WordPress in its route picker.
 * Until then it answers 409 route_not_chosen, the tallies are dropped and counting
 * pauses for a day. Pages served from a page cache never reach WordPress, so this
 * can undercount on cached sites.
 *
 * The token list mirrors shared/beacon-bot-roster.ts. A test in the Beacon app
 * fails when the two differ.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * AI crawler tally and send.
 */
class Beacon_Crawler_Hits {

	const PATH              = '/api/beacon/plugin/crawler-hits';
	const COUNT_PREFIX      = 'beacon_crawler_n_';
	const META_PREFIX       = 'beacon_crawler_m_';
	const PAUSE_TRANSIENT   = 'beacon_crawler_pause';
	const PAUSE_SECONDS     = DAY_IN_SECONDS;
	const MAX_PAGES_PER_DAY = 300;
	const MAX_PAGE_LENGTH   = 1024;
	const MAX_SEND_ROWS     = 1500;
	const KEEP_DAYS         = 14;
	const OTHER_PAGES       = '(other pages)';
	/**
	 * Encoded rows per send, under the 256,000 bytes Beacon accepts (PLUGIN_CRAWLER_HITS_MAX_BYTES in
	 * server/beacon/plugin/crawler-hits.ts) with room for the day headers and batch id. Rows that do not
	 * fit wait for the next send, so long page paths never make a batch Beacon refuses on every retry.
	 */
	const MAX_SEND_BYTES = 240000;

	/**
	 * The batch on its way to Beacon: its random id, its days and the counts it carries. A retry resends exactly
	 * this, so Beacon applies it once, and the next batch gets a new id, so equal counts later are not taken for a
	 * duplicate.
	 */
	const PENDING_OPTION = 'beacon_crawler_pending';

	/**
	 * Beacon's own tag. Its test and audit requests carry a crawler's name with this appended; they are never that crawler.
	 */
	const OWN_TOKEN = 'PrompeteerAEOBot';

	/**
	 * Roster tokens that appear in logs, matched case-insensitively.
	 */
	const TOKENS = array(
		'GPTBot',
		'OAI-SearchBot',
		'ChatGPT-User',
		'OAI-AdsBot',
		'ClaudeBot',
		'Claude-SearchBot',
		'Claude-User',
		'anthropic-ai',
		'Claude-Web',
		'Googlebot',
		'Google-CloudVertexBot',
		'GoogleAgent-Mariner',
		'PerplexityBot',
		'Perplexity-User',
		'Bingbot',
		'Applebot',
		'CCBot',
		'DuckDuckBot',
		'DuckAssistBot',
		'MistralAI-User',
		'MistralAI-Index',
		'Meta-ExternalAgent',
		'meta-externalfetcher',
		'FacebookBot',
		'Amazonbot',
		'Bytespider',
		'cohere-ai',
		'cohere-training-data-crawler',
		'Ai2Bot',
		'Ai2Bot-Dolma',
		'YouBot',
		'GrokBot',
		'Grok-DeepSearch',
		'DeepSeekBot',
		'PanguBot',
		'Webzio-Extended',
		'omgili',
		'Diffbot',
		'Brightbot',
		'Timpibot',
	);

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'record' ), 1 );
		add_action( Beacon_Importer::MAINT_HOOK, array( $this, 'flush' ) );
	}

	/**
	 * The longest roster token the user agent claims, or an empty string.
	 *
	 * @param string $user_agent User agent.
	 * @return string
	 */
	public static function match_token( $user_agent ) {
		if ( ! is_string( $user_agent ) || strlen( $user_agent ) < 3 || false !== stripos( $user_agent, self::OWN_TOKEN ) ) {
			return '';
		}
		$found = '';
		foreach ( self::TOKENS as $token ) {
			if ( strlen( $token ) > strlen( $found ) && false !== stripos( $user_agent, $token ) ) {
				$found = $token;
			}
		}
		return $found;
	}

	/**
	 * Count this request when it is an AI crawler reading a page.
	 */
	public function record() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only matched against a fixed token list; never stored or echoed.
		$token = self::match_token( isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '' );
		if ( '' === $token ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) || ! beacon()->connection->is_connected() || get_transient( self::PAUSE_TRANSIENT ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_uri() keeps only printable ASCII.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? self::clean_uri( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '/';
		$this->tally( $token, self::normalize_path( $uri ), gmdate( 'Y-m-d' ) );
	}

	/**
	 * The request address as printable ASCII. sanitize_text_field() would delete percent-encoded bytes, so every
	 * non-Latin page collapsed into one mangled label; instead keep them and encode any raw byte outside ASCII.
	 * Markup characters are encoded too, so the label is safe wherever Beacon shows it.
	 *
	 * @param string $uri Raw request URI.
	 * @return string
	 */
	public static function clean_uri( $uri ) {
		return (string) preg_replace_callback(
			'/[^\x21-\x7E]|[<>"\'`]/',
			static function ( $found ) {
				return ' ' === $found[0] ? ' ' : rawurlencode( $found[0] );
			},
			$uri
		);
	}

	/**
	 * The page path with the query string and fragment removed.
	 *
	 * @param string $uri Request URI.
	 * @return string
	 */
	public static function normalize_path( $uri ) {
		$path = preg_split( '/[?#\s]/', $uri, 2 );
		$path = isset( $path[0] ) ? (string) $path[0] : '';
		if ( '' === $path ) {
			return '/';
		}
		$path = '/' === $path[0] ? $path : '/' . $path;
		return substr( $path, 0, self::MAX_PAGE_LENGTH );
	}

	/**
	 * Add one visit. One atomic statement for the counter, one for its label.
	 *
	 * @param string $token Roster token.
	 * @param string $path  Page path.
	 * @param string $day   UTC day, YYYY-MM-DD.
	 */
	private function tally( $token, $path, $day ) {
		global $wpdb;
		$key = md5( $token . "\n" . $path );
		$new = $this->touch_meta( $day, $key, $token, $path );
		if ( $new && $this->pages_on( $day ) > self::MAX_PAGES_PER_DAY ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $wpdb->options, array( 'option_name' => self::META_PREFIX . $day . '_' . $key ) );
			$path = self::OTHER_PAGES;
			$key  = md5( $token . "\n" . $path );
			$this->touch_meta( $day, $key, $token, $path );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 1",
				self::COUNT_PREFIX . $day . '_' . $key
			)
		);
	}

	/**
	 * Insert the label row once.
	 *
	 * @param string $day   Day.
	 * @param string $key   Hash of token and path.
	 * @param string $token Roster token.
	 * @param string $path  Page path.
	 * @return bool Whether the row is new.
	 */
	private function touch_meta( $day, $key, $token, $path ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$affected = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_name = option_name",
				self::META_PREFIX . $day . '_' . $key,
				wp_json_encode(
					array(
						't' => $token,
						'p' => $path,
					)
				)
			)
		);
		return 1 === (int) $affected;
	}

	/**
	 * How many distinct pages are counted for a day.
	 *
	 * @param string $day Day.
	 * @return int
	 */
	private function pages_on( $day ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::META_PREFIX . $day . '_' ) . '%' ) );
	}

	/**
	 * Send the counts. True when nothing needed sending or Beacon took them.
	 *
	 * @return bool
	 */
	public function flush() {
		if ( ! beacon()->connection->is_connected() ) {
			return true;
		}
		$this->drop_expired();
		$pending = get_option( self::PENDING_OPTION );
		if ( ! is_array( $pending ) || ! isset( $pending['id'], $pending['days'], $pending['sent'], $pending['at'] ) || (int) $pending['at'] < time() - self::KEEP_DAYS * DAY_IN_SECONDS ) {
			$pending = $this->next_batch();
			if ( ! $pending ) {
				delete_option( self::PENDING_OPTION );
				return true;
			}
			update_option( self::PENDING_OPTION, $pending, false );
		}
		$response = beacon()->api->post(
			self::PATH,
			array(
				'batchId' => $pending['id'],
				'days'    => $pending['days'],
			)
		);
		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && 409 === (int) $data['status'] ) {
				// Beacon will not take them until the owner picks WordPress: drop the tallies and stop counting for a day.
				$this->clear_all();
				set_transient( self::PAUSE_TRANSIENT, 1, self::PAUSE_SECONDS );
			}
			return false;
		}
		if ( ! isset( $response['counted'], $response['dropped'], $response['duplicate'] ) ) {
			return false;
		}
		$this->subtract( $pending['sent'] );
		delete_option( self::PENDING_OPTION );
		return true;
	}

	/**
	 * The next batch from the stored counts, largest first and within Beacon's size limit, or null when none wait.
	 *
	 * @return array|null
	 */
	private function next_batch() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$counts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d",
				$wpdb->esc_like( self::COUNT_PREFIX ) . '%',
				self::MAX_SEND_ROWS * 2
			),
			ARRAY_A
		);
		if ( is_array( $counts ) ) {
			usort(
				$counts,
				static function ( $a, $b ) {
					return (int) $b['option_value'] <=> (int) $a['option_value'];
				}
			);
			$counts = array_slice( $counts, 0, self::MAX_SEND_ROWS );
		}
		if ( ! $counts ) {
			return null;
		}
		$sent  = array();
		$days  = array();
		$bytes = 0;
		foreach ( $counts as $row ) {
			$suffix = substr( $row['option_name'], strlen( self::COUNT_PREFIX ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$meta  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::META_PREFIX . $suffix ) );
			$label = json_decode( $meta, true );
			$day   = substr( $suffix, 0, 10 );
			if ( ! is_array( $label ) || ! isset( $label['t'], $label['p'] ) ) {
				continue;
			}
			$tally  = array(
				'userAgent' => (string) $label['t'],
				'path'      => (string) $label['p'],
				'requests'  => (int) $row['option_value'],
			);
			$bytes += strlen( (string) wp_json_encode( $tally ) ) + 1;
			if ( $bytes > self::MAX_SEND_BYTES ) {
				break;
			}
			$sent[ $row['option_name'] ] = (int) $row['option_value'];
			$days[ $day ][]              = $tally;
		}
		if ( ! $days ) {
			return null;
		}
		ksort( $days );
		$batch = array();
		foreach ( $days as $day => $rows ) {
			$batch[] = array(
				'day'  => $day,
				'rows' => $rows,
			);
		}
		return array(
			'id'   => 'w' . str_replace( '-', '', wp_generate_uuid4() ),
			'days' => $batch,
			'sent' => $sent,
			'at'   => time(),
		);
	}

	/**
	 * Take away what was sent, so visits counted since stay for the next send.
	 *
	 * @param array $sent Option name => count sent.
	 */
	private function subtract( array $sent ) {
		global $wpdb;
		foreach ( $sent as $name => $count ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value - %d WHERE option_name = %s", $count, $name ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$left = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( null !== $left && (int) $left <= 0 ) {
				$suffix = substr( $name, strlen( self::COUNT_PREFIX ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $wpdb->options, array( 'option_name' => self::META_PREFIX . $suffix ) );
			}
		}
	}

	/**
	 * Forget days older than the window.
	 */
	private function drop_expired() {
		global $wpdb;
		$oldest = gmdate( 'Y-m-d', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		foreach ( array( self::COUNT_PREFIX, self::META_PREFIX ) as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
			foreach ( (array) $names as $name ) {
				if ( substr( $name, strlen( $prefix ), 10 ) < $oldest ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
				}
			}
		}
	}

	/**
	 * Delete every tally and label.
	 */
	public function clear_all() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( self::COUNT_PREFIX ) . '%',
				$wpdb->esc_like( self::META_PREFIX ) . '%'
			)
		);
		delete_option( self::PENDING_OPTION );
	}
}
