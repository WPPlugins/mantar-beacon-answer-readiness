<?php
/**
 * Durable receipts for reviewed WordPress page and post drafts.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/** Caller holds the admitted connection lifecycle transaction. */
class Beacon_Topic_Handoff {
	const PREFIX = 'beacon_topic_handoff_';

	/**
	 * Create an unpublished draft or return the receipt for the same reviewed content.
	 *
	 * @param array $draft    Reviewed title, body, revision and handoff identity.
	 * @param array $admitted Connection admission held by the caller.
	 * @return array|WP_Error Saved handoff receipt or an error.
	 */
	public function create( array $draft, array $admitted ) {
		if ( ! beacon()->connection->lifecycle_locked( $admitted ) ) {
			return new WP_Error( 'beacon_connection_changed', 'Connection is not admitted.', array( 'status' => 403 ) );
		}
		$id       = isset( $draft['handoffId'] ) && is_string( $draft['handoffId'] ) ? $draft['handoffId'] : '';
		$title    = isset( $draft['title'] ) && is_string( $draft['title'] ) ? $draft['title'] : '';
		$html     = isset( $draft['contentHtml'] ) && is_string( $draft['contentHtml'] ) ? $draft['contentHtml'] : '';
		$revision = $draft['revision'] ?? null;
		$kind     = $draft['artifactKind'] ?? null;
		if ( ! $this->valid_id( $id ) || ! in_array( $kind, array( 'page', 'post' ), true ) || ! is_int( $revision ) || $revision < 1 || $revision > 100000 || '' === trim( $title ) || strlen( $title ) > 800 || sanitize_text_field( $title ) !== $title || '' === trim( $html ) || strlen( $html ) > 64000 || wp_kses_post( $html ) !== $html ) {
			return new WP_Error( 'beacon_topic_invalid', 'The reviewed page cannot be accepted unchanged.', array( 'status' => 400 ) );
		}
		$connection = (string) ( $admitted['record']['connection_id'] ?? '' );
		$author     = (int) ( $admitted['record']['connected_by'] ?? 0 );
		$capability = 'post' === $kind ? 'edit_posts' : 'edit_pages';
		if ( '' === $connection || $author < 1 || ! user_can( $author, $capability ) ) {
			return new WP_Error( 'beacon_topic_author_unavailable', 'The connected WordPress user cannot edit pages.', array( 'status' => 403 ) );
		}
		$hash = hash( 'sha256', wp_json_encode( array( $kind, $revision, $title, $html ) ) );
		$name = $this->name( $connection, $id );
		$raw  = beacon()->local_store->raw( $name );
		if ( null !== $raw ) {
			$receipt     = maybe_unserialize( $raw );
			$legacy_hash = hash( 'sha256', wp_json_encode( array( $revision, $title, $html ) ) );
			$legacy_page = is_array( $receipt ) && ! isset( $receipt['artifactKind'] ) && 'page' === $kind
				&& isset( $receipt['hash'] ) && hash_equals( (string) $receipt['hash'], $legacy_hash );
			if ( ! is_array( $receipt ) || ! isset( $receipt['hash'], $receipt['postId'] ) || ( ! $legacy_page && ! hash_equals( (string) $receipt['hash'], $hash ) ) ) {
				return new WP_Error( 'beacon_topic_conflict', 'This handoff has different saved content.', array( 'status' => 409 ) );
			}
			return $this->result( $id, (int) $receipt['postId'], $kind );
		}
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => $kind,
					'post_status'  => 'draft',
					'post_author'  => $author,
					'post_title'   => $title,
					'post_content' => $html,
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return new WP_Error( 'beacon_topic_storage_failed', 'The draft could not be created.', array( 'status' => 503 ) );
		}
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		clean_post_cache( $post_id );
		if ( ! $post || $kind !== $post->post_type || 'draft' !== $post->post_status || (int) $post->post_author !== $author || $post->post_title !== $title || $post->post_content !== $html || ! user_can( $author, $capability ) ) {
			return new WP_Error( 'beacon_topic_storage_failed', 'The draft could not be confirmed unchanged.', array( 'status' => 503 ) );
		}
		if ( ! beacon()->local_store->insert(
			$name,
			array(
				'version'      => 1,
				'hash'         => $hash,
				'artifactKind' => $kind,
				'postId'       => (int) $post_id,
			)
		) ) {
			return new WP_Error( 'beacon_topic_storage_failed', 'The draft receipt could not be saved.', array( 'status' => 503 ) );
		}
		return $this->result( $id, (int) $post_id, $kind );
	}

	/**
	 * Read a receipt for the requested draft kind on the admitted connection.
	 *
	 * @param string $id       Handoff ID.
	 * @param array  $admitted Connection admission held by the caller.
	 * @param string $kind     WordPress post type, either page or post.
	 * @return array|WP_Error Saved handoff receipt or an error.
	 */
	public function read( $id, array $admitted, $kind ) {
		$connection = (string) ( $admitted['record']['connection_id'] ?? '' );
		if ( ! $this->valid_id( $id ) || '' === $connection || ! in_array( $kind, array( 'page', 'post' ), true ) ) {
			return new WP_Error( 'beacon_topic_invalid', 'Invalid handoff.', array( 'status' => 400 ) );
		}
		$raw     = beacon()->local_store->raw( $this->name( $connection, $id ) );
		$receipt = null === $raw ? null : maybe_unserialize( $raw );
		if ( ! is_array( $receipt ) || empty( $receipt['postId'] ) || ( $receipt['artifactKind'] ?? 'page' ) !== $kind ) {
			return new WP_Error( 'beacon_topic_not_found', 'Handoff was not found.', array( 'status' => 404 ) );
		}
		return $this->result( $id, (int) $receipt['postId'], $kind );
	}

	/**
	 * Check the format of a handoff ID.
	 *
	 * @param mixed $id Candidate handoff ID.
	 * @return bool Whether the value is a supported UUID.
	 */
	private function valid_id( $id ) {
		return is_string( $id ) && (bool) preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $id );
	}

	/**
	 * Build the option name for a handoff on this connection.
	 *
	 * @param string $connection Connection ID.
	 * @param string $id         Handoff ID.
	 * @return string Receipt option name.
	 */
	private function name( $connection, $id ) {
		return self::PREFIX . substr( hash( 'sha256', $connection . ':' . strtolower( $id ) ), 0, 40 );
	}

	/**
	 * Build the handoff receipt returned to Beacon.
	 *
	 * @param string $id      Handoff ID.
	 * @param int    $post_id WordPress post ID.
	 * @param string $kind    WordPress post type.
	 * @return array The saved draft identity and its editor URL.
	 */
	private function result( $id, $post_id, $kind ) {
		return array(
			'id'           => $id,
			'artifactKind' => $kind,
			'postId'       => $post_id,
			'editorUrl'    => admin_url( 'post.php?post=' . $post_id . '&action=edit' ),
		);
	}
}
