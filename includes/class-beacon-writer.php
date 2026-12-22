<?php
/**
 * Applies approved changes and undoes them.
 *
 * Apply keeps the exact previous value, writes the new value through the
 * matching WordPress, WooCommerce or SEO plugin API, reads it back to confirm
 * and reports the write to Beacon. Undo restores the previous value byte for
 * byte. Writes never change a post's status.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Apply and undo.
 */
class Beacon_Writer {

	/**
	 * Claims owned by this request, keyed by post.
	 *
	 * @var array
	 */
	private $claims = array();

	const POST_COLUMNS = array(
		'title'   => 'post_title',
		'excerpt' => 'post_excerpt',
		'body'    => 'post_content',
	);

	// Full native body ledgers are bounded, never a shortened overwrite source.
	const MAX_INLINE_ALT_BYTES       = 500000;
	const INLINE_ALT_JOURNAL_VERSION = 2;
	const INLINE_ALT_WRITER_FLOOR    = 'beacon-inline-alt-v2';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'beacon_maintenance_tasks', array( $this, 'recover_writes' ), 5 );
		add_action( 'beacon_maintenance_tasks', array( $this, 'retry_reports' ) );
	}

	/**
	 * Serialize writers by post and by physical attachment, across requests.
	 * An expired claim is never stolen here: recovery must reconcile its journal.
	 *
	 * @param int         $post_id Post.
	 * @param string      $change_id Change.
	 * @param string      $action Operation.
	 * @param string|null $value Edited value.
	 * @return array|WP_Error
	 */
	private function claimed( $post_id, $change_id, $action, $value = null ) {
		if ( beacon()->local_store->in_transaction() ) {
			return new WP_Error( 'beacon_write_busy', __( 'Another Beacon mutation is in progress.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		$record = $this->load( $post_id, $change_id );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		$resources = array( 'post:' . (int) $post_id );
		if ( 'alt' === $record['field'] ) {
			$resources[] = 'attachment:' . (int) $record['target'];
		}
		sort( $resources );
		$claim = array(
			'token'     => wp_generate_uuid4(),
			'post_id'   => (int) $post_id,
			'change_id' => $change_id,
			'expires'   => time() + 15 * MINUTE_IN_SECONDS,
			'resources' => $resources,
		);
		$owned = array();
		foreach ( $resources as $resource ) {
			$name = 'beacon_write_claim_' . hash( 'sha256', $resource );
			if ( ! beacon()->local_store->insert( $name, $claim ) ) {
				foreach ( $owned as $key ) {
					beacon()->local_store->remove( $key, maybe_serialize( $claim ) );
				}
				return new WP_Error( 'beacon_write_busy', __( 'Another Beacon write is in progress or awaiting recovery. Please try again after maintenance.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
			}
			$owned[] = $name;
		}
		$this->claims[ $post_id ] = $claim;
		try {
			return $this->{ $action . '_claimed' }( $post_id, $change_id, $value );
		} finally {
			if ( beacon()->local_store->in_transaction() ) {
				beacon()->local_store->rollback();
				$this->clear_field_cache( $post_id, $record );
			}
			$saved = beacon()->changes->get( $post_id, $change_id );
			// A fatal error or failed final save leaves both the journal and claims.
			if ( $saved && empty( $saved['_operation'] ) ) {
				foreach ( $owned as $key ) {
					beacon()->local_store->remove( $key, maybe_serialize( $claim ) );
				}
			}
			unset( $this->claims[ $post_id ] );
		}
	}

	/**
	 * Durably prepare a write before any content mutation.
	 *
	 * @param int    $post_id Post.
	 * @param array  $record Change, updated with journal revision.
	 * @param string $kind apply|undo.
	 * @param array  $before Current field value.
	 * @param string $value Intended bytes.
	 * @param bool   $exists Intended existence.
	 * @return bool
	 */
	private function prepare( $post_id, array &$record, $kind, array $before, $value, $exists ) {
		$claim                      = $this->claims[ $post_id ];
		$record['report_operation'] = wp_generate_uuid4();
		if ( ! isset( self::POST_COLUMNS[ $record['field'] ] ) ) {
			$record['storage_target'] = $this->meta_target( $post_id, $record );
		}
		$record['_operation'] = array(
			'claim'           => $claim,
			'kind'            => $kind,
			'from_status'     => $record['status'],
			'before_hex'      => Beacon_Changes::hex( $before['value'] ),
			'before_exists'   => $before['exists'],
			'intended_hex'    => Beacon_Changes::hex( $value ),
			'intended_exists' => $exists,
		);
		if ( isset( $record['inline_alt'] ) ) {
			if ( ! $this->inline_alt_valid( $post_id, $record ) || empty( $before['inline_exists'] ) ) {
				return false;
			}
			$record['_operation']['inline_before_hex']   = Beacon_Changes::hex( $before['inline_content'] );
			$record['_operation']['inline_intended_hex'] = $record['inline_alt'][ 'apply' === $kind ? 'written_hex' : 'previous_hex' ];
		}
		if ( 'apply' === $kind ) {
			$record['previous_hex']    = Beacon_Changes::hex( $before['value'] );
			$record['previous_exists'] = $before['exists'];
			$record['applied_by']      = get_current_user_id();
		}
		$record['status'] = 'apply' === $kind ? 'applying' : 'undoing';
		if ( ! beacon()->changes->put( $post_id, $record ) ) {
			return false;
		}
		do_action( 'beacon_write_prepared', $post_id, $record );
		$store = beacon()->local_store;
		if ( ! $store->begin() ) {
			return false;
		}
		// Lock the claim rows through mutation and the final journal save. Recovery
		// must acquire these same row locks before it can reconcile an expired lease.
		foreach ( $claim['resources'] as $resource ) {
			if ( $claim['expires'] <= time() || ! $store->lock( 'beacon_write_claim_' . hash( 'sha256', $resource ), maybe_serialize( $claim ) ) ) {
				return false;
			}
		}
		$this->clear_field_cache( $post_id, $record );
		if ( ! $this->lock_physical_targets( $post_id, $record ) ) {
			return false;
		}
		// A queued request may have waited on locks after capturing its before
		// value. Never use a journal that no longer matches the stored field.
		$current = $this->read( $post_id, $record );
		if ( $current !== $before || ( isset( $record['inline_alt'] ) && ! $this->can_edit( $post_id, $record ) ) || ( 'apply' === $kind && ( ! beacon()->snapshot->overwrite_source_is_complete( $post_id, $record ) || ! beacon()->changes->is_fresh( $post_id, $record ) ) ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Keep physical post/meta rows locked from final freshness through commit.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $record Change record.
	 * @return bool Whether all physical targets are locked.
	 */
	private function lock_physical_targets( $post_id, array $record ) {
		$objects = array( (int) $post_id );
		if ( ! isset( self::POST_COLUMNS[ $record['field'] ] ) ) {
			$target    = $this->meta_target( $post_id, $record );
			$objects[] = (int) $target[0];
		}
		return beacon()->local_store->lock_post_targets( $objects );
	}

	/**
	 * Commit content and the completed record while claims are still locked.
	 *
	 * @param int   $post_id Post.
	 * @param array $record Completed record.
	 * @return bool
	 */
	private function finish_write( $post_id, array &$record ) {
		if ( ! beacon()->changes->put( $post_id, $record ) ) {
			return false;
		}
		if ( in_array( $record['status'], array( 'applied', 'undone' ), true ) && ! beacon()->changes->queue_report( $post_id, $record['id'] ) ) {
			return false;
		}
		if ( in_array( $record['status'], array( 'applied', 'undone' ), true ) && is_wp_error( beacon()->importer->queue_post_sync( $post_id ) ) ) {
			// Metadata/schema writes do not run wp_after_insert_post. Their job must
			// still join content, journal and report atomically before commit.
			return false;
		}
		return beacon()->local_store->commit();
	}

	/**
	 * Remove values cached by WordPress/WooCommerce before a rollback or recovery.
	 *
	 * @param int   $post_id Post.
	 * @param array $record Change.
	 */
	private function clear_field_cache( $post_id, array $record ) {
		clean_post_cache( $post_id );
		wp_cache_delete( $post_id, 'posts' );
		wp_cache_delete( $post_id, 'post_meta' );
		if ( 'alt' === $record['field'] ) {
			clean_post_cache( (int) $record['target'] );
			wp_cache_delete( (int) $record['target'], 'post_meta' );
		}
		if ( function_exists( 'wc_delete_product_transients' ) && 'product' === get_post_type( $post_id ) ) {
			wc_delete_product_transients( $post_id );
		}
	}

	/**
	 * Reconcile abandoned writes without writing content or blessing new hashes.
	 * The journal remains authoritative when the observed value is ambiguous.
	 */
	public function recover_writes() {
		$store = beacon()->local_store;
		if ( $store->in_transaction() ) {
			return;
		}
		foreach ( $store->scan( 'beacon_write_claim_', 100 ) as $row ) {
			$claim = maybe_unserialize( $row['option_value'] );
			if ( ! is_array( $claim ) || ! isset( $claim['expires'], $claim['token'], $claim['resources'], $claim['post_id'], $claim['change_id'] ) || ! is_array( $claim['resources'] ) || $claim['expires'] > time() ) {
				continue;
			}
			if ( ! $store->begin() ) {
				continue;
			}
			$reconciled = null;
			try {
				// Use the writer's lock ordering for every resource, not just the row
				// that happened to be returned by the prefix scan. Missing rows are
				// allowed after a crash while acquiring a partial claim set.
				$resources = $claim['resources'];
				sort( $resources );
				$locked = true;
				foreach ( $resources as $resource ) {
					$name = 'beacon_write_claim_' . hash( 'sha256', $resource );
					$raw  = $store->raw( $name );
					$held = null === $raw ? null : maybe_unserialize( $raw );
					if ( null !== $raw && ( ! is_array( $held ) || $held['token'] !== $claim['token'] || ! $store->lock( $name, $raw ) ) ) {
						$locked = false;
						break;
					}
				}
				if ( ! $locked ) {
					continue;
				}
				$post_id = $claim['post_id'];
				$record  = beacon()->changes->get( $post_id, $claim['change_id'] );
				if ( $record ) {
					// Unknown composite versions must retain their journal AND leases.
					// Never reinterpret them as a legacy metadata-only interruption.
					if ( array_key_exists( 'inline_alt', $record ) && ! $this->inline_alt_valid( $post_id, $record ) ) {
						continue;
					}
					$this->clear_field_cache( $post_id, $record );
					if ( ! $this->lock_physical_targets( $post_id, $record ) ) {
						continue;
					}
				}
				$op   = $record && isset( $record['_operation'] ) ? $record['_operation'] : null;
				$done = true;
				if ( $op && $op['claim']['token'] === $claim['token'] ) {
					$current = $this->read( $post_id, $record );
					$hex     = Beacon_Changes::hex( $current['value'] );
					if ( $hex === $op['intended_hex'] && $current['exists'] === $op['intended_exists'] && $this->inline_operation_matches( $post_id, $record, $current, $op, 'intended' ) ) {
						$record['status'] = 'apply' === $op['kind'] ? 'applied' : 'undone';
						if ( 'apply' === $op['kind'] ) {
							$record['written_hex']    = $hex;
							$record['written_exists'] = $current['exists'];
							$record['applied_at']     = time();
							$record['live_at']        = time();
						} else {
							$record['undone_at'] = time();
						}
						$record['reported'] = false;
					} elseif ( $hex === $op['before_hex'] && $current['exists'] === $op['before_exists'] && $this->inline_operation_matches( $post_id, $record, $current, $op, 'before' ) ) {
						$record['status'] = $op['from_status'];
					} else {
						$record['status'] = 'failed';
						$record['error']  = __( 'An interrupted write conflicts with the current field. No content was changed during recovery; the original value is retained.', 'mantar-beacon-answer-readiness' );
					}
					unset( $record['_operation'] );
					$done = beacon()->changes->put( $post_id, $record );
				}
				if ( $done && $record && in_array( $record['status'], array( 'applied', 'undone', 'rejected' ), true ) && empty( $record['reported'] ) && empty( $record['report_blocked'] ) ) {
					// Also recover death after the completed record but before reporting.
					$done       = beacon()->changes->queue_report( $post_id, $record['id'] );
					$reconciled = $done ? $post_id : null;
				}
				if ( null !== $reconciled && is_wp_error( beacon()->importer->queue_post_sync( $reconciled ) ) ) {
					$done       = false;
					$reconciled = null;
				}
				if ( $done ) {
					foreach ( $resources as $resource ) {
						$name = 'beacon_write_claim_' . hash( 'sha256', $resource );
						$raw  = $store->raw( $name );
						$held = null === $raw ? null : maybe_unserialize( $raw );
						if ( is_array( $held ) && $held['token'] === $claim['token'] && ! $store->remove( $name, $raw ) ) {
							$done = false;
							break;
						}
					}
					if ( ! $done || ! $store->commit() ) {
						$reconciled = null;
					}
				}
			} finally {
				$store->rollback();
			}
		}
	}

	/**
	 * The display name Beacon's change log shows for a user, or null.
	 *
	 * @param int $user_id User.
	 * @return string|null
	 */
	public static function actor_name( $user_id ) {
		$user = $user_id ? get_userdata( (int) $user_id ) : false;
		$name = $user ? trim( wp_strip_all_tags( (string) $user->display_name ) ) : '';
		return '' === $name ? null : mb_substr( $name, 0, 120 );
	}

	/**
	 * Whether a structured-data change adds a node Beacon prints itself (FAQPage),
	 * as opposed to product details merged into WooCommerce's own Product.
	 *
	 * @param string $json Proposed or edited JSON-LD.
	 * @return bool
	 */
	public static function adds_own_schema( $json ) {
		return (bool) preg_match( '/"@type"\s*:\s*(\[[^\]]*)?"(?:FAQPage|Organization)"/', $json );
	}

	/**
	 * A readable label for a field.
	 *
	 * @param string $field     Field.
	 * @param string $post_type Post type.
	 * @return string
	 */
	public static function label( $field, $post_type = 'post' ) {
		$product = 'product' === $post_type;
		switch ( $field ) {
			case 'title':
				return $product ? __( 'Product name', 'mantar-beacon-answer-readiness' ) : __( 'Title', 'mantar-beacon-answer-readiness' );
			case 'seo_title':
				return __( 'SEO title', 'mantar-beacon-answer-readiness' );
			case 'description':
				return __( 'Meta description', 'mantar-beacon-answer-readiness' );
			case 'excerpt':
				return $product ? __( 'Short description', 'mantar-beacon-answer-readiness' ) : __( 'Excerpt', 'mantar-beacon-answer-readiness' );
			case 'body':
				return $product ? __( 'Product description', 'mantar-beacon-answer-readiness' ) : __( 'Content', 'mantar-beacon-answer-readiness' );
			case 'alt':
				return __( 'Image alt text', 'mantar-beacon-answer-readiness' );
			case 'schema':
				return __( 'Structured data', 'mantar-beacon-answer-readiness' );
		}
		return $field;
	}

	/**
	 * Whether the current user may change this field on this post.
	 *
	 * @param int   $post_id Post.
	 * @param array $record  Change.
	 * @return bool
	 */
	public function can_edit( $post_id, array $record ) {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		if ( 'alt' === $record['field'] && ! current_user_can( 'edit_post', (int) $record['target'] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Load a change and check the caller may act on it.
	 *
	 * @param int    $post_id   Post.
	 * @param string $change_id Change.
	 * @return array|WP_Error
	 */
	private function load( $post_id, $change_id ) {
		$record = beacon()->changes->get( $post_id, $change_id );
		if ( ! $record ) {
			return new WP_Error( 'beacon_not_found', __( 'That change no longer exists.', 'mantar-beacon-answer-readiness' ), array( 'status' => 404 ) );
		}
		if ( array_key_exists( 'inline_alt', $record ) && ! $this->inline_alt_valid( $post_id, $record ) ) {
			return new WP_Error( 'beacon_inline_alt_journal_unsupported', __( 'This composite image-alt journal requires a compatible Beacon writer. No record or content was changed. Downgrade is unsupported while composite journals remain.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		if ( ! $this->can_edit( $post_id, $record ) ) {
			return new WP_Error( 'beacon_forbidden', __( 'You are not allowed to change this page.', 'mantar-beacon-answer-readiness' ), array( 'status' => 403 ) );
		}
		return $record;
	}

	/**
	 * Apply a change, optionally with the reviewer's edited value.
	 *
	 * @param int         $post_id   Post.
	 * @param string      $change_id Change.
	 * @param string|null $value     Edited value, or null for Beacon's draft.
	 * @return array|WP_Error The change as the editor shows it, plus 'dropped'.
	 */
	public function apply( $post_id, $change_id, $value = null ) {
		return $this->claimed( (int) $post_id, $change_id, 'apply', $value );
	}

	/**
	 * Apply while holding the durable claims.
	 *
	 * @param int         $post_id Post.
	 * @param string      $change_id Change.
	 * @param string|null $value Edited value.
	 * @return array|WP_Error
	 */
	private function apply_claimed( $post_id, $change_id, $value = null ) {
		$post_id = (int) $post_id;
		$record  = $this->load( $post_id, $change_id );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		if ( ! in_array( $record['status'], array( 'pending', 'undone' ), true ) ) {
			return new WP_Error( 'beacon_not_pending', __( 'This change is not waiting for review.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		if ( ! beacon()->snapshot->is_eligible( $post_id ) ) {
			return new WP_Error( 'beacon_not_published', __( 'Beacon only changes published pages. Publish this page first.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		// All in One SEO and Slim SEO keep these fields outside post meta; never
		// write a copy that would print beside theirs or be silently ignored.
		$owned = beacon()->seo->field_owned_error( $record['field'] );
		if ( ! $owned && 'schema' === $record['field'] && self::adds_own_schema( null === $value ? (string) $record['proposed'] : (string) $value ) ) {
			// Product details ride WooCommerce's own Product markup; only a node
			// Beacon would print itself competes with another SEO plugin's graph.
			$owned = beacon()->seo->schema_owned_error();
		}
		if ( $owned ) {
			return $owned;
		}
		$this->clear_field_cache( $post_id, $record );
		if ( ! beacon()->snapshot->overwrite_source_is_complete( $post_id, $record ) ) {
			return new WP_Error( 'beacon_source_shortened', __( 'Beacon cannot confirm that this draft used the entire source field, so replacing it could erase an unseen edit. No write was made. Edit this field directly in WordPress.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		if ( ! beacon()->changes->is_fresh( $post_id, $record ) ) {
			$record['status'] = 'stale';
			beacon()->changes->put( $post_id, $record );
			return new WP_Error( 'beacon_stale', __( 'This page changed after Beacon read it, so this draft is out of date. Ask Beacon for a new draft.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}

		$value   = null === $value ? $record['proposed'] : (string) $value;
		$edited  = $value !== $record['proposed'];
		$dropped = array();

		if ( 'schema' === $record['field'] ) {
			$checked = beacon()->schema->validate_json( $post_id, $value );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
			$dropped = $checked['dropped'];
			$current = get_post_meta( $post_id, '_beacon_schema', true );
			if ( isset( $checked['nodes']['Organization'] ) ) {
				$record['organization_schema'] = true;
				if ( ! $this->organization_storage_restorable( $post_id ) ) {
					return $this->schema_preservation_error();
				}
			}
			$current = is_array( $current ) ? $current : array();

			foreach ( $checked['nodes'] as $type => $node ) {
				if ( ( $checked['graph'] || 'Organization' === $type ) && isset( $current[ $type ] ) && ! beacon()->schema->preserves_structure( $current[ $type ], $node ) ) {
					return new WP_Error( 'beacon_schema_preservation_failed', __( 'This graph would remove existing structured-data properties or entries. No write was made.', 'mantar-beacon-answer-readiness' ), array( 'status' => 422 ) );
				}
				$current[ $type ] = $node;
			}
			// Public receipt identity must match the authored graph, not the private
			// map used for exact CAS/read-back and Undo. Persist both in the journal.
			$record['schema_report_written']  = $checked['canonical'];
			$before_schema                    = get_post_meta( $post_id, '_beacon_schema', true );
			$record['schema_report_previous'] = is_array( $before_schema ) && $before_schema ? (string) wp_json_encode(
				array(
					'@context' => 'https://schema.org',
					'@graph'   => array_values( $before_schema ),
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			) : '';

			$value = (string) wp_json_encode( $current, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		} elseif ( in_array( $record['field'], array( 'seo_title', 'description', 'alt' ), true ) ) {
			$value = sanitize_text_field( $value );
		} elseif ( in_array( $record['field'], array( 'body', 'excerpt' ), true ) ) {
			// Filter before recording the intended write, including WooCommerce descriptions.
			$value = wp_kses_post( $value );
		}
		if ( 'alt' === $record['field'] ) {
			$inline = $this->plan_inline_alt( $post_id, (int) $record['target'], $value );
			if ( is_wp_error( $inline ) ) {
				return $inline;
			}
			unset( $record['inline_alt'] );
			if ( null !== $inline ) {
				$record['inline_alt'] = $inline;
			}
		}

		$previous          = $this->read( $post_id, $record );
		$hash_before       = beacon()->snapshot->current_hash( $post_id );
		$record['edited']  = $edited;
		$record['dropped'] = $dropped;
		if ( ! $this->prepare( $post_id, $record, 'apply', $previous, $value, true ) ) {
			return new WP_Error( 'beacon_journal_failed', __( 'The durable write journal could not be secured. No write was started.', 'mantar-beacon-answer-readiness' ), array( 'status' => 503 ) );
		}
		$written = $this->write( $post_id, $record, $value, true );
		if ( is_wp_error( $written ) ) {
			return $written;
		}
		do_action( 'beacon_write_mutated', $post_id, $record );
		if ( isset( $record['inline_alt'] ) ) {
			$this->clear_field_cache( $post_id, $record );
		}
		// Receipt bytes and existence describe the final native read-back, including
		// late mutation callbacks. Neither an empty value nor Apply implies existence.
		$after = $this->read( $post_id, $record );
		if ( isset( $record['inline_alt'] ) && ( ! beacon()->local_store->in_transaction() || ! $this->can_edit( $post_id, $record ) || ! $after['exists'] || $after['value'] !== $value || ! $this->inline_operation_matches( $post_id, $record, $after, $record['_operation'], 'intended' ) ) ) {
			return new WP_Error( 'beacon_inline_alt_write_mismatch', __( 'WordPress did not retain both approved image-alt targets exactly. The transaction must roll back; the prepared originals remain available for recovery.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		if ( 'schema' === $record['field'] ) {
			// Include native sanitize filters AND late mutation callbacks in the
			// read-back fence. Canonical receipts cannot describe unwritten bytes.
			if ( $after['value'] !== $value || ! $after['exists'] ) {
				beacon()->local_store->rollback();
				$this->clear_field_cache( $post_id, $record );
				$record['status'] = 'failed';
				$record['error']  = __( 'WordPress transformed the approved structured data. The write was rolled back and no authored-graph receipt was sent.', 'mantar-beacon-answer-readiness' );
				unset( $record['_operation'] );
				// If this CAS fails, the durable prepared journal and claims remain
				// for recovery; never mark an uncommitted map applied or reported.
				beacon()->changes->put( $post_id, $record );
				return new WP_Error( 'beacon_schema_write_mismatch', $record['error'], array( 'status' => 409 ) );
			}
		}

		if ( $after['value'] === $previous['value'] && $value !== $previous['value'] ) {
			$record['status'] = 'failed';
			$record['error']  = __( 'WordPress did not save the new value. Another plugin may have blocked the change.', 'mantar-beacon-answer-readiness' );
			unset( $record['_operation'] );
			$this->finish_write( $post_id, $record );
			return new WP_Error( 'beacon_write_failed', $record['error'], array( 'status' => 500 ) );
		}

		$record['status']          = 'applied';
		$record['previous_hex']    = Beacon_Changes::hex( $previous['value'] );
		$record['previous_exists'] = $previous['exists'];
		$record['written_hex']     = Beacon_Changes::hex( $after['value'] );
		$record['written_exists']  = $after['exists'];
		$record['applied_at']      = time();
		$record['applied_by']      = get_current_user_id();
		$record['live_at']         = time();
		$record['edited']          = $edited;
		$record['dropped']         = $dropped;
		$record['error']           = '';
		$record['reported']        = false;
		$record['report_blocked']  = false;
		$record['approve_sent']    = false;
		unset( $record['approve_conflict'] );
		unset( $record['_operation'] );

		beacon()->changes->record_write( $post_id, $hash_before, beacon()->snapshot->current_hash( $post_id ) );
		if ( ! $this->finish_write( $post_id, $record ) ) {
			return new WP_Error( 'beacon_journal_failed', __( 'The write is awaiting recovery. Its original value is safely retained.', 'mantar-beacon-answer-readiness' ), array( 'status' => 503 ) );
		}
		$record = $this->report( $post_id, $record );

		$view            = beacon()->rest->view_change( $post_id, $record );
		$view['dropped'] = $dropped;
		return $view;
	}

	/**
	 * Undo an applied change, restoring the previous value exactly.
	 *
	 * @param int    $post_id   Post.
	 * @param string $change_id Change.
	 * @return array|WP_Error
	 */
	public function undo( $post_id, $change_id ) {
		return $this->claimed( (int) $post_id, $change_id, 'undo' );
	}

	/**
	 * Undo while holding the durable claims.
	 *
	 * @param int    $post_id Post.
	 * @param string $change_id Change.
	 * @return array|WP_Error
	 */
	private function undo_claimed( $post_id, $change_id ) {
		$post_id = (int) $post_id;
		$record  = $this->load( $post_id, $change_id );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		if ( 'applied' !== $record['status'] ) {
			return new WP_Error( 'beacon_not_applied', __( 'Only applied changes can be undone.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}

		if ( null === $this->written_exists( $record ) ) {
			return new WP_Error( 'beacon_undo_existence_unknown', __( 'This older metadata receipt did not record written field existence. Undo is unavailable because Beacon cannot safely distinguish a retained value from a later deletion. Edit this field directly in WordPress.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		$this->clear_field_cache( $post_id, $record );
		$current = $this->read( $post_id, $record );
		if ( ! $this->matches_written( $record, $current ) ) {
			return new WP_Error( 'beacon_undo_conflict', __( 'This field was edited after the change was applied. Undo would overwrite that edit, so it was not done.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}

		$previous    = beacon()->changes->previous_value( $record );
		$exists      = ! empty( $record['previous_exists'] );
		$hash_before = beacon()->snapshot->current_hash( $post_id );
		if ( ! $this->prepare( $post_id, $record, 'undo', $current, $previous, $exists ) ) {
			return new WP_Error( 'beacon_journal_failed', __( 'The durable undo journal could not be secured. No write was started.', 'mantar-beacon-answer-readiness' ), array( 'status' => 503 ) );
		}
		$result = $this->write( $post_id, $record, $previous, $exists );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$after = $this->read( $post_id, $record );
		if ( $after['value'] !== $previous || $after['exists'] !== $exists ) {
			// Save filters (trimming, kses, another plugin's meta sanitizer) changed the
			// restored value. Put the bytes that were stored before back exactly.
			if ( isset( self::POST_COLUMNS[ $record['field'] ] ) ) {
				$this->write_raw_column( $post_id, self::POST_COLUMNS[ $record['field'] ], $previous );
			} elseif ( $exists && 'schema' !== $record['field'] ) {
				list( $object_id, $key ) = $this->meta_target( $post_id, $record );
				$this->write_raw_meta( $object_id, $key, $previous );
			}
			$after = $this->read( $post_id, $record );
		}
		if ( $after['value'] !== $previous || $after['exists'] !== $exists || ! $this->inline_operation_matches( $post_id, $record, $after, $record['_operation'], 'intended' ) ) {
			return new WP_Error( 'beacon_undo_failed', __( 'The previous value could not be restored exactly. Nothing else was changed.', 'mantar-beacon-answer-readiness' ), array( 'status' => 500 ) );
		}

		$record['status'] = 'undone';
		do_action( 'beacon_write_mutated', $post_id, $record );
		// Late callbacks can change or remove any restored field. Confirm native
		// bytes and existence before completing the journal or reporting Undo.
		$this->clear_field_cache( $post_id, $record );
		$after = $this->read( $post_id, $record );
		if ( isset( $record['inline_alt'] ) ) {
			if ( ! beacon()->local_store->in_transaction() || ! $this->can_edit( $post_id, $record ) || $after['value'] !== $previous || $after['exists'] !== $exists || ! $this->inline_operation_matches( $post_id, $record, $after, $record['_operation'], 'intended' ) ) {
				return $this->inline_alt_error();
			}
		}
		if ( $after['value'] !== $previous || $after['exists'] !== $exists ) {
			// claimed() rolls back while retaining the prepared journal and claims.
			return new WP_Error( 'beacon_undo_failed', __( 'The previous value could not be restored exactly. Nothing else was changed.', 'mantar-beacon-answer-readiness' ), array( 'status' => 500 ) );
		}
		$record['undone_at']      = time();
		$record['undone_by']      = get_current_user_id();
		$record['reported']       = false;
		$record['report_blocked'] = false;
		unset( $record['_operation'] );
		beacon()->changes->record_write( $post_id, $hash_before, beacon()->snapshot->current_hash( $post_id ) );
		if ( ! $this->finish_write( $post_id, $record ) ) {
			return new WP_Error( 'beacon_journal_failed', __( 'Undo is awaiting recovery. Its original value is safely retained.', 'mantar-beacon-answer-readiness' ), array( 'status' => 503 ) );
		}
		$record = $this->report( $post_id, $record );

		return beacon()->rest->view_change( $post_id, $record );
	}

	/**
	 * Written existence from a completed receipt, or null when metadata history
	 * is unknown. Legacy post columns always exist. Never infer metadata existence
	 * from written bytes, prior existence, or the current field; keep ledgers intact.
	 *
	 * @param array $record Change.
	 * @return bool|null
	 */
	public function written_exists( array $record ) {
		if ( isset( $record['written_exists'] ) && is_bool( $record['written_exists'] ) ) {
			return $record['written_exists'];
		}
		return isset( self::POST_COLUMNS[ $record['field'] ] ) ? true : null;
	}

	/**
	 * The same byte-and-existence fence for native view eligibility and Undo.
	 *
	 * @param array $record Completed change.
	 * @param array $current Native field read-back.
	 * @return bool
	 */
	public function matches_written( array $record, array $current ) {
		$exists = $this->written_exists( $record );
		$inline = ! array_key_exists( 'inline_alt', $record ) || ( is_array( $record['inline_alt'] ) && $this->inline_alt_valid( $record['inline_alt']['post_id'] ?? 0, $record ) && ! empty( $current['inline_read_verified'] ) && ! empty( $current['inline_exists'] ) && isset( $current['inline_content'] ) && Beacon_Changes::hex( $current['inline_content'] ) === $record['inline_alt']['written_hex'] );
		return $inline && null !== $exists && $current['exists'] === $exists && beacon()->changes->written_value( $record ) === $current['value'];
	}

	/**
	 * Reject a change. It stays in the history and is never offered again.
	 *
	 * @param int    $post_id   Post.
	 * @param string $change_id Change.
	 * @return array|WP_Error
	 */
	public function reject( $post_id, $change_id ) {
		return $this->claimed( (int) $post_id, $change_id, 'reject' );
	}

	/**
	 * Reject while holding the durable claims.
	 *
	 * @param int    $post_id Post.
	 * @param string $change_id Change.
	 * @return array|WP_Error
	 */
	private function reject_claimed( $post_id, $change_id ) {
		$post_id = (int) $post_id;
		$record  = $this->load( $post_id, $change_id );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		if ( ! in_array( $record['status'], array( 'pending', 'stale', 'undone', 'failed' ), true ) ) {
			return new WP_Error( 'beacon_not_pending', __( 'This change is not waiting for review.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		$record['status']           = 'rejected';
		$record['report_operation'] = wp_generate_uuid4();
		$record['reported']         = false;
		$record['report_blocked']   = false;
		if ( ! beacon()->changes->put( $post_id, $record ) ) {
			return new WP_Error( 'beacon_write_busy', __( 'The change was updated concurrently. Please reload.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		$record = $this->report( $post_id, $record );
		return beacon()->rest->view_change( $post_id, $record );
	}

	/**
	 * Read a field's current stored value exactly.
	 *
	 * @param int   $post_id Post.
	 * @param array $record  Change (field, target).
	 * @return array { value: string, exists: bool }
	 */
	public function read( $post_id, array $record ) {
		$field = $record['field'];
		if ( array_key_exists( 'inline_alt', $record ) ) {
			return $this->inline_sql_state( $post_id, (int) ( $record['target'] ?? 0 ) );
		}
		if ( isset( self::POST_COLUMNS[ $field ] ) ) {
			$product = $this->product( $post_id );
			if ( $product ) {
				$getters = array(
					'title'   => 'get_name',
					'excerpt' => 'get_short_description',
					'body'    => 'get_description',
				);
				return array(
					'value'  => (string) $product->{$getters[ $field ]}( 'edit' ),
					'exists' => true,
				);
			}
			return array(
				'value'  => (string) get_post_field( self::POST_COLUMNS[ $field ], $post_id, 'raw' ),
				'exists' => true,
			);
		}
		list( $object_id, $key ) = $this->meta_target( $post_id, $record );
		$exists                  = metadata_exists( 'post', $object_id, $key );
		$value                   = $exists ? get_post_meta( $object_id, $key, true ) : '';
		if ( 'schema' === $field ) {
			$value = $exists && is_array( $value ) ? (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '';
		}
		$state = array(
			'value'  => is_scalar( $value ) ? (string) $value : '',
			'exists' => $exists,
		);
		return $state;
	}

	/**
	 * Read the two physical targets, not possibly warmed native object caches.
	 *
	 * @param int $post_id Owning post ID.
	 * @param int $attachment_id Image attachment ID.
	 * @return array Physical values and verified-read flags.
	 */
	private function inline_sql_state( $post_id, $attachment_id ) {
		global $wpdb;
		// A plain SELECT can retain an old InnoDB read view even after the
		// physical-target helper locked and cache-primed the latest rows. Use
		// current reads inside the owned transaction; preflight stays read-only.
		// The helper already locks sorted posts, then their full meta ranges.
		// SQLite's adapter owns the database writer lock and has no FOR UPDATE.
		$locking = beacon()->local_store->in_transaction() && ! ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Exact composite fences on the already-locked native rows; planning is rechecked under locks.
		$post    = $locking
			? $wpdb->get_row( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $post_id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ), ARRAY_A );
		$post_ok = '' === $wpdb->last_error && is_array( $post ) && isset( $post['post_content'] );
		$rows    = $locking
			? $wpdb->get_results( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 2 FOR UPDATE", $attachment_id, '_wp_attachment_image_alt' ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 2", $attachment_id, '_wp_attachment_image_alt' ), ARRAY_A );
		$meta_ok = '' === $wpdb->last_error && is_array( $rows ) && count( $rows ) <= 1;
		// phpcs:enable
		$value = $rows ? maybe_unserialize( $rows[0]['meta_value'] ) : '';
		return array(
			'value'                => is_scalar( $value ) ? (string) $value : '',
			'exists'               => ! empty( $rows ),
			'inline_content'       => $post_ok ? $post['post_content'] : '',
			'inline_exists'        => $post_ok,
			'inline_read_verified' => $post_ok && $meta_ok && is_string( $value ),
		);
	}

	/**
	 * Write a field.
	 *
	 * @param int    $post_id Post.
	 * @param array  $record  Change.
	 * @param string $value   Value.
	 * @param bool   $exists  False removes the meta entirely (restoring "not set").
	 * @return true|WP_Error
	 */
	private function write( $post_id, array $record, $value, $exists ) {
		$field = $record['field'];
		if ( isset( $record['inline_alt'] ) ) {
			$op = $record['_operation'] ?? array();
			if ( ! $this->inline_alt_valid( $post_id, $record ) || ! isset( $this->claims[ $post_id ], $op['claim'], $op['inline_intended_hex'] ) || $op['claim']['token'] !== $this->claims[ $post_id ]['token'] || ! beacon()->local_store->in_transaction() || ! $this->inline_operation_matches( $post_id, $record, $this->read( $post_id, $record ), $op, 'before' ) ) {
				return $this->inline_alt_error();
			}
			$body = Beacon_Changes::unhex( $op['inline_intended_hex'] );
			// The composite changes saved WordPress HTML, not Woo's product model.
			// Stock Woo CPT save() resubmits every post string without wp_slash,
			// losing literal backslashes even in unrelated name/excerpt fields.
			// Use the native posts API for this exact column, retaining its hooks
			// and sanitization, only while the verified stock CPT mapping remains.
			$product = $this->product( $post_id );
			if ( $product && ! in_array( $product->get_data_store()->get_current_class_name(), array( 'WC_Product_Data_Store_CPT', 'WC_Product_Variable_Data_Store_CPT', 'WC_Product_Grouped_Data_Store_CPT', 'WC_Product_External_Data_Store_CPT' ), true ) ) {
				return $this->inline_alt_error();
			}
			$result = wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_content' => $body,
					)
				),
				true
			);
			if ( $product && ! is_wp_error( $result ) ) {
				wc_delete_product_transients( $post_id );
			}
			if ( is_wp_error( $result ) || ! beacon()->local_store->in_transaction() ) {
				return is_wp_error( $result ) ? $result : $this->inline_alt_error();
			}
			$second = $this->read( $post_id, $record );
			if ( empty( $second['inline_read_verified'] ) ) {
				return $this->inline_alt_error();
			}
			if ( 'undo' === $op['kind'] && $second['inline_content'] !== $body ) {
				// Trusted durable original only; never bypass sanitization for a draft.
				$this->write_raw_column( $post_id, 'post_content', $body );
			}
			$second = $this->read( $post_id, $record );
			if ( empty( $second['inline_read_verified'] ) || $second['inline_content'] !== $body ) {
				return $this->inline_alt_error();
			}
			// Native body callbacks may have changed the second target or permissions.
			// Refuse rather than overwrite such an edit with the attachment default.
			$this->clear_field_cache( $post_id, $record );
			if ( ! $this->can_edit( $post_id, $record ) || $second['exists'] !== $op['before_exists'] || Beacon_Changes::hex( $second['value'] ) !== $op['before_hex'] ) {
				return $this->inline_alt_error();
			}
		}
		if ( isset( self::POST_COLUMNS[ $field ] ) ) {
			$product = $this->product( $post_id );
			if ( $product ) {
				$setters = array(
					'title'   => 'set_name',
					'excerpt' => 'set_short_description',
					'body'    => 'set_description',
				);
				$product->{$setters[ $field ]}( $value );
				$product->save();
				return true;
			}
			$data = array( 'ID' => $post_id );

			$data[ self::POST_COLUMNS[ $field ] ] = $value;

			$result = wp_update_post( wp_slash( $data ), true );
			return is_wp_error( $result ) ? $result : true;
		}

		// Recheck after prepare locks the physical rows, including when undoing a prior Organization write.
		if ( 'schema' === $field && ! empty( $record['organization_schema'] ) && ! $this->organization_storage_restorable( $post_id ) ) {
			return $this->schema_preservation_error();
		}

		list( $object_id, $key ) = $this->meta_target( $post_id, $record );
		if ( ! $exists ) {
			delete_post_meta( $object_id, $key );
		} elseif ( 'schema' === $field ) {
			$data = json_decode( $value, true );
			update_post_meta( $object_id, $key, wp_slash( is_array( $data ) ? $data : array() ) );
		} else {
			update_post_meta( $object_id, $key, wp_slash( $value ) );
		}
		if ( in_array( $field, array( 'seo_title', 'description' ), true ) ) {
			beacon()->seo->refresh_caches( $post_id );
		}
		if ( isset( $record['inline_alt'] ) && ! beacon()->local_store->in_transaction() ) {
			return $this->inline_alt_error();
		}
		return true;
	}

	/**
	 * The writer journal can restore exactly one ordinary metadata map.
	 *
	 * @param int $post_id Post whose raw metadata will be restored.
	 * @return bool Whether the existing value can be restored exactly.
	 */
	private function organization_storage_restorable( $post_id ) {
		$meta = get_post_meta( $post_id );
		$rows = $meta[ Beacon_Schema::META ] ?? array();
		if ( ! $rows ) {
			return true;
		}
		if ( 1 !== count( $rows ) ) {
			return false;
		}
		$value = get_post_meta( $post_id, Beacon_Schema::META, true );
		return is_array( $value ) && maybe_serialize( $value ) === $rows[0]
			&& json_decode( (string) wp_json_encode( $value ), true ) === $value;
	}

	/**
	 * Refuse a write when the existing structured data cannot be restored exactly.
	 *
	 * @return WP_Error Preservation failure.
	 */
	private function schema_preservation_error() {
		return new WP_Error( 'beacon_schema_preservation_failed', __( 'Beacon cannot restore the existing structured data exactly. No write was made.', 'mantar-beacon-answer-readiness' ), array( 'status' => 422 ) );
	}

	/** Explicitly refuse ambiguous inline targets before any native mutation. */
	private function inline_alt_error() {
		return new WP_Error( 'beacon_inline_alt_unsupported', __( 'Beacon cannot safely update this inline image and its Media default together. Duplicate occurrences, unsupported blocks or a changed write boundary require a direct WordPress edit. No additional target was written.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
	}

	/**
	 * Validate the bounded composite ledger without repairing or normalizing it.
	 *
	 * @param int   $post_id Owning post ID.
	 * @param array $record Durable change record.
	 * @return bool Whether both physical targets are bound to this record.
	 */
	private function inline_alt_valid( $post_id, array $record ) {
		$plan = $record['inline_alt'] ?? null;
		if ( 'alt' !== $record['field'] || ! is_array( $plan ) || (int) $post_id <= 0 || (int) $record['target'] <= 0 || self::INLINE_ALT_JOURNAL_VERSION !== ( $plan['version'] ?? null ) || self::INLINE_ALT_WRITER_FLOOR !== ( $plan['writer_floor'] ?? null ) || false !== ( $plan['old_writer_downgrade_supported'] ?? null ) || ( $plan['post_id'] ?? null ) !== (int) $post_id || ( $plan['attachment_id'] ?? null ) !== (int) $record['target'] || ( isset( $record['storage_target'] ) && array( (int) $record['target'], '_wp_attachment_image_alt' ) !== $record['storage_target'] ) ) {
			return false;
		}
		foreach ( array( 'previous_hex', 'written_hex' ) as $key ) {
			if ( ! isset( $plan[ $key ] ) || ! is_string( $plan[ $key ] ) || strlen( $plan[ $key ] ) > 2 * self::MAX_INLINE_ALT_BYTES || 0 !== strlen( $plan[ $key ] ) % 2 || strspn( $plan[ $key ], '0123456789abcdef' ) !== strlen( $plan[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Recovery must match BOTH targets, never classify a partial save as applied.
	 *
	 * @param int    $post_id Owning post ID.
	 * @param array  $record Durable change record.
	 * @param array  $current Uncached physical target state.
	 * @param array  $op Prepared operation.
	 * @param string $which Operation boundary: before or intended.
	 * @return bool Whether the complete physical state matches that boundary.
	 */
	private function inline_operation_matches( $post_id, array $record, array $current, array $op, $which ) {
		if ( ! array_key_exists( 'inline_alt', $record ) ) {
			return ! array_key_exists( 'inline_before_hex', $op ) && ! array_key_exists( 'inline_intended_hex', $op );
		}
		$key = 'inline_' . $which . '_hex';
		if ( ! $this->inline_alt_valid( $post_id, $record ) || ! isset( $op['kind'], $op['inline_before_hex'], $op['inline_intended_hex'] ) || ! in_array( $op['kind'], array( 'apply', 'undo' ), true ) ) {
			return false;
		}
		$plan = $record['inline_alt'];
		return ! empty( $current['inline_read_verified'] ) && $op['inline_before_hex'] === $plan[ 'apply' === $op['kind'] ? 'previous_hex' : 'written_hex' ] && $op['inline_intended_hex'] === $plan[ 'apply' === $op['kind'] ? 'written_hex' : 'previous_hex' ] && isset( $current['inline_content'], $op[ $key ] ) && ! empty( $current['inline_exists'] ) && Beacon_Changes::hex( $current['inline_content'] ) === $op[ $key ];
	}

	/**
	 * Exactly one supported occurrence is replaced. Delimiters and unrelated
	 * bytes stay untouched: tokenize block COMMENTS, then use core's HTML tag
	 * processor for the single IMG attribute, never an image regex/serializer.
	 * Classic/freeform/core-html and a top-level core/image leaf are supported.
	 * Every duplicate target, unknown/nested block target, raw-text/foreign HTML,
	 * malformed delimiter, conflicting block ID or incomplete token fails closed.
	 *
	 * @param int    $post_id Owning post ID.
	 * @param int    $attachment_id Image attachment ID.
	 * @param string $value Proposed alt text.
	 * @return array|null|WP_Error Composite plan, Media-only plan, or refusal.
	 */
	private function plan_inline_alt( $post_id, $attachment_id, $value ) {
		$state = $this->inline_sql_state( $post_id, $attachment_id );
		if ( ! $state['inline_read_verified'] || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $this->inline_alt_error();
		}
		$content = $state['inline_content'];
		$tokens  = $this->inline_markup_tokens( $content );
		if ( is_wp_error( $tokens ) ) {
			return $tokens;
		}
		$stack  = array();
		$count  = 0;
		$blocks = 0;
		$output = '';
		foreach ( $tokens as $token ) {
			$html = $token['html'];
			if ( 'comment' === $token['type'] && preg_match( '/^<!--\s*\/?wp:/', $html ) ) {
				// Parse only actual comment tokens, never comment-looking attributes.
				if ( ++$blocks > 2000 || ! preg_match( '/^<!--\s+(\/)?wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+(?:(\{.*\})\s+)?(\/)?-->$/sD', $html, $match ) ) {
					return $this->inline_alt_error();
				}
				$name  = ( ! empty( $match[2] ) ? $match[2] : 'core/' ) . $match[3];
				$attrs = ! empty( $match[4] ) ? json_decode( $match[4], true ) : array();
				if ( ! is_array( $attrs ) ) {
					return $this->inline_alt_error();
				}
				// Snapshot discovery casts all nonempty IDs to integers. Only an
				// actual integer may identify this target; every scalar alias must
				// refuse before zero-count Media fallback or an incomplete edit.
				// Invalid composite IDs cannot establish a safe non-target either.
				if ( 'core/image' === $name && isset( $attrs['id'] ) && ( ! is_scalar( $attrs['id'] ) || ( ! is_int( $attrs['id'] ) && (int) $attrs['id'] === (int) $attachment_id ) ) ) {
					return $this->inline_alt_error();
				}
				$target_block = 'core/image' === $name && isset( $attrs['id'] ) && is_scalar( $attrs['id'] ) && (string) $attrs['id'] === (string) $attachment_id;
				if ( $target_block && ( ! is_int( $attrs['id'] ) || array_key_exists( 'alt', $attrs ) || ! empty( $attrs['metadata']['bindings'] ) ) ) {
					return $this->inline_alt_error();
				}
				if ( ! empty( $match[1] ) ) {
					$open = array_pop( $stack );
					if ( ! $open || $open['name'] !== $name || $attrs || ( $open['target'] && $count !== $open['count'] + 1 ) ) {
						return $this->inline_alt_error();
					}
				} elseif ( ! empty( $match[5] ) ) {
					if ( $target_block ) {
						return $this->inline_alt_error();
					}
				} else {
					$stack[] = array(
						'name'   => $name,
						'attrs'  => $attrs,
						'target' => $target_block,
						'count'  => $count,
					);
					if ( count( $stack ) > 50 ) {
						return $this->inline_alt_error();
					}
				}
			} elseif ( 'tag' === $token['type'] ) {
				if ( preg_match( '/^<\/?([a-z][a-z0-9:-]*)/i', $html, $name ) && in_array( strtoupper( $name[1] ), array( 'SCRIPT', 'STYLE', 'TEXTAREA', 'TITLE', 'XMP', 'TEMPLATE', 'NOSCRIPT', 'NOEMBED', 'NOFRAMES', 'PLAINTEXT', 'IFRAME', 'SVG', 'MATH' ), true ) ) {
					return $this->inline_alt_error();
				}
				$processor = new WP_HTML_Tag_Processor( $html );
				if ( $processor->next_tag( 'IMG' ) ) {
					$classes = (string) $processor->get_attribute( 'class' );
					// WordPress 6.4 class helpers lowercase aliases. Preserve decoded
					// tokens and require the exact canonical, case-sensitive identity.
					$class_tokens = preg_split( '/[\x09\x0A\x0C\x0D\x20]+/', $classes, -1, PREG_SPLIT_NO_EMPTY );
					$is_target    = in_array( 'wp-image-' . $attachment_id, $class_tokens, true );
					$image_block  = 1 === count( $stack ) && 'core/image' === $stack[0]['name'];
					$block_target = $image_block && $stack[0]['target'];
					// Core scans the entire raw IMG tag, not just its decoded class.
					// Refuse a target raw reference without a supported class/block,
					// and require all raw identities on an admitted IMG to agree.
					// Otherwise a data/src/title/name reference can select a different
					// attachment, or bypass the inline plan via Media-only fallback.
					preg_match_all( '/wp-image-([0-9]+)/i', $html, $raw_ids );
					foreach ( $raw_ids[1] as $raw_id ) {
						if ( ( ! $is_target && ! $block_target && (int) $raw_id === (int) $attachment_id ) || ( ( $is_target || $block_target ) && $raw_id !== (string) $attachment_id ) ) {
							return $this->inline_alt_error();
						}
					}
					// Also validate decoded classes, including prefixes/suffixes and
					// padded IDs that raw Core does not necessarily decode. Admit only
					// the exact canonical token for this target, never those aliases.
					// Once this IMG belongs to the target, EVERY numeric association
					// on the same element must agree, not just matches of this ID.
					foreach ( $class_tokens as $class ) {
						preg_match_all( '/wp-image-([0-9]+)/i', $class, $numeric_ids );
						foreach ( $numeric_ids[1] as $numeric_id ) {
							if ( ( (int) $numeric_id === (int) $attachment_id || $is_target || $block_target ) && 'wp-image-' . $attachment_id !== $class ) {
								return $this->inline_alt_error();
							}
						}
					}
					if ( ! $is_target && preg_match( '/wp-image-' . $attachment_id . '(?![0-9])/', $classes ) ) {
						return $this->inline_alt_error();
					}
					if ( $is_target || $block_target ) {
						$classic = ! $stack || ( 1 === count( $stack ) && in_array( $stack[0]['name'], array( 'core/freeform', 'core/html' ), true ) );
						preg_match_all( '/(?:^|\s)wp-image-([0-9]+)(?=\s|$)/', $classes, $ids );
						if ( ( ! $classic && ! $block_target ) || ( $image_block && ! $block_target ) || count( array_unique( $ids[1] ) ) > 1 || ( $ids[1] && (int) $ids[1][0] !== $attachment_id ) || ++$count > 1 || ! $this->inline_image_attributes_supported( $html ) ) {
							return $this->inline_alt_error();
						}
						$processor->set_attribute( 'alt', $value );
						$html = $processor->get_updated_html();
						// Proposed or merchant-edited alt can itself introduce a raw ID.
						// Validate the intended bytes before preparing either journal.
						preg_match_all( '/wp-image-([0-9]+)/i', $html, $written_ids );
						foreach ( $written_ids[1] as $written_id ) {
							if ( $written_id !== (string) $attachment_id ) {
								return $this->inline_alt_error();
							}
						}
					}
				}
			}
			$output .= $html;
		}
		if ( $stack || strlen( $output ) > self::MAX_INLINE_ALT_BYTES ) {
			return $this->inline_alt_error();
		}
		if ( 0 === $count ) {
			return null;
		}
		$product = $this->product( $post_id );
		if ( $product && ! in_array( $product->get_data_store()->get_current_class_name(), array( 'WC_Product_Data_Store_CPT', 'WC_Product_Variable_Data_Store_CPT', 'WC_Product_Grouped_Data_Store_CPT', 'WC_Product_External_Data_Store_CPT' ), true ) ) {
			return $this->inline_alt_error();
		}
		// Older writers do not honor these markers: deployment downgrade is NOT
		// admitted. Unknown versions remain intact for a compatible operator.
		return array(
			'version'                        => self::INLINE_ALT_JOURNAL_VERSION,
			'writer_floor'                   => self::INLINE_ALT_WRITER_FLOOR,
			'old_writer_downgrade_supported' => false,
			'post_id'                        => (int) $post_id,
			'attachment_id'                  => (int) $attachment_id,
			'previous_hex'                   => Beacon_Changes::hex( $content ),
			'written_hex'                    => Beacon_Changes::hex( $output ),
		);
	}

	/**
	 * A bounded completeness lexer using only bytes, not WP 6.5's pause API.
	 * It never rewrites: quoted tag ends and comments are kept as whole tokens.
	 * WP's 6.2+ tag processor remains the actual attribute editor; no 6.5 API.
	 *
	 * @param string $html Complete saved markup.
	 * @return array|WP_Error Bounded byte-preserving tokens or refusal.
	 */
	private function inline_markup_tokens( $html ) {
		if ( strlen( $html ) > self::MAX_INLINE_ALT_BYTES || false !== strpos( $html, "\0" ) ) {
			return $this->inline_alt_error();
		}
		$tokens = array();
		$offset = 0;
		$length = strlen( $html );
		while ( $offset < $length ) {
			if ( count( $tokens ) >= 20000 ) {
				return $this->inline_alt_error();
			}
			$start = strpos( $html, '<', $offset );
			if ( false === $start ) {
				$tokens[] = array(
					'type' => 'text',
					'html' => substr( $html, $offset ),
				);
				break;
			}
			if ( $start > $offset ) {
				$tokens[] = array(
					'type' => 'text',
					'html' => substr( $html, $offset, $start - $offset ),
				);
			}
			if ( '<!--' === substr( $html, $start, 4 ) ) {
				$end = strpos( $html, '-->', $start + 4 );
				if ( false === $end ) {
					return $this->inline_alt_error();
				}
				// Core accepts several malformed comment endings that this strict
				// lexer must never swallow along with a following target IMG. Refuse
				// abrupt starts, an earlier --!> and nested openers instead of
				// misclassifying a hidden image as comment text or Media-only.
				$comment_body = substr( $html, $start + 4, $end - $start - 4 );
				if ( '>' === ( $html[ $start + 4 ] ?? '' ) || '->' === substr( $html, $start + 4, 2 ) || false !== strpos( $comment_body, '--!>' ) || false !== strpos( $comment_body, '<!--' ) ) {
					return $this->inline_alt_error();
				}
				$offset   = $end + 3;
				$tokens[] = array(
					'type' => 'comment',
					'html' => substr( $html, $start, $offset - $start ),
				);
				continue;
			}
			if ( ! preg_match( '/^<\/?[a-z]/i', substr( $html, $start, 3 ) ) ) {
				if ( in_array( substr( $html, $start, 2 ), array( '<!', '<?' ), true ) ) {
					return $this->inline_alt_error();
				}
				$tokens[] = array(
					'type' => 'text',
					'html' => '<',
				);
				$offset   = $start + 1;
				continue;
			}
			// Core starts quotes only in the value state after '='. Admission
			// must cover EVERY tag: a malformed non-target attribute must not
			// hide a later IMG or block delimiter and admit Media-only fallback.
			preg_match( '/\G<\/?[a-z][a-z0-9:-]*/i', $html, $tag, 0, $start );
			$end = $start + strlen( $tag[0] );
			while ( $end < $length ) {
				$space = strspn( $html, " \t\f\r\n", $end );
				$end  += $space;
				if ( '>' === ( $html[ $end ] ?? '' ) ) {
					break; }
				if ( '/>' === substr( $html, $end, 2 ) ) {
					++$end;
					break; }
				if ( 0 === $space || $end >= $length ) {
					return $this->inline_alt_error(); }
				// Same byte-span states as Core's parse_next_attribute(), with
				// conservative refusal of malformed name/unquoted-value bytes.
				$name_length = strcspn( $html, "=/> \t\f\r\n", $end );
				if ( 0 === $name_length || strpbrk( substr( $html, $end, $name_length ), "\"'<" . chr( 96 ) ) ) {
					return $this->inline_alt_error(); }
				$end        += $name_length;
				$value_start = $end + strspn( $html, " \t\f\r\n", $end );
				if ( '=' !== ( $html[ $value_start ] ?? '' ) ) {
					continue; }
				$end   = $value_start + 1;
				$end  += strspn( $html, " \t\f\r\n", $end );
				$quote = $html[ $end ] ?? '';
				if ( '"' === $quote || "'" === $quote ) {
					$close = strpos( $html, $quote, $end + 1 );
					if ( false === $close ) {
						return $this->inline_alt_error(); }
					$end = $close + 1;
				} else {
					$value_length = strcspn( $html, "> \t\f\r\n", $end );
					if ( 0 === $value_length || strpbrk( substr( $html, $end, $value_length ), "\"'=<" . chr( 96 ) ) ) {
						return $this->inline_alt_error(); }
					$end += $value_length;
				}
			}
			if ( $end >= $length ) {
				return $this->inline_alt_error();
			}
			$offset   = $end + 1;
			$tokens[] = array(
				'type' => 'tag',
				'html' => substr( $html, $start, $offset - $start ),
			);
		}
		return $tokens;
	}

	/**
	 * Refuse duplicate/malformed attributes and native texturize's raw-angle trap.
	 *
	 * @param string $html Complete image tag.
	 * @return bool Whether native editing can preserve its intended meaning.
	 */
	private function inline_image_attributes_supported( $html ) {
		if ( ! preg_match( '/^<img(?=[\s\/>])/i', $html, $tag ) ) {
			return false;
		}
		$offset = strlen( $tag[0] );
		$length = strlen( $html );
		$names  = array();
		while ( $offset < $length ) {
			while ( $offset < $length && false !== strpos( " \t\r\n\f", $html[ $offset ] ) ) {
				++$offset; }
			if ( '>' === substr( $html, $offset ) || '/>' === substr( $html, $offset ) ) {
				return true; }
			if ( count( $names ) >= 100 || ! preg_match( '/^([a-zA-Z_:][a-zA-Z0-9_.:-]*)/', substr( $html, $offset ), $attr ) ) {
				return false; }
			$name = strtolower( $attr[1] );
			if ( isset( $names[ $name ] ) ) {
				return false; }
			$names[ $name ] = true;
			$offset        += strlen( $attr[1] );
			while ( $offset < $length && false !== strpos( " \t\r\n\f", $html[ $offset ] ) ) {
				++$offset; }
			if ( '=' !== ( $html[ $offset ] ?? '' ) ) {
				continue; }
			++$offset;
			while ( $offset < $length && false !== strpos( " \t\r\n\f", $html[ $offset ] ) ) {
				++$offset; }
			$quote = $html[ $offset ] ?? '';
			if ( '"' === $quote || "'" === $quote ) {
				$end = strpos( $html, $quote, $offset + 1 );
				if ( false === $end || strpbrk( substr( $html, $offset + 1, $end - $offset - 1 ), '<>' ) ) {
					return false; }
				$offset = $end + 1;
				if ( ! in_array( $html[ $offset ] ?? '', array( ' ', "\t", "\r", "\n", "\f", '/', '>' ), true ) ) {
					return false; }
			} else {
				$start = $offset;
				while ( $offset < $length && false === strpos( " \t\r\n\f>", $html[ $offset ] ) ) {
					if ( false !== strpos( "\"'=<" . chr( 96 ), $html[ $offset ] ) ) {
						return false; }
					++$offset;
				}
				if ( $start === $offset ) {
					return false; }
			}
		}
		return false;
	}

	/**
	 * Put exact bytes back into a posts column and clear caches.
	 *
	 * @param int    $post_id Post.
	 * @param string $column  post_title, post_excerpt or post_content.
	 * @param string $value   Value.
	 */
	private function write_raw_column( $post_id, $column, $value ) {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( $column => $value ), array( 'ID' => (int) $post_id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $post_id );
		if ( function_exists( 'wc_delete_product_transients' ) && 'product' === get_post_type( $post_id ) ) {
			wc_delete_product_transients( $post_id );
		}
	}

	/**
	 * Put an exact meta value back, bypassing sanitize filters, and clear the cache.
	 *
	 * @param int    $object_id Post or attachment ID.
	 * @param string $key       Meta key.
	 * @param string $value     Value.
	 */
	private function write_raw_meta( $object_id, $key, $value ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact restore of one row; the cache is cleared below.
		$meta_id = $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $object_id, $key ) );
		if ( $meta_id ) {
			$wpdb->update( $wpdb->postmeta, array( 'meta_value' => maybe_serialize( $value ) ), array( 'meta_id' => (int) $meta_id ), array( '%s' ), array( '%d' ) );
		} else {
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => (int) $object_id,
					'meta_key'   => $key,
					'meta_value' => maybe_serialize( $value ),
				),
				array( '%d', '%s', '%s' )
			);
		}
		// phpcs:enable
		wp_cache_delete( (int) $object_id, 'post_meta' );
	}

	/**
	 * The object and meta key a meta field lives in.
	 *
	 * @param int   $post_id Post.
	 * @param array $record  Change.
	 * @return array [ object ID, meta key ]
	 */
	private function meta_target( $post_id, array $record ) {
		if ( isset( $record['storage_target'] ) ) {
			return $record['storage_target'];
		}
		switch ( $record['field'] ) {
			case 'alt':
				return array( (int) $record['target'], '_wp_attachment_image_alt' );
			case 'schema':
				return array( $post_id, '_beacon_schema' );
			case 'seo_title':
				return array( $post_id, beacon()->seo->meta_key( 'title' ) );
			default:
				return array( $post_id, beacon()->seo->meta_key( 'description' ) );
		}
	}

	/**
	 * The WooCommerce product for a post, or null.
	 *
	 * @param int $post_id Post.
	 * @return WC_Product|null
	 */
	private function product( $post_id ) {
		if ( 'product' !== get_post_type( $post_id ) || ! beacon_has_woocommerce() ) {
			return null;
		}
		$product = wc_get_product( $post_id );
		return $product ? $product : null;
	}

	/**
	 * Report an applied, undone or rejected change. Transient failures retry hourly.
	 *
	 * @param int   $post_id Post.
	 * @param array $record  Change.
	 * @return array The updated change.
	 */
	public function report( $post_id, array $record ) {
		// Bind both content requests to the journal-matching admission captured
		// here. A later rotation/reconnect must not re-admit these saved bytes.
		$admitted = beacon()->connection->admission();
		if ( empty( $record['connection_id'] ) || ( $admitted['record']['connection_id'] ?? '' ) !== $record['connection_id'] ) {
			beacon()->changes->dequeue_report( $post_id, $record['id'], $record['report_operation'] ?? 'legacy' );
			return $record;
		}
		if ( ! in_array( $record['status'], array( 'applied', 'undone', 'rejected' ), true ) ) {
			return $record;
		}
		if ( empty( $record['report_operation'] ) ) {
			$record['report_operation'] = wp_generate_uuid4();
			if ( ! beacon()->changes->put( $post_id, $record ) ) {
				return beacon()->changes->get( $post_id, $record['id'] ) ?? $record;
			}
		}
		// Queue before trying the network: missing consent or a rejected key can
		// be repaired later without losing the merchant's decision.
		if ( ! beacon()->changes->queue_report( $post_id, $record['id'], $record['report_operation'] ) ) {
			return $record;
		}
		if ( ! beacon()->connection->is_connected() || beacon()->connection->is_rejected() || ( 'rejected' !== $record['status'] && ! beacon()->connection->has_consent() ) ) {
			return $record;
		}
		$page_id = '' !== $record['page_id'] ? $record['page_id'] : beacon()->importer->page_id( $post_id );
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $page_id ) ) {
			$record['error'] = __( 'Beacon has not matched this page yet, so the change will be reported later.', 'mantar-beacon-answer-readiness' );
			beacon()->changes->put( $post_id, $record );
			beacon()->changes->queue_report( $post_id, $record['id'] );
			return $record;
		}
		if ( 'rejected' === $record['status'] ) {
			$response = beacon()->api->post( '/api/beacon/plugin/pages/' . rawurlencode( $page_id ) . '/drafts/' . rawurlencode( $record['draft_id'] ) . '/reject', array() );
			return $this->finish_report( $post_id, $record, $response );
		}

		$field    = beacon()->changes->beacon_field( $record );
		$previous = beacon()->changes->previous_value( $record );
		$written  = beacon()->changes->written_value( $record );
		if ( 'schema' === $record['field'] && isset( $record['schema_report_previous'], $record['schema_report_written'] ) ) {
			$previous = $record['schema_report_previous'];
			$written  = $record['schema_report_written'];
		}
		$ok = true;

		if ( 'applied' === $record['status'] && empty( $record['approve_sent'] ) && empty( $record['approve_conflict'] ) ) {
			$approve = beacon()->api->post(
				'/api/beacon/plugin/pages/' . rawurlencode( $page_id ) . '/approve',
				array(
					'field'         => $field,
					'previousValue' => $previous,
					'writtenValue'  => $written,
				),
				array(
					'content'  => true,
					'admitted' => $admitted,
				)
			);
			$ok      = ! is_wp_error( $approve );
			if ( $ok ) {
				$record['approve_sent'] = true;
			} elseif ( 'beacon_api_stage_not_applicable' === $approve->get_error_code() || (
				'beacon_api_schema_draft_requires_new_request' === $approve->get_error_code()
				&& 409 === (int) ( $approve->get_error_data()['status'] ?? 0 )
			) ) {
				// The local edit already happened. Record that fact via /writes,
				// without retrying a stage transition or claiming it succeeded.
				$record['approve_conflict'] = 'beacon_api_schema_draft_requires_new_request' === $approve->get_error_code()
					? __( 'This change was saved locally. Beacon could not approve the page because a structured-data draft needs a new request.', 'mantar-beacon-answer-readiness' )
					: $approve->get_error_message();
				$ok                         = true;
			} else {
				return $this->finish_report( $post_id, $record, $approve );
			}
		}

		if ( $ok ) {
			$undone = 'undone' === $record['status'];
			// "live" means a successful local read-back only. Beacon must check
			// the public page and its changed hash before attributing any lift.
			// Who applied or undid it, for Beacon's change log. Omitted when unknown.
			$actor = self::actor_name( $undone ? ( $record['undone_by'] ?? 0 ) : ( $record['applied_by'] ?? 0 ) );
			$write = beacon()->api->post(
				'/api/beacon/plugin/writes',
				array(
					'pageId'        => $page_id,
					'field'         => $field,
					'previousValue' => $undone ? $written : $previous,
					'writtenValue'  => $undone ? $previous : $written,
					'status'        => $undone ? 'reverted' : 'live',
					'liveAt'        => beacon_iso_time( $undone ? $record['undone_at'] : $record['live_at'] ),
				) + ( null === $actor ? array() : array( 'actorName' => $actor ) ),
				array(
					'content'  => true,
					'admitted' => $admitted,
				)
			);
			$ok    = ! is_wp_error( $write );
		}

		return $this->finish_report( $post_id, $record, $write );
	}

	/**
	 * Keep a failed report visible and retry only errors that can recover.
	 *
	 * @param int            $post_id Post.
	 * @param array          $record Change.
	 * @param array|WP_Error $response API result.
	 * @return array
	 */
	private function finish_report( $post_id, array $record, $response ) {
		$ok                       = ! is_wp_error( $response );
		$record['reported']       = $ok;
		$record['error']          = $ok ? ( isset( $record['approve_conflict'] ) ? $record['approve_conflict'] : '' ) : $response->get_error_message();
		$data                     = $ok ? array() : $response->get_error_data();
		$terminal                 = is_array( $data ) && isset( $data['status'] ) && in_array( (int) $data['status'], array( 400, 404, 409, 413 ), true );
		$record['report_blocked'] = $terminal;
		// Persist the receipt with the exact revision sent BEFORE acknowledging
		// its outbox row. A delayed Apply must not acknowledge a newer Undo, and
		// a failed receipt CAS must leave a durable retry even after HTTP success.
		if ( ! beacon()->changes->put( $post_id, $record ) ) {
			return beacon()->changes->get( $post_id, $record['id'] ) ?? $record;
		}
		if ( $ok || $terminal ) {
			beacon()->changes->dequeue_report( $post_id, $record['id'], $record['report_operation'] );
		} else {
			beacon()->changes->queue_report( $post_id, $record['id'], $record['report_operation'] );
		}
		return $record;
	}

	/**
	 * Retry queued reports (hourly).
	 */
	public function retry_reports() {
		$started = microtime( true );
		foreach ( array_slice( beacon()->changes->report_queue(), 0, 20 ) as $entry ) {
			if ( beacon()->connection->is_rejected() || beacon()->api->retry_after() > 0 || microtime( true ) - $started >= 20 ) {
				break;
			}
			list( $post_id, $change_id ) = $entry;
			$operation                   = $entry[2] ?? 'legacy';
			$record                      = beacon()->changes->get( $post_id, $change_id );
			if ( ! $record || ! empty( $record['reported'] ) || ! empty( $record['report_blocked'] ) || ( $record['report_operation'] ?? 'legacy' ) !== $operation ) {
				beacon()->changes->dequeue_report( $post_id, $change_id, $operation );
				continue;
			}
			$this->report( $post_id, $record );
		}
	}
}
