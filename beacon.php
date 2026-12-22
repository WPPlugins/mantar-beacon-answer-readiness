<?php
/**
 * Plugin Name:       Mantar Beacon Answer Readiness
 * Plugin URI:        https://prompeteer.ai/beacon
 * Description:       See how ready your pages are for AI answers, and review Beacon's suggested improvements before anything changes on your site.
 * Version:           1.2.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Prompeteer
 * Author URI:        https://prompeteer.ai
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mantar-beacon-answer-readiness
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

// A second copy of Beacon (the WordPress.org copy beside one downloaded from Beacon) pauses instead of failing
// with a fatal error; the running copy offers to remove the other one safely.
if ( defined( 'BEACON_VERSION' ) ) {
	$beacon_paused_folder = basename( __DIR__ );
	add_action(
		'admin_notices',
		static function () use ( $beacon_paused_folder ) {
			if ( current_user_can( 'activate_plugins' ) ) {
				/* translators: %s: plugin folder name. */
				printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( sprintf( __( 'Two copies of Beacon are active. The copy in the %s folder is paused. Deactivate one of them.', 'mantar-beacon-answer-readiness' ), $beacon_paused_folder ) ) );
			}
		}
	);
	unset( $beacon_paused_folder );
	return;
}

define( 'BEACON_VERSION', '1.2.2' );
define( 'BEACON_PLUGIN_FILE', __FILE__ );
define( 'BEACON_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BEACON_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once BEACON_PLUGIN_DIR . 'includes/class-beacon-plugin.php';

if ( ! function_exists( 'beacon' ) ) {
	/**
	 * The Beacon plugin instance. Declared conditionally so PHP does not declare it while compiling a second copy,
	 * before that copy's early return above can run.
	 *
	 * @return Beacon_Plugin
	 */
	function beacon() {
		return Beacon_Plugin::instance();
	}
}

beacon()->boot();

register_activation_hook( __FILE__, array( 'Beacon_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Beacon_Plugin', 'deactivate' ) );
