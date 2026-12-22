<?php
/**
 * Local llms.txt output that defers to an SEO plugin owner.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/** Serves the site's llms.txt without contacting Beacon. */
class Beacon_Llms {

	const OPTION = 'beacon_llms_enabled';

	public function register() {
		add_action( 'init', array( $this, 'rewrite' ), 99 );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_action( 'template_redirect', array( $this, 'serve' ), 1 );
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
	}

	public function menu() {
		add_submenu_page( Beacon_Admin_Home::PAGE, __( 'llms.txt', 'mantar-beacon-answer-readiness' ), __( 'llms.txt', 'mantar-beacon-answer-readiness' ), 'manage_options', 'beacon-llms', array( $this, 'render' ) );
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap beacon-wrap"><h1>' . esc_html__( 'llms.txt', 'mantar-beacon-answer-readiness' ) . '</h1><p>' . esc_html__( 'See who publishes the site index that AI services can read.', 'mantar-beacon-answer-readiness' ) . '</p><div id="beacon-site-controls" data-view="llms"></div></div>';
	}

	public function rewrite() {
		add_rewrite_tag( '%beacon_llms%', '1' );
		if ( 'Beacon' !== $this->owner() ) {
			return;
		}
		add_rewrite_rule( '^llms\.txt$', 'index.php?beacon_llms=1', 'top' );
	}

	public function query_vars( $vars ) {
		$vars[] = 'beacon_llms';
		return $vars;
	}

	/** The component that owns llms.txt, or Beacon. */
	public function owner() {
		$forced = sanitize_text_field( (string) apply_filters( 'beacon_llms_owner', '' ) );
		if ( '' !== $forced ) {
			return $forced;
		}
		if ( function_exists( 'YoastSEO' ) && YoastSEO()->helpers->options->get( 'enable_llms_txt', false ) ) {
			return Beacon_Seo::NAMES['yoast'];
		}
		global $wp_rewrite;
		if ( defined( 'RANK_MATH_VERSION' ) && $wp_rewrite instanceof WP_Rewrite && in_array( 'index.php?llms_txt=1', (array) $wp_rewrite->extra_rules_top, true ) ) {
			return Beacon_Seo::NAMES['rankmath'];
		}
		if ( function_exists( 'aioseo' ) && aioseo()->options->sitemap->llms->enable ) {
			return Beacon_Seo::NAMES['aioseo'];
		}
		if ( defined( 'SEOPRESS_PRO_VERSION' ) && $wp_rewrite instanceof WP_Rewrite ) {
			foreach ( (array) $wp_rewrite->extra_rules_top as $pattern => $target ) {
				if ( false !== strpos( $pattern, 'llms' ) && false !== strpos( $target, 'seopress' ) ) {
					return Beacon_Seo::NAMES['seopress'];
				}
			}
		}
		if ( is_file( ABSPATH . 'llms.txt' ) ) {
			return __( 'A file on this site', 'mantar-beacon-answer-readiness' );
		}
		return 'Beacon';
	}

	public function enabled() {
		return (bool) get_option( self::OPTION, true );
	}

	/** Build a bounded, plain-text index from public WordPress content. */
	public function content() {
		$lines = array( '# ' . wp_strip_all_tags( get_bloginfo( 'name' ) ) );
		$tagline = wp_strip_all_tags( get_bloginfo( 'description' ) );
		if ( '' !== $tagline ) {
			$lines[] = '';
			$lines[] = '> ' . $tagline;
		}
		$posts = get_posts(
			array(
				'post_type'      => array_values( array_intersect( array( 'page', 'post', 'product' ), get_post_types( array( 'public' => true ) ) ) ),
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => 50,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		if ( $posts ) {
			$lines[] = '';
			$lines[] = '## Pages';
		}
		foreach ( $posts as $post ) {
			$url = get_permalink( $post );
			if ( $url ) {
				$lines[] = '- [' . wp_strip_all_tags( get_the_title( $post ) ) . '](' . esc_url_raw( $url ) . ')';
			}
		}
		return implode( "\n", $lines ) . "\n";
	}

	public function serve() {
		if ( ! get_query_var( 'beacon_llms' ) || ! $this->enabled() || 'Beacon' !== $this->owner() ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=' . get_option( 'blog_charset', 'UTF-8' ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $this->content(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text response with nosniff, stripped titles and sanitized URLs.
		exit;
	}

	/** Change local output and journal the exact previous setting. */
	public function set_enabled( $enabled ) {
		return Beacon_Site_Journal::change( self::OPTION, function () use ( $enabled ) {
			return $this->set_enabled_locked( $enabled );
		} );
	}

	private function set_enabled_locked( $enabled ) {
		if ( 'Beacon' !== $this->owner() ) {
			return new WP_Error( 'beacon_llms_owner', __( 'Another publisher manages llms.txt.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		$before = get_option( self::OPTION, null );
		$after  = $enabled ? '1' : '0';
		update_option( self::OPTION, $after, false );
		if ( get_option( self::OPTION, true ) !== $after ) {
			return new WP_Error( 'beacon_llms_write_failed', __( 'Beacon could not change llms.txt.', 'mantar-beacon-answer-readiness' ), array( 'status' => 500 ) );
		}
		return Beacon_Site_Journal::record( 'llms', array( 'value' => $before ), $after );
	}

	public function undo( $id ) {
		return Beacon_Site_Journal::change( self::OPTION, function () use ( $id ) {
			return $this->undo_locked( $id );
		} );
	}

	private function undo_locked( $id ) {
		$record = Beacon_Site_Journal::get( $id );
		if ( 'Beacon' !== $this->owner() || ! $record || ! empty( $record['undone_at'] ) || 'llms' !== $record['kind'] || (string) get_option( self::OPTION, '' ) !== Beacon_Site_Journal::value( $record['written_hex'] ) ) {
			return new WP_Error( 'beacon_llms_undo_conflict', __( 'llms.txt changed after Beacon saved it.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		$previous = Beacon_Site_Journal::value( $record['previous_hex'] );
		$previous = is_array( $previous ) ? $previous['value'] : $previous;
		if ( null === $previous ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $previous, false );
		}
		if ( get_option( self::OPTION, null ) !== $previous ) {
			return new WP_Error( 'beacon_llms_undo_failed', __( 'Beacon could not restore the previous llms.txt setting.', 'mantar-beacon-answer-readiness' ), array( 'status' => 500 ) );
		}
		if ( ! Beacon_Site_Journal::mark_undone( $id ) ) {
			return new WP_Error( 'beacon_undo_record_failed', __( 'Beacon could not verify the undo record.', 'mantar-beacon-answer-readiness' ), array( 'status' => 500 ) );
		}
		return $record;
	}
}
