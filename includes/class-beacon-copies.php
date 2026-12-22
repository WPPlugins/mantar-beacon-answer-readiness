<?php
/**
 * Other installed copies of Beacon.
 *
 * The download from Beacon lives in the beacon folder; the WordPress.org copy lives in its own folder. Both use the
 * same options, so they share one connection and one Undo history. Deleting the old copy from Plugins would run its
 * uninstaller, which disconnects the site and erases that history for the copy that stays. This class finds the
 * other copy and removes its files without running its uninstaller.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds and safely removes other copies of Beacon.
 */
class Beacon_Copies {

	/** Every text domain Beacon has shipped with. */
	const TEXT_DOMAINS = array( 'beacon', 'beacon-by-mantar-ai', 'mantar-beacon-answer-readiness' );

	/** Hooks. */
	public function register() {
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'network_admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_post_beacon_remove_copy', array( $this, 'admin_post_remove' ) );
	}

	/**
	 * Basenames of installed Beacon copies other than $current. Matched on the main file, the author and a text domain
	 * Beacon has used, so another vendor's plugin named Beacon never matches.
	 *
	 * @param string $current Basename of the copy asking.
	 * @return string[]
	 */
	public static function others( $current ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$found = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( $file !== $current && 'beacon.php' === basename( $file ) && '.' !== dirname( $file ) && 'Prompeteer' === $data['Author'] && in_array( $data['TextDomain'], self::TEXT_DOMAINS, true ) ) {
				$found[] = $file;
			}
		}
		return $found;
	}

	/**
	 * This copy's basename.
	 *
	 * @return string
	 */
	private function current_basename() {
		return plugin_basename( BEACON_PLUGIN_FILE );
	}

	/**
	 * Warn on the Plugins and Beacon screens, where someone would delete a plugin. Reading every plugin header costs
	 * a folder scan, so other screens are skipped.
	 */
	public function notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! current_user_can( 'delete_plugins' ) || ( 'plugins' !== $screen->base && false === strpos( (string) $screen->id, 'beacon' ) ) ) {
			return;
		}
		foreach ( self::others( $this->current_basename() ) as $file ) {
			echo '<div class="notice notice-warning"><p>';
			/* translators: %s: plugin folder name. */
			echo esc_html( sprintf( __( 'Another copy of Beacon is installed in the %s folder. Remove it here, not from Plugins: deleting it from Plugins runs its uninstaller, which disconnects this site from Beacon and erases its Undo history.', 'mantar-beacon-answer-readiness' ), dirname( $file ) ) );
			echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
			echo '<input type="hidden" name="action" value="beacon_remove_copy" />';
			echo '<input type="hidden" name="plugin" value="' . esc_attr( $file ) . '" />';
			wp_nonce_field( 'beacon_remove_copy' );
			submit_button( __( 'Remove old copy', 'mantar-beacon-answer-readiness' ), 'secondary', 'submit', false );
			echo '</p></form></div>';
		}
	}

	/**
	 * Deactivate another Beacon copy and delete its folder without running its uninstaller.
	 *
	 * @param string $file Basename of the other copy.
	 * @return true|WP_Error
	 */
	public function remove( $file ) {
		if ( ! current_user_can( 'delete_plugins' ) ) {
			return new WP_Error( 'beacon_copy_forbidden', __( 'Only someone who can delete plugins can remove this copy.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( ! in_array( $file, self::others( $this->current_basename() ), true ) ) {
			return new WP_Error( 'beacon_copy_unknown', __( 'That is not another copy of Beacon, so nothing was removed.', 'mantar-beacon-answer-readiness' ) );
		}
		deactivate_plugins( $file, true );
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		global $wp_filesystem;
		if ( ! WP_Filesystem() || ! $wp_filesystem->delete( trailingslashit( WP_PLUGIN_DIR ) . dirname( $file ), true ) ) {
			return new WP_Error( 'beacon_copy_files', __( 'The old copy was deactivated but its files could not be deleted. Ask your host to remove its folder.', 'mantar-beacon-answer-readiness' ) );
		}
		wp_clean_plugins_cache( false );
		return true;
	}

	/** Form handler: remove another copy. */
	public function admin_post_remove() {
		if ( ! current_user_can( 'delete_plugins' ) ) {
			wp_die( esc_html__( 'Only someone who can delete plugins can remove this copy.', 'mantar-beacon-answer-readiness' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'beacon_remove_copy' );
		$result = $this->remove( isset( $_POST['plugin'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin'] ) ) : '' );
		beacon_flash( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : __( 'The old copy of Beacon was removed. This site is still connected.', 'mantar-beacon-answer-readiness' ) );
		wp_safe_redirect( beacon()->connect->settings_url() );
		exit;
	}
}
