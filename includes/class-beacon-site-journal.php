<?php
/**
 * Exact, bounded journals for site-level settings changed by Beacon.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/** Site-setting journal shared by robots and llms.txt. */
final class Beacon_Site_Journal {

	const OPTION = 'beacon_site_change_journal';
	const LIMIT  = 50;

	/** Keep the setting and its undo information in the same database transaction. */
	public static function change( $option, $operation ) {
		$store = beacon()->local_store;
		$error = new WP_Error( 'beacon_site_save_failed', __( 'Beacon could not save this change and its undo record.', 'mantar-beacon-answer-readiness' ), array( 'status' => 500 ) );
		if ( ! $store->begin() ) {
			return $error;
		}
		try {
			if ( ! $store->lock_lifecycle() ) {
				return $error;
			}
			// Lock even rows another writer updates through the WordPress option API.
			foreach ( array( self::OPTION, $option ) as $key ) {
				$store->raw( $key );
				wp_cache_delete( $key, 'options' );
			}
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			$result = $operation();
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return $store->commit() ? $result : $error;
		} finally {
			$store->rollback();
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( $option, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/** Return the latest available Undo for this control, including after a reload. */
	public static function latest( $kind ) {
		$records = get_option( self::OPTION, array() );
		foreach ( array_reverse( (array) $records ) as $record ) {
			if ( $kind === ( $record['kind'] ?? null ) && empty( $record['undone_at'] ) ) {
				return array( 'id' => $record['id'] );
			}
		}
		return null;
	}

	/** Record one completed setting write. */
	public static function record( $kind, $previous, $written ) {
		$id      = wp_generate_uuid4();
		$records = get_option( self::OPTION, array() );
		$records = is_array( $records ) ? $records : array();
		$records[ $id ] = array(
			'id'           => $id,
			'kind'         => sanitize_key( $kind ),
			'previous_hex' => bin2hex( maybe_serialize( $previous ) ),
			'written_hex'  => bin2hex( maybe_serialize( $written ) ),
			'created_at'   => time(),
			'undone_at'    => 0,
		);
		if ( count( $records ) > self::LIMIT ) {
			uasort( $records, static function ( $a, $b ) { return (int) $a['created_at'] <=> (int) $b['created_at']; } );
			$records = array_slice( $records, -self::LIMIT, null, true );
		}
		if ( ! update_option( self::OPTION, $records, false ) || $records !== beacon()->local_store->get( self::OPTION ) ) {
			return new WP_Error( 'beacon_journal_write_failed', __( 'Beacon could not save the undo record.', 'mantar-beacon-answer-readiness' ), array( 'status' => 500 ) );
		}
		return $records[ $id ];
	}

	/** Return a journal record, or null. */
	public static function get( $id ) {
		$records = get_option( self::OPTION, array() );
		return is_array( $records ) && isset( $records[ $id ] ) && is_array( $records[ $id ] ) ? $records[ $id ] : null;
	}

	/** Decode one serialized value without accepting object payloads. */
	public static function value( $hex ) {
		if ( ! is_string( $hex ) || 1 !== preg_match( '/^(?:[0-9a-f]{2})*$/i', $hex ) ) {
			return null;
		}
		$bytes = hex2bin( $hex );
		return false === $bytes ? null : maybe_unserialize( $bytes );
	}

	/** Mark a record undone after its owner verified exact restoration. */
	public static function mark_undone( $id ) {
		$records = get_option( self::OPTION, array() );
		if ( ! is_array( $records ) || ! isset( $records[ $id ] ) ) {
			return false;
		}
		$records[ $id ]['undone_at'] = time();
		return update_option( self::OPTION, $records, false ) && $records === beacon()->local_store->get( self::OPTION );
	}
}
