<?php
/**
 * Small shared helpers.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Normalise a host name for comparison: lower case, no "www.", no port, no trailing dot.
 *
 * @param string $host Host or URL.
 * @return string
 */
function beacon_normalize_host( $host ) {
	$host = trim( (string) $host );
	if ( false !== strpos( $host, '://' ) ) {
		$host = (string) wp_parse_url( $host, PHP_URL_HOST );
	}
	$host = strtolower( $host );
	$host = preg_replace( '/:\d+$/', '', $host );
	$host = rtrim( $host, '.' );
	if ( 0 === strpos( $host, 'www.' ) ) {
		$host = substr( $host, 4 );
	}
	return $host;
}

/**
 * This site's host, normalised.
 *
 * @return string
 */
function beacon_site_host() {
	return beacon_normalize_host( home_url() );
}

/**
 * Current UTC time as an ISO 8601 string, the format Beacon's API expects.
 *
 * @param int|null $timestamp Unix timestamp (default now).
 * @return string
 */
function beacon_iso_time( $timestamp = null ) {
	return gmdate( 'Y-m-d\TH:i:s\Z', null === $timestamp ? time() : (int) $timestamp );
}

/**
 * Format an ISO time from Beacon for display in the site's timezone.
 *
 * @param string $iso ISO 8601 time.
 * @return string Empty when unparseable.
 */
function beacon_format_time( $iso ) {
	$timestamp = is_numeric( $iso ) ? (int) $iso : strtotime( (string) $iso );
	if ( ! $timestamp ) {
		return '';
	}
	return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
}

/**
 * Store a one-time admin notice for the current user.
 *
 * @param string $type    success|error|warning|info.
 * @param string $message Plain-text message.
 */
function beacon_flash( $type, $message ) {
	set_transient(
		'beacon_notice_' . get_current_user_id(),
		array(
			'type'    => $type,
			'message' => $message,
		),
		MINUTE_IN_SECONDS * 5
	);
}

/**
 * Print and clear the current user's one-time notice.
 */
function beacon_print_flash() {
	$key    = 'beacon_notice_' . get_current_user_id();
	$notice = get_transient( $key );
	if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
		return;
	}
	delete_transient( $key );
	$type = in_array( $notice['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'info';
	printf(
		'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
		esc_attr( $type ),
		esc_html( $notice['message'] )
	);
}

/**
 * Post types Beacon reads: posts, pages and (with WooCommerce) products.
 *
 * @return string[]
 */
function beacon_post_types() {
	$types = array( 'post', 'page' );
	if ( beacon_has_woocommerce() ) {
		$types[] = 'product';
	}
	/**
	 * Filters the post types Beacon scores and imports. Only public types are kept.
	 *
	 * @param string[] $types Post type names.
	 */
	$types = (array) apply_filters( 'beacon_post_types', $types );
	$types = array_values(
		array_filter(
			array_map( 'sanitize_key', $types ),
			static function ( $type ) {
				$object = get_post_type_object( $type );
				return $object && $object->public;
			}
		)
	);
	return $types;
}

/**
 * Whether WooCommerce is active.
 *
 * @return bool
 */
function beacon_has_woocommerce() {
	return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
}
