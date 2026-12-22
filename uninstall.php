<?php
/**
 * Uninstall: remove every Beacon option, transient, scheduled task and post
 * meta key, on every site of a network. Values Beacon wrote into the site's
 * own content (titles, excerpts, alt text, Yoast SEO or Rank Math fields) stay:
 * they are the site's content now.
 *
 * @package Beacon
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Another installed copy of Beacon (the WordPress.org copy beside the download from Beacon) shares this site's
// connection and Undo history. Removing this copy's files must leave them for that copy.
if ( ! class_exists( 'Beacon_Copies', false ) ) {
	require_once __DIR__ . '/includes/class-beacon-copies.php';
}
if ( Beacon_Copies::others( WP_UNINSTALL_PLUGIN ) ) {
	return;
}

// WordPress runs uninstall.php with the plugin inactive. Load only credential
// storage and the API origin helper, without booting hooks or scheduling work.
require_once __DIR__ . '/includes/class-beacon-connection.php';
require_once __DIR__ . '/includes/class-beacon-api-client.php';

if ( ! function_exists( 'beacon_uninstall_site' ) ) {
	/**
	 * Remove Beacon's data from the current site.
	 */
	function beacon_uninstall_site() {
		global $wpdb;
		$connection = new Beacon_Connection();
		$connection->revoke_remote();

		$options = array( 'beacon_connection', 'beacon_consent', 'beacon_import_state', 'beacon_manual_selection_state', 'beacon_readiness_last', 'beacon_report_queue', 'beacon_last_push', 'beacon_unpublish_queue', 'beacon_pull_required', 'beacon_api_retry_after', 'beacon_auto_publish', 'beacon_llms_enabled', 'beacon_crawler_rules', 'beacon_crawler_pending', 'beacon_site_change_journal' );
		foreach ( $options as $option ) {
			delete_option( $option );
		}
		$transients = array( 'beacon_readiness', 'beacon_readiness_pages', 'beacon_import_lock', 'beacon_api_retry_after', 'beacon_unpublish_lock', 'beacon_crawler_pause' );
		foreach ( $transients as $transient ) {
			delete_transient( $transient );
		}

		// Rows with generated names: push delivery claims and per-user notices.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of rows whose names are not known in advance.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( 'beacon_push_' ) . '%',
				$wpdb->esc_like( '_transient_beacon_notice_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_beacon_notice_' ) . '%'
			)
		);
		// phpcs:enable
		// Delete only Beacon's generated durable records, invalidating cached options.
		foreach ( array( 'beacon_topic_handoff_', 'beacon_change_', 'beacon_report_item_', 'beacon_autoapply_item_', 'beacon_write_claim_', 'beacon_pull_cursor_', 'beacon_pull_lock_', 'beacon_page_result_', 'beacon_crawler_n_', 'beacon_crawler_m_' ) as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
			foreach ( $names as $name ) {
				delete_option( $name );
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$checkpoints = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_beacon_checkpoint_' ) . '%' ) );
		foreach ( $checkpoints as $checkpoint ) {
			delete_post_meta_by_key( $checkpoint );
		}

		$meta_keys = array( '_beacon_changes', '_beacon_page_id', '_beacon_sent_hash', '_beacon_schema', '_beacon_meta_description', '_beacon_seo_title', '_beacon_hash_lineage', '_beacon_agent_markdown' );
		foreach ( $meta_keys as $meta_key ) {
			delete_post_meta_by_key( $meta_key );
		}

		$hooks = array( 'beacon_import_batch', 'beacon_manual_selection_batch', 'beacon_sync_post', 'beacon_maintenance', 'beacon_pull_drafts' );
		foreach ( $hooks as $hook ) {
			wp_unschedule_hook( $hook );
			if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
				as_unschedule_all_actions( $hook );
			}
		}

		// Retire the stable per-blog guard only at final uninstall, never during
		// Disconnect, rotation, consent changes or ordinary plugin deactivation.
		delete_option( 'beacon_lifecycle_mutex' );

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}

if ( is_multisite() ) {
	$beacon_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $beacon_site_ids as $beacon_site_id ) {
		switch_to_blog( (int) $beacon_site_id );
		beacon_uninstall_site();
		restore_current_blog();
	}
} else {
	beacon_uninstall_site();
}
