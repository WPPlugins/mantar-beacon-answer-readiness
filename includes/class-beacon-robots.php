<?php
/**
 * Reversible AI-crawler rules for WordPress's virtual robots.txt.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/** Owns Beacon's virtual robots.txt additions. */
class Beacon_Robots {

	const OPTION = 'beacon_crawler_rules';
	const CRAWLERS = array(
		'GPTBot' => 'OpenAI', 'OAI-SearchBot' => 'OpenAI', 'ChatGPT-User' => 'OpenAI',
		'ClaudeBot' => 'Anthropic', 'Claude-SearchBot' => 'Anthropic', 'Claude-User' => 'Anthropic',
		'PerplexityBot' => 'Perplexity', 'Perplexity-User' => 'Perplexity', 'Google-Extended' => 'Google',
		'Applebot-Extended' => 'Apple', 'CCBot' => 'Common Crawl', 'Amazonbot' => 'Amazon',
		'meta-externalagent' => 'Meta', 'Bytespider' => 'ByteDance', 'cohere-ai' => 'Cohere',
		'DuckAssistBot' => 'DuckDuckGo', 'MistralAI-User' => 'Mistral AI', 'YouBot' => 'You.com',
	);

	public function register() {
		add_filter( 'robots_txt', array( $this, 'filter' ), 99, 2 );
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function menu() {
		add_submenu_page( Beacon_Admin_Home::PAGE, __( 'AI crawlers', 'mantar-beacon-answer-readiness' ), __( 'AI crawlers', 'mantar-beacon-answer-readiness' ), 'manage_options', 'beacon-crawlers', array( $this, 'render' ) );
	}

	public function enqueue( $hook ) {
		if ( ! in_array( $hook, array( 'beacon_page_beacon-crawlers', 'beacon_page_beacon-llms' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'beacon-admin', BEACON_PLUGIN_URL . 'assets/css/admin.css', array(), BEACON_VERSION );
		wp_enqueue_script( 'beacon-site-controls', BEACON_PLUGIN_URL . 'assets/js/site-controls.js', array( 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n' ), BEACON_VERSION, true );
		wp_localize_script( 'beacon-site-controls', 'beaconSiteControls', array( 'restPath' => '/beacon/v1/site/', 'crawlers' => self::CRAWLERS ) );
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap beacon-wrap"><h1>' . esc_html__( 'AI crawlers', 'mantar-beacon-answer-readiness' ) . '</h1><p>' . esc_html__( 'Choose which named AI crawlers WordPress allows through its virtual robots.txt. Blocking always asks first.', 'mantar-beacon-answer-readiness' ) . '</p><div id="beacon-site-controls" data-view="robots"></div></div>';
	}

	public function physical() {
		return is_file( ABSPATH . 'robots.txt' );
	}

	public function rules() {
		$rules = get_option( self::OPTION, array() );
		return is_array( $rules ) ? array_intersect_key( $rules, self::CRAWLERS ) : array();
	}

	public function lines( $rules = null ) {
		$lines = array();
		foreach ( null === $rules ? $this->rules() : $rules as $token => $allowed ) {
			if ( ! isset( self::CRAWLERS[ $token ] ) ) {
				continue;
			}
			$lines[] = 'User-agent: ' . $token;
			$lines[] = ( $allowed ? 'Allow' : 'Disallow' ) . ': /';
			$lines[] = '';
		}
		return rtrim( implode( "\n", $lines ) );
	}

	public function filter( $output, $public ) {
		unset( $public );
		if ( $this->physical() ) {
			return $output;
		}
		$lines = $this->lines();
		return '' === $lines ? $output : rtrim( (string) $output ) . "\n\n# Beacon AI crawler rules\n" . $lines . "\n";
	}

	public function set( $token, $allowed ) {
		return Beacon_Site_Journal::change( self::OPTION, function () use ( $token, $allowed ) {
			return $this->set_locked( $token, $allowed );
		} );
	}

	private function set_locked( $token, $allowed ) {
		$token = sanitize_text_field( wp_unslash( $token ) );
		if ( ! isset( self::CRAWLERS[ $token ] ) ) {
			return new WP_Error( 'beacon_unknown_crawler', __( 'Beacon does not recognize that crawler.', 'mantar-beacon-answer-readiness' ), array( 'status' => 400 ) );
		}
		if ( $this->physical() ) {
			return new WP_Error( 'beacon_physical_robots', __( 'This site has a physical robots.txt file. Add the shown lines to that file instead.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		$previous         = get_option( self::OPTION, null );
		$before           = $this->rules();
		$after            = $before;
		$after[ $token ]  = (bool) $allowed;
		update_option( self::OPTION, $after, false );
		if ( $this->rules() !== $after || ! $this->has_root_rule( $token, $allowed ) ) {
			return new WP_Error( 'beacon_robots_overridden', __( 'Changed by another plugin.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		return Beacon_Site_Journal::record( 'robots', array( 'value' => $previous ), $after );
	}

	/** Verify the effective virtual output, including filters applied after Beacon. */
	private function has_root_rule( $token, $allowed ) {
		$output = apply_filters( 'robots_txt', "User-agent: *\n", (bool) get_option( 'blog_public' ) );
		$agents = array();
		$directives = false;
		$root = array();
		foreach ( preg_split( '/\r\n|\n|\r/', (string) $output ) as $line ) {
			$line = trim( explode( '#', $line, 2 )[0] );
			if ( false === strpos( $line, ':' ) ) {
				continue;
			}
			list( $name, $value ) = array_map( 'trim', explode( ':', $line, 2 ) );
			$name = strtolower( $name );
			if ( 'user-agent' === $name ) {
				if ( $directives ) {
					$agents = array();
					$directives = false;
				}
				$agents[] = strtolower( $value );
			} elseif ( in_array( $name, array( 'allow', 'disallow' ), true ) ) {
				$directives = true;
				if ( '/' === $value && in_array( strtolower( $token ), $agents, true ) ) {
					$root[ $name ] = true;
				}
			}
		}
		// Equally specific Allow wins under the robots exclusion protocol.
		return $allowed ? isset( $root['allow'] ) : isset( $root['disallow'] ) && ! isset( $root['allow'] );
	}

	public function undo( $id ) {
		return Beacon_Site_Journal::change( self::OPTION, function () use ( $id ) {
			return $this->undo_locked( $id );
		} );
	}

	private function undo_locked( $id ) {
		if ( $this->physical() ) {
			return new WP_Error( 'beacon_physical_robots', __( 'A physical robots.txt file controls this site.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		$record = Beacon_Site_Journal::get( $id );
		if ( ! $record || ! empty( $record['undone_at'] ) || 'robots' !== $record['kind'] || $this->rules() !== Beacon_Site_Journal::value( $record['written_hex'] ) ) {
			return new WP_Error( 'beacon_robots_undo_conflict', __( 'Changed by another plugin.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		$previous = Beacon_Site_Journal::value( $record['previous_hex'] );
		$previous = is_array( $previous ) && array_key_exists( 'value', $previous ) ? $previous['value'] : $previous;
		if ( null === $previous ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $previous, false );
		}
		if ( get_option( self::OPTION, null ) !== $previous ) {
			return new WP_Error( 'beacon_robots_undo_failed', __( 'Beacon could not restore the previous crawler rules.', 'mantar-beacon-answer-readiness' ), array( 'status' => 500 ) );
		}
		if ( ! Beacon_Site_Journal::mark_undone( $id ) ) {
			return new WP_Error( 'beacon_undo_record_failed', __( 'Beacon could not verify the undo record.', 'mantar-beacon-answer-readiness' ), array( 'status' => 500 ) );
		}
		return $record;
	}
}
