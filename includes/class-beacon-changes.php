<?php
/**
 * Pending changes: independent, versioned local option records awaiting review.
 * Post meta contains a discovery marker, never a shared mutable undo journal.
 * Nothing here writes to the post itself.
 *
 * A draft is tied to the content hash of the snapshot Beacon drafted from. It
 * is offered only while the post still has that content, or content that only
 * Beacon's own applied changes produced. Any other edit makes it stale: the
 * merchant's edits win.
 *
 * Previous and written values are stored hex-encoded so that undo restores
 * them byte for byte, whatever they contain.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pending changes store.
 */
class Beacon_Changes {

	const META         = '_beacon_changes';
	const LINEAGE      = '_beacon_hash_lineage';
	const QUEUE_OPTION = 'beacon_report_queue';
	const MAX_PER_POST = 50;
	const MAX_LINEAGE  = 30;

	/**
	 * Beacon's field names, mapped to the plugin's.
	 */
	const FIELD_MAP = array(
		'title'            => 'title',
		'seoTitle'         => 'seo_title',
		'seo_title'        => 'seo_title',
		'description'      => 'description',
		'metaDescription'  => 'description',
		'excerpt'          => 'excerpt',
		'shortDescription' => 'excerpt',
		'body'             => 'body',
		'content'          => 'body',
		'altText'          => 'alt',
		'alt'              => 'alt',
		'schema'           => 'schema',
	);

	/**
	 * The plugin's field names, mapped back to Beacon's for reporting.
	 */
	const BEACON_FIELD = array(
		'title'       => 'title',
		'seo_title'   => 'seoTitle',
		'description' => 'description',
		'excerpt'     => 'excerpt',
		'body'        => 'body',
		'alt'         => 'altText',
		'schema'      => 'schema',
	);

	/**
	 * Actionable changes plus the latest bounded terminal display history.
	 * Journals are never deleted: direct ID lookups and receipt dedupe stay durable.
	 *
	 * @param int $post_id Post ID.
	 * @return array[] Keyed by change ID.
	 */
	public function all( $post_id ) {
		$changes = $this->all_checked( $post_id );
		return is_wp_error( $changes ) ? array() : $changes;
	}

	/**
	 * Discover the complete finite record window before granting ingestion
	 * authority. A failed continuation is not an empty successful discovery.
	 *
	 * @param int $post_id Post ID.
	 * @return array|WP_Error Scoped actionable records and bounded terminal history.
	 */
	public function all_checked( $post_id ) {
		$store      = beacon()->local_store;
		$connection = beacon()->connection;
		$admitted   = $connection->admission();
		$identity   = $admitted['record']['connection_id'] ?? '';
		if ( '' === $identity ) {
			return array();
		}
		$legacy = get_post_meta( (int) $post_id, self::META, true );
		// Migrate each record independently, never replacing an existing journal.
		if ( is_array( $legacy ) ) {
			foreach ( $legacy as $record ) {
				if ( is_array( $record ) && isset( $record['id'] ) ) {
					$record['_revision'] = 1;
					$store->insert( $this->record_name( $post_id, $record['id'] ), $record );
				}
			}
		}
		$prefix  = 'beacon_change_' . (int) $post_id . '_';
		$ceiling = $store->scan_ceiling( $prefix );
		if ( null === $ceiling ) {
			return new WP_Error( 'beacon_discovery_failed', __( 'Beacon could not read the complete change history. Retry before admitting a new draft.', 'mantar-beacon-answer-readiness' ) );
		}
		// Keep this first-page API seam: callers/probes still observe the actual
		// initial change scan while subsequent pages use a bounded keyset window.
		$rows    = $store->scan( $prefix, 200 );
		$changes = array();
		$history = array();
		$after   = 0;
		if ( $store->scan_failed() ) {
			return new WP_Error( 'beacon_discovery_failed', __( 'Beacon could not read the complete change history. Retry before admitting a new draft.', 'mantar-beacon-answer-readiness' ) );
		}
		while ( $rows ) {
			$previous = $after;
			foreach ( $rows as $row ) {
				$id = (int) $row['option_id'];
				if ( $id > $ceiling ) {
					break;
				}
				if ( $id <= $after ) {
					return new WP_Error( 'beacon_discovery_failed', __( 'Beacon change discovery did not advance. Retry before admitting a new draft.', 'mantar-beacon-answer-readiness' ) );
				}
				$after  = $id;
				$record = maybe_unserialize( $row['option_value'] );
				if ( ! is_array( $record ) || ! isset( $record['id'], $record['status'] ) || ( $record['connection_id'] ?? '' ) !== $identity ) {
					continue;
				}
				$terminal   = in_array( $record['status'], array( 'superseded', 'rejected', 'failed' ), true );
				$unfinished = ! empty( $record['_operation'] ) || ( 'rejected' === $record['status'] && empty( $record['reported'] ) && empty( $record['report_blocked'] ) );
				if ( ! $terminal || $unfinished ) {
					$changes[ $record['id'] ] = $record;
				} else {
					$history[ $record['id'] ] = $record;
					if ( count( $history ) > self::MAX_PER_POST ) {
						unset( $history[ array_key_first( $history ) ] );
					}
				}
			}
			if ( $after >= $ceiling || $previous === $after ) {
				break;
			}
			$rows = $store->scan_after( $prefix, $after, $ceiling, 200 );
			if ( null === $rows ) {
				return new WP_Error( 'beacon_discovery_failed', __( 'Beacon could not read the complete change history. Retry before admitting a new draft.', 'mantar-beacon-answer-readiness' ) );
			}
		}
		if ( ! $connection->admission_is_current( $admitted ) ) {
			return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed during change discovery. Retry on the current connection.', 'mantar-beacon-answer-readiness' ) );
		}
		$changes += $history;
		uasort(
			$changes,
			static function ( $a, $b ) {
				$order = (int) $a['received_at'] <=> (int) $b['received_at'];
				return 0 === $order ? strcmp( $a['id'], $b['id'] ) : $order;
			}
		);
		return $changes;
	}

	/**
	 * Read-only display discovery. Unlike ingestion discovery, corruption is not
	 * skipped and legacy journals are never migrated or rewritten by a GET.
	 *
	 * @param int        $post_id Post ID.
	 * @param array|null $admitted Captured read admission, or null to capture it.
	 * @return array|WP_Error Exact records, or an explicitly unavailable read.
	 */
	public function read_checked( $post_id, $admitted = null ) {
		global $wpdb;
		$connection = beacon()->connection;
		$admitted   = null === $admitted ? $this->read_admission() : $admitted;
		if ( is_wp_error( $admitted ) ) {
			return $admitted;
		}
		$identity = $admitted['record']['connection_id'] ?? '';
		if ( '' === $identity ) {
			$current = $this->read_admission_current( $admitted );
			return is_wp_error( $current ) ? $current : array();
		}
		$store   = beacon()->local_store;
		$changes = array();
		$history = array();
		// Read the legacy discovery source without the metadata cache hiding a
		// failed query. Explicit foreign namespaces are private, not corruption.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh legacy journal boundary must expose database failure and reconnect; metadata cache cannot establish this proof.
		$legacy = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC", (int) $post_id, self::META ) );
		if ( '' !== $wpdb->last_error ) {
			return $this->read_unavailable();
		}
		foreach ( $legacy as $raw ) {
			$records = maybe_unserialize( $raw );
			if ( ! is_array( $records ) ) {
				return $this->read_unavailable();
			}
			foreach ( $records as $record ) {
				if ( is_array( $record ) && isset( $record['connection_id'] ) && is_string( $record['connection_id'] ) && $identity !== $record['connection_id'] ) {
					continue;
				}
				if ( ! $this->display_record_valid( $record, $identity ) ) {
					return $this->read_unavailable();
				}
				$changes[ $record['id'] ] = $record;
			}
		}
		$prefix  = 'beacon_change_' . (int) $post_id . '_';
		$ceiling = $store->scan_ceiling( $prefix );
		if ( null === $ceiling ) {
			return $this->read_unavailable();
		}
		$rows  = $store->scan( $prefix, 200 );
		$after = 0;
		if ( $store->scan_failed() ) {
			return $this->read_unavailable();
		}
		while ( $rows ) {
			foreach ( $rows as $row ) {
				$id = isset( $row['option_id'] ) ? (int) $row['option_id'] : 0;
				if ( $id > $ceiling ) {
					break;
				}
				if ( $id <= $after || ! isset( $row['option_value'], $row['option_name'] ) ) {
					return $this->read_unavailable();
				}
				$after  = $id;
				$record = maybe_unserialize( $row['option_value'] );
				if ( is_array( $record ) && isset( $record['connection_id'] ) && is_string( $record['connection_id'] ) && $identity !== $record['connection_id'] ) {
					continue;
				}
				if ( ! $this->display_record_valid( $record, $identity ) || $row['option_name'] !== $this->record_name( $post_id, $record['id'] ) ) {
					return $this->read_unavailable();
				}
				$changes[ $record['id'] ] = $record;
			}
			if ( $after >= $ceiling ) {
				break;
			}
			$rows = $store->scan_after( $prefix, $after, $ceiling, 200 );
			if ( null === $rows ) {
				return $this->read_unavailable();
			}
		}
		if ( $after < $ceiling ) {
			return $this->read_unavailable();
		}
		$current = $this->read_admission_current( $admitted );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		foreach ( $changes as $id => $record ) {
			$terminal   = in_array( $record['status'], array( 'superseded', 'rejected', 'failed' ), true );
			$unfinished = ! empty( $record['_operation'] ) || ( 'rejected' === $record['status'] && empty( $record['reported'] ) && empty( $record['report_blocked'] ) );
			if ( $terminal && ! $unfinished ) {
				$history[ $id ] = $record;
				unset( $changes[ $id ] );
				if ( count( $history ) > self::MAX_PER_POST ) {
					unset( $history[ array_key_first( $history ) ] );
				}
			}
		}
		$changes += $history;
		uasort(
			$changes,
			static function ( $a, $b ) {
				$order = (int) $a['received_at'] <=> (int) $b['received_at'];
				return 0 === $order ? strcmp( $a['id'], $b['id'] ) : $order;
			}
		);
		return $changes;
	}

	/**
	 * Read-only admission facade. Capture the SQL outcome before any later read
	 * clears last_error; a failed SELECT is never proof of an absent connection.
	 * Writer/lifecycle admission and its byte-CAS semantics remain unchanged.
	 *
	 * @return array|WP_Error
	 */
	public function read_admission() {
		global $wpdb;
		$blog_id    = get_current_blog_id();
		$connection = beacon()->connection;
		$raw        = $connection->raw_option( Beacon_Connection::OPTION );
		$error      = $wpdb->last_error;
		if ( get_current_blog_id() !== $blog_id ) {
			return $this->read_connection_changed();
		}
		if ( '' !== $error ) {
			return $this->read_unavailable();
		}
		$record = null === $raw ? array() : maybe_unserialize( $raw );
		if ( ! is_array( $record ) || ( null !== $raw && ( ! isset( $record['connection_id'] ) || ! is_string( $record['connection_id'] ) || '' === $record['connection_id'] ) ) ) {
			return $this->read_unavailable();
		}
		return array(
			'raw'        => $raw,
			'record'     => $record,
			'generation' => $connection->generation( $record ),
			'blog_id'    => get_current_blog_id(),
		);
	}

	/**
	 * Check the admitted blog, generation and durable connection bytes.
	 *
	 * @param array $admitted Captured read admission.
	 * @return true|WP_Error SQL failure and a changed generation are distinct.
	 */
	public function read_admission_current( array $admitted ) {
		if ( ! isset( $admitted['blog_id'], $admitted['generation'] ) || ! array_key_exists( 'raw', $admitted ) || get_current_blog_id() !== (int) $admitted['blog_id'] ) {
			return $this->read_connection_changed();
		}
		$current = $this->read_admission();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		return $current['blog_id'] === (int) $admitted['blog_id'] && $current['raw'] === $admitted['raw'] && $current['generation'] === $admitted['generation'] ? true : $this->read_connection_changed();
	}

	/** Generic display errors never include SQL or private journal bytes. */
	public function read_unavailable() {
		return new WP_Error( 'beacon_history_unavailable', __( 'Beacon change history is unavailable. Retry to read the verified history.', 'mantar-beacon-answer-readiness' ), array( 'status' => 503 ) );
	}

	/** A changed generation must not publish a projection of the old namespace. */
	public function read_connection_changed() {
		return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Retry on the current connection.', 'mantar-beacon-answer-readiness' ), array( 'status' => 503 ) );
	}

	/**
	 * Validate display fields without normalizing byte ledgers.
	 *
	 * @param mixed  $record Stored record.
	 * @param string $identity Admitted connection identity.
	 * @return bool
	 */
	private function display_record_valid( $record, $identity ) {
		if ( ! is_array( $record ) || ( $record['connection_id'] ?? null ) !== $identity || ! isset( $record['id'], $record['status'], $record['field'] ) || ! is_string( $record['id'] ) || '' === $record['id'] || ! is_string( $record['status'] ) || ! in_array( $record['status'], array( 'pending', 'stale', 'applied', 'undone', 'rejected', 'failed', 'superseded' ), true ) || ! is_string( $record['field'] ) || ! isset( self::BEACON_FIELD[ $record['field'] ] ) ) {
			return false;
		}
		foreach ( array( 'proposed', 'snapshot_hash', 'reason', 'error', 'previous_hex', 'written_hex' ) as $key ) {
			if ( ! isset( $record[ $key ] ) || ! is_string( $record[ $key ] ) ) {
				return false;
			}
		}
		foreach ( array( 'received_at', 'applied_at', 'live_at', 'undone_at', 'target' ) as $key ) {
			if ( ! isset( $record[ $key ] ) || ! is_int( $record[ $key ] ) || $record[ $key ] < 0 ) {
				return false;
			}
		}
		return isset( $record['checks'] ) && is_array( $record['checks'] ) && 1 === preg_match( '/^(?:[0-9a-f]{2})*$/i', $record['previous_hex'] ) && 1 === preg_match( '/^(?:[0-9a-f]{2})*$/i', $record['written_hex'] );
	}

	/**
	 * One change.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $change_id Change ID.
	 * @return array|null
	 */
	public function get( $post_id, $change_id ) {
		$record = beacon()->local_store->get( $this->record_name( $post_id, $change_id ) );
		if ( is_array( $record ) ) {
			return $record;
		}
		$changes = $this->all( $post_id );
		return isset( $changes[ $change_id ] ) ? $changes[ $change_id ] : null;
	}

	/**
	 * Save one change.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $record  Change.
	 * @return bool Whether the expected revision was saved.
	 */
	public function put( $post_id, array &$record ) {
		$store = beacon()->local_store;
		$name  = $this->record_name( $post_id, $record['id'] );
		$raw   = $store->raw( $name );
		$old   = null === $raw ? null : maybe_unserialize( $raw );
		$rev   = isset( $record['_revision'] ) ? (int) $record['_revision'] : 0;
		if ( null !== $old && (int) $old['_revision'] !== $rev ) {
			return false;
		}
		$next              = $record;
		$next['_revision'] = $rev + 1;
		$ok                = null === $raw ? $store->insert( $name, $next ) : $store->replace( $name, $raw, $next );
		if ( $ok ) {
			$record = $next;
			// Only a discovery marker remains in post meta; journals live in unique rows.
			add_post_meta( (int) $post_id, self::META, array(), true );
		}
		return $ok;
	}

	/**
	 * Stable key for an independently versioned change record.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $change_id Change ID.
	 * @return string
	 */
	private function record_name( $post_id, $change_id ) {
		return 'beacon_change_' . (int) $post_id . '_' . hash( 'sha256', $change_id );
	}

	/**
	 * Store a draft from Beacon as a pending (or stale) change.
	 *
	 * @param array $draft Draft: draftId, pageId, externalId, field, proposedValue, snapshotHash, target, reason, checks.
	 * @return array { status: stored|stale|duplicate|skipped|retry, id?, reason? }
	 */
	public function ingest_draft( array $draft ) {
		$connection = beacon()->connection;
		$admitted   = $connection->admission();
		// Pull/push already own the whole batch transaction. Direct callers need
		// the same rollback boundary so neither a later supersession failure nor
		// a failed replacement insert can strand an earlier superseded journal.
		if ( $connection->lifecycle_locked( $admitted ) ) {
			return $this->store_draft( $draft );
		}
		$outcome = array( 'status' => 'retry' );
		$saved   = $connection->with_admission(
			$admitted,
			function () use ( $draft, &$outcome ) {
				$outcome = $this->store_draft( $draft );
				return 'retry' === $outcome['status'] ? new WP_Error( 'beacon_draft_storage_failed', __( 'The draft could not be stored atomically. Retry this delivery.', 'mantar-beacon-answer-readiness' ) ) : true;
			}
		);
		return is_wp_error( $saved ) ? array(
			'status' => 'retry',
			'reason' => 'storage_failed',
		) : $outcome;
	}

	/**
	 * Store one draft while the caller holds the connection admission transaction.
	 * A retry propagates to that owner before any cursor/report acknowledgement.
	 *
	 * @param array $draft Draft wire payload.
	 * @return array Ingestion outcome.
	 */
	private function store_draft( array $draft ) {
		$post_id = isset( $draft['externalId'] ) && is_scalar( $draft['externalId'] ) && preg_match( '/^[1-9][0-9]*$/', (string) $draft['externalId'] ) ? (int) $draft['externalId'] : 0;
		if ( ! $post_id || ! beacon()->snapshot->is_eligible( $post_id ) ) {
			return $this->skip( 'not_published' );
		}

		$beacon_field = isset( $draft['field'] ) && is_string( $draft['field'] ) ? $draft['field'] : '';
		// Preserve upstream's legacy inline attachment target, only for alt text.
		$field_target = null;
		if ( preg_match( '/^(altText|alt):([1-9][0-9]*)$/', $beacon_field, $parts ) ) {
			$beacon_field = $parts[1];
			$field_target = $parts[2];
		}
		if ( ! isset( self::FIELD_MAP[ $beacon_field ] ) ) {
			return $this->skip( 'unknown_field' );
		}
		$field = self::FIELD_MAP[ $beacon_field ];

		$proposed = isset( $draft['proposedValue'] ) ? $draft['proposedValue'] : null;
		if ( 'schema' === $field && is_array( $proposed ) ) {
			$proposed = wp_json_encode( $proposed );
		}
		if ( ! is_string( $proposed ) || strlen( $proposed ) > Beacon_Snapshot::MAX_BODY ) {
			return $this->skip( 'invalid_value' );
		}

		$target = 0;
		if ( 'alt' === $field ) {
			// The transport carries a positive attachment ID, never an image index.
			$raw_target = isset( $draft['target'] ) ? $draft['target'] : $field_target;
			if ( null === $raw_target ) {
				return $this->skip( 'alt_target_missing' );
			}
			if ( ! ( is_int( $raw_target ) || is_string( $raw_target ) ) || ! preg_match( '/^[1-9][0-9]*$/', (string) $raw_target ) ) {
				return $this->skip( 'invalid_target' );
			}
			$target = (int) $raw_target;
			if ( (string) $target !== (string) $raw_target || ( null !== $field_target && (string) $raw_target !== $field_target ) ) {
				return $this->skip( 'invalid_target' );
			}
			if ( ! $target || ! $this->image_is_on_page( $post_id, $target ) ) {
				return $this->skip( 'image_not_on_page' );
			}
		}
		if ( 'schema' === $field ) {
			if ( is_wp_error( beacon()->schema->decode_proposal( $post_id, $proposed ) ) ) {
				return $this->skip( 'unsupported_schema' );
			}
		}

		$raw_id    = isset( $draft['draftId'] ) ? $draft['draftId'] : ( isset( $draft['id'] ) ? $draft['id'] : '' );
		$change_id = is_string( $raw_id ) && preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $raw_id ) ? $raw_id : 'c_' . substr( hash( 'sha256', wp_json_encode( $draft ) ), 0, 24 );

		$changes = $this->all_checked( $post_id );
		if ( is_wp_error( $changes ) ) {
			return array(
				'status' => 'retry',
				'reason' => 'discovery_failed',
			);
		}
		$existing_record = $this->get( $post_id, $change_id );
		if ( $existing_record ) {
			return array(
				'status' => 'duplicate',
				'id'     => $change_id,
			);
		}

		$snapshot_hash = isset( $draft['snapshotHash'] ) && is_string( $draft['snapshotHash'] ) ? $draft['snapshotHash'] : '';
		$current_hash  = beacon()->snapshot->current_hash( $post_id );
		$fresh         = '' !== $snapshot_hash && hash_equals( $current_hash, $snapshot_hash );

		// A newer draft for the same field replaces an older one still waiting.
		foreach ( $changes as $id => $existing ) {
			if ( $existing['field'] === $field && (int) $existing['target'] === $target && in_array( $existing['status'], array( 'pending', 'stale' ), true ) ) {
				$existing['status'] = 'superseded';
				if ( ! $this->put( $post_id, $existing ) ) {
					return array(
						'status' => 'retry',
						'reason' => 'storage_failed',
					);
				}
			}
		}

		$page_id = isset( $draft['pageId'] ) && is_string( $draft['pageId'] ) ? sanitize_text_field( $draft['pageId'] ) : '';
		if ( '' === $page_id ) {
			$page_id = beacon()->importer->page_id( $post_id );
		}

		$checks = array();
		if ( isset( $draft['checks'] ) && is_array( $draft['checks'] ) ) {
			foreach ( array_slice( $draft['checks'], 0, 20 ) as $check ) {
				if ( is_array( $check ) ) {
					$checks[] = array(
						'id'    => isset( $check['id'] ) ? sanitize_text_field( (string) $check['id'] ) : '',
						'label' => isset( $check['label'] ) ? sanitize_text_field( (string) $check['label'] ) : '',
					);
				}
			}
		}

		$record = array(
			'connection_id'      => beacon()->connection->connection_id(),
			'id'                 => $change_id,
			'draft_id'           => $change_id,
			'page_id'            => $page_id,
			'field'              => $field,
			'beacon_field'       => $beacon_field,
			'target'             => $target,
			'proposed'           => $proposed,
			'snapshot_hash'      => $snapshot_hash,
			'reason'             => isset( $draft['reason'] ) && is_string( $draft['reason'] ) ? sanitize_textarea_field( $draft['reason'] ) : '',
			'checks'             => $checks,
			'status'             => $fresh ? 'pending' : 'stale',
			'received_at'        => time(),
			'applied_at'         => 0,
			'applied_by'         => 0,
			'live_at'            => 0,
			'undone_at'          => 0,
			'undone_by'          => 0,
			'previous_hex'       => '',
			'previous_exists'    => true,
			'written_hex'        => '',
			'edited'             => false,
			'dropped'            => array(),
			'error'              => '',
			'result'             => null,
			'approve_sent'       => false,
			'reported'           => false,
		);
		if ( ! $this->put( $post_id, $record ) ) {
			return array(
				'status' => 'retry',
				'reason' => 'storage_failed',
			);
		}

		return array(
			'status' => $fresh ? 'stored' : 'stale',
			'id'     => $change_id,
		);
	}

	/**
	 * A skipped draft.
	 *
	 * @param string $reason Why.
	 * @return array
	 */
	private function skip( $reason ) {
		return array(
			'status' => 'skipped',
			'reason' => $reason,
		);
	}

	/**
	 * Whether an attachment is one of the images Beacon reads on the page.
	 *
	 * @param int $post_id       Post.
	 * @param int $attachment_id Attachment.
	 * @return bool
	 */
	private function image_is_on_page( $post_id, $attachment_id ) {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}
		$fields = beacon()->snapshot->fields( get_post( $post_id ) );
		foreach ( $fields['images'] as $image ) {
			if ( (int) $image['attachmentId'] === (int) $attachment_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the post's content is still what the change was drafted from,
	 * allowing for Beacon's own applied changes since.
	 *
	 * @param int   $post_id Post.
	 * @param array $record  Change.
	 * @return bool
	 */
	public function is_fresh( $post_id, array $record ) {
		if ( '' === $record['snapshot_hash'] || empty( $record['connection_id'] ) || beacon()->connection->connection_id() !== $record['connection_id'] ) {
			return false;
		}
		$lineage = get_post_meta( (int) $post_id, self::LINEAGE, true );
		$lineage = is_array( $lineage ) ? $lineage : array();
		$hash    = beacon()->snapshot->current_hash( $post_id );
		$seen    = array();
		$steps   = 0;
		while ( '' !== $hash && ! isset( $seen[ $hash ] ) && $steps <= self::MAX_LINEAGE ) {
			if ( hash_equals( $record['snapshot_hash'], $hash ) ) {
				return true;
			}
			++$steps;
			$seen[ $hash ] = true;
			$hash          = isset( $lineage[ $hash ] ) ? (string) $lineage[ $hash ] : '';
		}
		return false;
	}

	/**
	 * Remember that Beacon's own write turned one content hash into another.
	 *
	 * @param int    $post_id Post.
	 * @param string $before  Hash before.
	 * @param string $after   Hash after.
	 */
	public function record_write( $post_id, $before, $after ) {
		if ( '' === $before || '' === $after || $before === $after ) {
			return;
		}
		$lineage = get_post_meta( (int) $post_id, self::LINEAGE, true );
		$lineage = is_array( $lineage ) ? $lineage : array();
		if ( ! isset( $lineage[ $after ] ) ) {
			$lineage[ $after ] = $before;
		}
		if ( count( $lineage ) > self::MAX_LINEAGE ) {
			$lineage = array_slice( $lineage, -self::MAX_LINEAGE, null, true );
		}
		update_post_meta( (int) $post_id, self::LINEAGE, $lineage );
	}

	/**
	 * Mark waiting changes stale when the post has changed underneath them.
	 *
	 * @param int $post_id Post.
	 */
	public function refresh_staleness( $post_id ) {
		$changes = $this->all( $post_id );
		foreach ( $changes as $id => $change ) {
			if ( in_array( $change['status'], array( 'pending', 'undone' ), true ) && ! $this->is_fresh( $post_id, $change ) ) {
				$change['status'] = 'stale';
				$this->put( $post_id, $change );
			}
		}
	}

	/**
	 * Number of changes waiting for review.
	 *
	 * @param int $post_id Post.
	 * @return int|WP_Error A failed read is not an authoritative zero.
	 */
	public function pending_count( $post_id ) {
		$user_id  = get_current_user_id();
		$admitted = $this->read_admission();
		if ( is_wp_error( $admitted ) ) {
			return $admitted;
		}
		$changes = $this->read_checked( $post_id, $admitted );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}
		$count = 0;
		foreach ( $changes as $change ) {
			$status = $this->display_status( $post_id, $change );
			if ( is_wp_error( $status ) ) {
				return $status;
			}
			if ( 'pending' === $status ) {
				++$count;
			}
		}
		$current = $this->read_admission_current( $admitted );
		if ( get_current_user_id() !== $user_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return $this->read_unavailable();
		}
		return is_wp_error( $current ) ? $current : $count;
	}

	/**
	 * Shared display-only freshness classification. Never persist a stale status
	 * or rewrite an Apply/Undo ledger while counting or rendering history.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $record Stored change.
	 * @return string|WP_Error
	 */
	public function display_status( $post_id, array $record ) {
		if ( ! in_array( $record['status'], array( 'pending', 'undone' ), true ) ) {
			return $record['status'];
		}
		$fresh = $this->freshness_checked( $post_id, $record );
		return is_wp_error( $fresh ) ? $fresh : ( $fresh ? $record['status'] : 'stale' );
	}

	/**
	 * Observe every SQL outcome within this read-only freshness calculation.
	 * WPDB invokes the query filter before flushing the previous query's error;
	 * keep that failure sticky, then check the final query after calculation.
	 * No query is altered, no ledger is written, and no observer survives exit.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $record Stored change.
	 * @return bool|WP_Error
	 */
	private function freshness_checked( $post_id, array $record ) {
		global $wpdb;
		$queries = 0;
		$failed  = false;
		$pending = null;
		$next    = null;
		$finish  = static function () use ( &$queries, &$failed, &$pending, $wpdb ) {
			if ( $queries && '' !== $wpdb->last_error ) {
				$failed = true;
				// Core caches an empty array even when this cold metadata SELECT
				// failed. Evict only that failed read's cold, still-empty entries.
				if ( null !== $pending && get_current_blog_id() === $pending['blog'] ) {
					foreach ( $pending['ids'] as $id ) {
						if ( array() === wp_cache_get( $id, 'post_meta' ) ) {
							wp_cache_delete( $id, 'post_meta' );
						}
					}
				}
			}
			$pending = null;
		};
		// Capture the original core SQL before ordinary query filters replace it.
		$capture = static function ( $sql ) use ( &$next, $wpdb ) {
			$next    = null;
			$pattern = '/^SELECT post_id, meta_key, meta_value FROM ' . preg_quote( $wpdb->postmeta, '/' ) . ' WHERE post_id IN \(([0-9,]+)\) ORDER BY meta_id ASC$/D';
			if ( preg_match( $pattern, $sql, $match ) ) {
				$cold = array();
				foreach ( explode( ',', $match[1] ) as $id ) {
					if ( false === wp_cache_get( (int) $id, 'post_meta' ) ) {
						$cold[] = (int) $id;
					}
				}
				$next = array(
					'blog' => get_current_blog_id(),
					'ids'  => $cold,
				);
			}
			return $sql;
		};
		$observe = static function ( $sql ) use ( &$queries, &$pending, &$next, $finish ) {
			$finish();
			$pending = $next;
			$next    = null;
			++$queries;
			return $sql;
		};
		add_filter( 'query', $capture, PHP_INT_MIN );
		add_filter( 'query', $observe, PHP_INT_MAX );
		try {
			$fresh = $this->is_fresh( $post_id, $record );
		} finally {
			$finish();
			remove_filter( 'query', $capture, PHP_INT_MIN );
			remove_filter( 'query', $observe, PHP_INT_MAX );
		}
		return $failed ? $this->read_unavailable() : $fresh;
	}

	/**
	 * The exact value the field had before the change was applied.
	 *
	 * @param array $record Change.
	 * @return string
	 */
	public function previous_value( array $record ) {
		return self::unhex( $record['previous_hex'] );
	}

	/**
	 * The exact value read back after the change was applied.
	 *
	 * @param array $record Change.
	 * @return string
	 */
	public function written_value( array $record ) {
		return self::unhex( $record['written_hex'] );
	}

	/**
	 * Beacon's name for a change's field, with the attachment for alt text.
	 *
	 * @param array $record Change.
	 * @return string
	 */
	public function beacon_field( array $record ) {
		$field = self::BEACON_FIELD[ $record['field'] ];
		return 'alt' === $record['field'] ? $field . ':' . (int) $record['target'] : $field;
	}

	/**
	 * Store the server's page-level measurement independently of local receipts.
	 * No draft ID is on this wire contract; never attach it to every old change.
	 *
	 * @param array $wire { pageId, externalId, lift } from an authenticated push/pull.
	 * @return array { status: stored|duplicate|skipped|retry }.
	 */
	public function ingest_page_result( array $wire ) {
		$connection = beacon()->connection;
		$admitted   = $connection->admission();
		$identity   = $admitted['record']['connection_id'] ?? '';
		$external   = isset( $wire['externalId'] ) ? $wire['externalId'] : null;
		$page_id    = isset( $wire['pageId'] ) ? $wire['pageId'] : null;
		if ( '' === $identity || ! beacon()->connection->is_connected() || ! ( is_int( $external ) || is_string( $external ) ) || ! ctype_digit( (string) $external ) || (int) $external < 1 || ltrim( (string) $external, '0' ) !== (string) (int) $external || ! is_string( $page_id ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $page_id ) ) {
			return array( 'status' => 'skipped' );
		}
		$post_id = (int) $external;
		$post    = get_post( $post_id );
		$mapped  = beacon()->importer->page_id( $post_id );
		if ( ! $post || ! in_array( $post->post_type, beacon_post_types(), true ) || ( '' !== $mapped && strtolower( $mapped ) !== strtolower( $page_id ) ) ) {
			return array( 'status' => 'skipped' );
		}
		$revision = array_key_exists( 'resultRevision', $wire ) ? $this->result_revision( $wire['resultRevision'] ) : null;
		if ( array_key_exists( 'resultRevision', $wire ) && null === $revision ) {
			return array(
				'status' => 'skipped',
				'reason' => 'invalid_revision',
			);
		}
		$tombstone = array_key_exists( 'lift', $wire ) && null === $wire['lift'];
		$lift      = $tombstone ? null : $this->validated_lift( $wire['lift'] ?? null, $page_id );
		if ( $tombstone && null === $revision ) {
			return array(
				'status' => 'skipped',
				'reason' => 'missing_revision',
			);
		}
		if ( ! $tombstone && null === $lift ) {
			return array( 'status' => 'skipped' );
		}
		$value = array(
			'pageId'     => $page_id,
			'externalId' => (string) $post_id,
			'lift'       => $lift,
		);
		if ( null !== $revision ) {
			$value['resultRevision'] = $revision;
		}
		// Never derive this storage namespace from a later, rebound connection.
		$name = 'beacon_page_result_' . hash( 'sha256', $identity . ':' . $post_id );
		return $this->with_result_admission(
			$admitted,
			function () use ( $name, $value ) {
				$store = beacon()->local_store;
				for ( $attempt = 0; $attempt < 3; ++$attempt ) {
					$raw   = $store->raw( $name );
					$order = $this->result_order( null === $raw ? null : maybe_unserialize( $raw ), $value );
					if ( null !== $order ) {
						return $order;
					}
					if ( null === $raw ? $store->insert( $name, $value ) : $store->replace( $name, $raw, $value ) ) {
						return array( 'status' => 'stored' );
					}
				}
				return array( 'status' => 'retry' );
			}
		);
	}

	/**
	 * Only the server's positive decimal-string version is ordering authority.
	 * Never cast BIGINT revisions to native integers, floats or arrival times.
	 *
	 * @param mixed $revision Envelope revision.
	 * @return string|null Valid unchanged revision, or null.
	 */
	private function result_revision( $revision ) {
		return is_string( $revision ) && preg_match( '/^[1-9][0-9]{0,18}$/D', $revision ) ? $revision : null;
	}

	/**
	 * Decide a replacement from current durable bytes on EVERY CAS attempt.
	 * Missing versions can bootstrap/duplicate legacy, never select a newer fact.
	 *
	 * @param mixed $before Current envelope.
	 * @param array $after Proposed envelope.
	 * @return array|null Refusal/duplicate, or null when a write is authorized.
	 */
	private function result_order( $before, array $after ) {
		if ( null === $before ) {
			return null;
		}
		if ( ! is_array( $before ) ) {
			return array(
				'status' => 'skipped',
				'reason' => 'stored_result_invalid',
			);
		}
		$old = array_key_exists( 'resultRevision', $before ) ? $this->result_revision( $before['resultRevision'] ) : null;
		$new = $after['resultRevision'] ?? null;
		if ( array_key_exists( 'resultRevision', $before ) && null === $old ) {
			return array(
				'status' => 'skipped',
				'reason' => 'stored_revision_invalid',
			);
		}
		if ( null === $new ) {
			return null === $old && $this->same_result( $before, $after ) ? array( 'status' => 'duplicate' ) : array(
				'status' => 'skipped',
				'reason' => 'missing_revision',
			);
		}
		if ( null !== $old ) {
			$order = strlen( $new ) <=> strlen( $old );
			$order = 0 === $order ? strcmp( $new, $old ) : $order;
			if ( $order < 0 ) {
				return array(
					'status' => 'skipped',
					'reason' => 'stale_revision',
				);
			}
			if ( 0 === $order ) {
				return $this->same_result( $before, $after ) ? array( 'status' => 'duplicate' ) : array(
					'status' => 'skipped',
					'reason' => 'revision_conflict',
				);
			}
		}
		return null;
	}

	/**
	 * Compare exact JSON values without treating object-key order as new evidence.
	 * Lists, primitive types, nulls and unknown extension values remain unchanged.
	 *
	 * @param array $before Stored value.
	 * @param array $after Incoming value.
	 * @return bool
	 */
	private function same_result( array $before, array $after ) {
		$budget = 4096;
		if ( ! $this->bounded_json( $before, -1, $budget ) ) {
			return false;
		}
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
		$a     = wp_json_encode( $this->canonical_result( $before ), $flags );
		$b     = wp_json_encode( $this->canonical_result( $after ), $flags );
		return is_string( $a ) && is_string( $b ) && $a === $b;
	}

	/**
	 * Canonicalize comparison only; persist/return the original incoming reading.
	 *
	 * @param mixed $value Bounded JSON value.
	 * @return mixed Comparison representation.
	 */
	private function canonical_result( $value ) {
		if ( is_array( $value ) ) {
			$list = ! $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
			if ( ! $list ) {
				ksort( $value, SORT_STRING );
			}
			foreach ( $value as $key => $child ) {
				$value[ $key ] = $this->canonical_result( $child );
			}
		}
		return $value;
	}

	/**
	 * Pin the admitted raw/generation through local CAS, including direct callers.
	 * Push/pull reuse their existing admission transaction rather than nesting one.
	 *
	 * @param array    $admitted Original connection admission.
	 * @param callable $callback Local result storage, with no remote HTTP.
	 * @return array Storage status.
	 */
	private function with_result_admission( array $admitted, $callback ) {
		$connection = beacon()->connection;
		if ( $connection->lifecycle_locked( $admitted ) ) {
			return call_user_func( $callback );
		}
		$outcome = array( 'status' => 'retry' );
		$saved   = $connection->with_admission(
			$admitted,
			function () use ( $callback, &$outcome ) {
				$outcome = call_user_func( $callback );
				return 'retry' === $outcome['status'] ? new WP_Error( 'beacon_result_storage_failed', 'Result receipt could not be stored.' ) : true;
			}
		);
		if ( is_wp_error( $saved ) ) {
			return 'beacon_connection_changed' === $saved->get_error_code() ? array(
				'status' => 'skipped',
				'reason' => 'connection_changed',
			) : array( 'status' => 'retry' );
		}
		return $outcome;
	}

	/**
	 * The current connection's server measurement, not a local live-check result.
	 * A tombstone is hidden at display, but its revision remains in durable storage.
	 *
	 * @param int $post_id Post.
	 * @return array|null
	 */
	public function page_result( $post_id ) {
		if ( ! beacon()->connection->is_connected() || beacon()->connection->is_rejected() ) {
			return null;
		}
		$result = beacon()->local_store->get( $this->page_result_name( $post_id ) );
		$mapped = beacon()->importer->page_id( $post_id );
		return is_array( $result ) && isset( $result['pageId'], $result['lift'] ) && ( '' === $mapped || strtolower( $mapped ) === strtolower( $result['pageId'] ) ) ? $result : null;
	}

	/**
	 * Read the captured namespace's measurement, distinguishing absence from failure.
	 *
	 * @param int        $post_id Post ID.
	 * @param array|null $admitted Captured read admission, or null to capture it.
	 * @return array|null|WP_Error
	 */
	public function page_result_checked( $post_id, $admitted = null ) {
		global $wpdb;
		$connection = beacon()->connection;
		$admitted   = null === $admitted ? $this->read_admission() : $admitted;
		if ( is_wp_error( $admitted ) ) {
			return $admitted;
		}
		$identity = $admitted['record']['connection_id'] ?? '';
		if ( '' === $identity || ! $connection->is_connected() || $connection->is_rejected() ) {
			$current = $this->read_admission_current( $admitted );
			return is_wp_error( $current ) ? $current : null;
		}
		$name = 'beacon_page_result_' . hash( 'sha256', $identity . ':' . (int) $post_id );
		$raw  = beacon()->local_store->raw( $name );
		if ( '' !== $wpdb->last_error ) {
			return $this->read_unavailable();
		}
		$result = null === $raw ? null : maybe_unserialize( $raw );
		if ( null !== $raw ) {
			if ( ! is_array( $result ) || ! isset( $result['pageId'], $result['externalId'] ) || ! is_string( $result['pageId'] ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $result['pageId'] ) || (string) $post_id !== $result['externalId'] || ! array_key_exists( 'lift', $result ) || ( array_key_exists( 'resultRevision', $result ) && null === $this->result_revision( $result['resultRevision'] ) ) ) {
				return $this->read_unavailable();
			}
			if ( null === $result['lift'] ) {
				if ( ! isset( $result['resultRevision'] ) ) {
					return $this->read_unavailable();
				}
				$result = null;
			} elseif ( null === $this->validated_lift( $result['lift'], $result['pageId'] ) ) {
				return $this->read_unavailable();
			} else {
				$mapped = beacon()->importer->page_id( $post_id );
				if ( '' !== $wpdb->last_error ) {
					return $this->read_unavailable();
				}
				if ( '' !== $mapped && strtolower( $mapped ) !== strtolower( $result['pageId'] ) ) {
					$result = null;
				}
			}
		}
		$current = $this->read_admission_current( $admitted );
		return is_wp_error( $current ) ? $current : $result;
	}

	/**
	 * Keep rotation in the same namespace; a reconnect cannot expose old readings.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	private function page_result_name( $post_id ) {
		return 'beacon_page_result_' . hash( 'sha256', beacon()->connection->connection_id() . ':' . (int) $post_id );
	}

	/**
	 * Validate bounded JSON without rewriting the reading's sealed evidence.
	 * Unknown extension keys, nulls and numeric types survive. Escape at display.
	 *
	 * @param mixed  $lift    Server reading.
	 * @param string $page_id Expected page identity.
	 * @return array|null
	 */
	private function validated_lift( $lift, $page_id ) {
		if ( ! is_array( $lift ) || ! isset( $lift['version'], $lift['pageId'], $lift['changeSetId'], $lift['state'], $lift['label'] ) || 'beacon-lift-v1' !== $lift['version'] || ! is_string( $lift['pageId'] ) || strtolower( $page_id ) !== strtolower( $lift['pageId'] ) || ! is_string( $lift['changeSetId'] ) || '' === trim( $lift['changeSetId'] ) || strlen( $lift['changeSetId'] ) > 200 || ! is_string( $lift['state'] ) || '' === trim( $lift['state'] ) || ! is_string( $lift['label'] ) || '' === trim( $lift['label'] ) ) {
			return null;
		}
		$encoded = wp_json_encode( $lift );
		$budget  = 2048;
		return is_string( $encoded ) && strlen( $encoded ) <= 65536 && $this->bounded_json( $lift, 0, $budget ) ? $lift : null;
	}

	/**
	 * Bound recursion, node count and individual strings; reject non-JSON values.
	 *
	 * @param mixed $value  JSON value.
	 * @param int   $depth  Depth.
	 * @param int   $budget Remaining nodes.
	 * @return bool
	 */
	private function bounded_json( $value, $depth, &$budget ) {
		if ( $depth > 12 || --$budget < 0 ) {
			return false;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				if ( strlen( (string) $key ) > 200 || ! $this->bounded_json( $child, $depth + 1, $budget ) ) {
					return false;
				}
			}
			return true;
		}
		return null === $value || is_bool( $value ) || is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) || ( is_string( $value ) && strlen( $value ) <= 8192 );
	}

	/**
	 * Display the server label and paired counts, never calculate a verdict.
	 *
	 * @param array $lift Server reading.
	 * @return array { label, line }.
	 */
	public function lift_view( array $lift ) {
		$label = isset( $lift['label'] ) && is_string( $lift['label'] ) ? $lift['label'] : '';
		$line  = '';
		$c     = isset( $lift['counts']['treated'] ) ? $lift['counts']['treated'] : null;
		if ( isset( $lift['state'] ) && 'stopped' !== $lift['state'] && is_array( $c ) && isset( $c['before'], $c['after'], $c['pairs'] ) && is_int( $c['before'] ) && is_int( $c['after'] ) && is_int( $c['pairs'] ) && $c['pairs'] > 0 && $c['before'] >= 0 && $c['after'] >= 0 && $c['before'] <= $c['pairs'] && $c['after'] <= $c['pairs'] ) {
			/* translators: 1: citations after, 2: comparable answer pairs, 3: citations before. */
			$line = sprintf( __( 'Cited in %1$d of %2$d answers after the change, %3$d of %2$d before.', 'mantar-beacon-answer-readiness' ), $c['after'], $c['pairs'], $c['before'] );
		}
		return array(
			'label' => $label,
			'line'  => $line,
		);
	}

	/**
	 * Attach Beacon's before-and-after result to a change.
	 *
	 * @param int    $post_id  Post.
	 * @param string $draft_id Draft ID.
	 * @param array  $result   { before: {score, grade}, after: {score, grade}, checkedAt }.
	 * @return bool Whether a change was found.
	 */
	public function set_result( $post_id, $draft_id, array $result ) {
		return in_array( $this->set_result_checked( $post_id, $draft_id, $result )['status'], array( 'stored', 'duplicate' ), true );
	}

	/**
	 * Distinguish invalid/unknown targets from a failed durable receipt CAS.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $draft_id Draft ID.
	 * @param array  $result Result payload.
	 * @return array Storage status.
	 */
	public function set_result_checked( $post_id, $draft_id, array $result ) {
		$admitted = beacon()->connection->admission();
		$identity = $admitted['record']['connection_id'] ?? '';
		$record   = $this->get( $post_id, (string) $draft_id );
		if ( ! $record || '' === $identity || ( $record['connection_id'] ?? '' ) !== $identity ) {
			return array( 'status' => 'skipped' );
		}
		$revision = array_key_exists( 'resultRevision', $result ) ? $this->result_revision( $result['resultRevision'] ) : null;
		if ( array_key_exists( 'resultRevision', $result ) && null === $revision ) {
			return array(
				'status' => 'skipped',
				'reason' => 'invalid_revision',
			);
		}
		$side  = static function ( $value ) {
			if ( ! is_array( $value ) ) {
				return null;
			}
			$score = isset( $value['score'] ) && is_numeric( $value['score'] ) ? $value['score'] + 0 : null;
			$score = is_float( $score ) && ! is_finite( $score ) ? null : $score;
			return array(
				'score' => $score,
				'grade' => isset( $value['grade'] ) && is_scalar( $value['grade'] ) ? sanitize_text_field( (string) $value['grade'] ) : '',
			);
		};
		$value = array(
			'before'    => $side( isset( $result['before'] ) ? $result['before'] : null ),
			'after'     => $side( isset( $result['after'] ) ? $result['after'] : null ),
			'checkedAt' => isset( $result['checkedAt'] ) && is_string( $result['checkedAt'] ) ? sanitize_text_field( $result['checkedAt'] ) : '',
		);
		if ( null !== $revision ) {
			$value['resultRevision'] = $revision;
		}
		if ( array_key_exists( 'lift', $result ) ) {
			$tombstone = null === $result['lift'];
			$lift      = $tombstone ? null : $this->validated_lift( $result['lift'], $record['page_id'] );
			if ( $tombstone && null === $revision ) {
				return array(
					'status' => 'skipped',
					'reason' => 'missing_revision',
				);
			}
			if ( ! $tombstone && null === $lift ) {
				return array( 'status' => 'skipped' );
			}
			$value['lift'] = $lift;
		}
		return $this->with_result_admission(
			$admitted,
			function () use ( $post_id, $draft_id, $identity, $value ) {
				for ( $attempt = 0; $attempt < 3; ++$attempt ) {
					$current = $this->get( $post_id, (string) $draft_id );
					if ( ! $current || ( $current['connection_id'] ?? '' ) !== $identity ) {
						return array( 'status' => 'skipped' );
					}
					$order = $this->result_order( $current['result'] ?? null, $value );
					if ( null !== $order ) {
						return $order;
					}
					$current['result'] = $value;
					if ( $this->put( $post_id, $current ) ) {
						return array( 'status' => 'stored' );
					}
				}
				return array( 'status' => 'retry' );
			}
		);
	}

	/**
	 * Queue a change whose report to Beacon failed.
	 *
	 * @param int         $post_id   Post.
	 * @param string      $change_id Change.
	 * @param string|null $operation Immutable report operation, or canonical current operation.
	 * @return bool Whether a durable queue entry exists.
	 */
	public function queue_report( $post_id, $change_id, $operation = null ) {
		$store = beacon()->local_store;
		if ( null === $operation ) {
			$record    = $this->get( $post_id, $change_id );
			$operation = $record['report_operation'] ?? 'legacy';
		}
		$name  = $this->report_name( $post_id, $change_id, $operation );
		$entry = array( (int) $post_id, $change_id, $operation );
		return $store->insert( $name, $entry ) || $store->get( $name ) === $entry;
	}

	/**
	 * Derive an outbox key bound to one immutable report operation.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $change_id Change ID.
	 * @param string $operation Report operation ID.
	 * @return string Option name.
	 */
	private function report_name( $post_id, $change_id, $operation ) {
		return 'beacon_report_item_' . hash( 'sha256', wp_json_encode( array( (int) $post_id, (string) $change_id, (string) $operation ) ) );
	}

	/**
	 * Remove a change from the report queue.
	 *
	 * @param int    $post_id   Post.
	 * @param string $change_id Change.
	 * @param string $operation Exact report operation being acknowledged.
	 */
	public function dequeue_report( $post_id, $change_id, $operation = 'legacy' ) {
		$name = $this->report_name( $post_id, $change_id, $operation );
		$raw  = beacon()->local_store->raw( $name );
		if ( null !== $raw ) {
			beacon()->local_store->remove( $name, $raw );
		}
		if ( 'legacy' === $operation ) {
			$name = 'beacon_report_item_' . hash( 'sha256', (int) $post_id . ':' . $change_id );
			$raw  = beacon()->local_store->raw( $name );
			if ( null !== $raw && maybe_unserialize( $raw ) === array( (int) $post_id, $change_id ) ) {
				beacon()->local_store->remove( $name, $raw );
			}
		}
	}

	/**
	 * Changes waiting to be reported.
	 *
	 * @return array
	 */
	public function report_queue() {
		$store    = beacon()->local_store;
		$raw      = $store->raw( self::QUEUE_OPTION );
		$legacy   = null === $raw ? array() : maybe_unserialize( $raw );
		$migrated = is_array( $legacy );
		foreach ( is_array( $legacy ) ? $legacy : array() as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry[0], $entry[1] ) || ! $this->queue_report( $entry[0], $entry[1] ) ) {
				$migrated = false;
			}
		}
		if ( null !== $raw && $migrated ) {
			// Retain the exact legacy queue if any replacement receipt failed.
			$store->remove( self::QUEUE_OPTION, $raw );
		}
		$queue = array();
		foreach ( beacon()->local_store->scan( 'beacon_report_item_', 200 ) as $row ) {
			$entry = maybe_unserialize( $row['option_value'] );
			if ( ! is_array( $entry ) || ! isset( $entry[0], $entry[1] ) ) {
				continue;
			}
			if ( ! isset( $entry[2] ) ) {
				// Move old two-field rows without ever removing a newer operation.
				if ( $this->queue_report( $entry[0], $entry[1] ) ) {
					beacon()->local_store->remove( $row['option_name'], $row['option_value'] );
				}
				$record   = $this->get( $entry[0], $entry[1] );
				$entry[2] = $record['report_operation'] ?? 'legacy';
			}
			$queue[ $entry[0] . ':' . $entry[1] . ':' . $entry[2] ] = $entry;
		}
		return $queue;
	}

	/**
	 * Hex-encode for byte-exact storage.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function hex( $value ) {
		return bin2hex( (string) $value );
	}

	/**
	 * Decode a hex-stored value.
	 *
	 * @param string $hex Hex.
	 * @return string
	 */
	public static function unhex( $hex ) {
		if ( '' === $hex || ! ctype_xdigit( $hex ) || 0 !== strlen( $hex ) % 2 ) {
			return '';
		}
		return (string) hex2bin( $hex );
	}
}
