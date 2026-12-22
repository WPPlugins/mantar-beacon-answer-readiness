<?php
/**
 * REST routes for the editor panel (block editor sidebar and classic meta box).
 *
 * Every route needs a logged-in user who can edit that post. Routes that
 * change anything also need a nonce tied to the post, on top of WordPress's
 * own REST cookie nonce.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Editor REST routes.
 */
class Beacon_Rest {

	const NAMESPACE_V1 = 'beacon/v1';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/posts/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_panel' ),
				'permission_callback' => array( $this, 'can_read' ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/posts/(?P<id>\d+)/changes/(?P<change>[A-Za-z0-9_-]{1,64})/(?P<action>apply|reject|undo)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'act' ),
				'permission_callback' => array( $this, 'can_change' ),
				'args'                => array(
					'value' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/posts/(?P<id>\d+)/draft',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'request_draft' ),
				'permission_callback' => array( $this, 'can_change' ),
			)
		);
		$site_routes = array(
			'/site/robots' => 'robots',
			'/site/llms'   => 'llms',
			'/site/scan'   => 'scan',
		);
		foreach ( $site_routes as $path => $route ) {
			register_rest_route(
				self::NAMESPACE_V1,
				$path,
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $this, 'site_' . $route ),
						'permission_callback' => array( $this, 'can_manage_site' ),
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'site_' . $route ),
						'permission_callback' => array( $this, 'can_change_site' ),
					),
				)
			);
		}
	}

	/** Administrators may read site-wide controls. */
	public function can_manage_site() {
		return current_user_can( 'manage_options' ) ? true : new WP_Error( 'rest_forbidden', __( 'Only administrators can manage Beacon for this site.', 'mantar-beacon-answer-readiness' ), array( 'status' => 403 ) );
	}

	/** Site-wide writes require the administrator capability and a dedicated nonce. */
	public function can_change_site( WP_REST_Request $request ) {
		$allowed = $this->can_manage_site();
		if ( true !== $allowed ) {
			return $allowed;
		}
		$nonce = sanitize_text_field( wp_unslash( (string) $request->get_header( 'X-Beacon-Nonce' ) ) );
		return $nonce && wp_verify_nonce( $nonce, 'beacon_site_settings' ) ? true : new WP_Error( 'beacon_bad_nonce', __( 'This page has been open too long. Reload it and try again.', 'mantar-beacon-answer-readiness' ), array( 'status' => 403 ) );
	}

	/** Read or change crawler rules. */
	public function site_robots( WP_REST_Request $request ) {
		if ( WP_REST_Server::CREATABLE === $request->get_method() || 'POST' === $request->get_method() ) {
			$action = sanitize_key( (string) $request->get_param( 'action' ) );
			if ( 'undo' !== $action && ( '' !== $action || ! is_bool( $request->get_param( 'allowed' ) ) ) ) {
				return new WP_Error( 'beacon_invalid_setting', __( 'Choose a valid setting before saving.', 'mantar-beacon-answer-readiness' ), array( 'status' => 400 ) );
			}
			$result = 'undo' === $action
				? beacon()->robots->undo( sanitize_text_field( wp_unslash( (string) $request->get_param( 'journalId' ) ) ) )
				: beacon()->robots->set( (string) $request->get_param( 'token' ), rest_sanitize_boolean( $request->get_param( 'allowed' ) ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return rest_ensure_response( array( 'physical' => beacon()->robots->physical(), 'rules' => beacon()->robots->rules(), 'suggestedLines' => beacon()->robots->lines(), 'nonce' => wp_create_nonce( 'beacon_site_settings' ), 'journal' => Beacon_Site_Journal::latest( 'robots' ) ) );
	}

	/** Read or change Beacon's llms.txt ownership. */
	public function site_llms( WP_REST_Request $request ) {
		if ( 'POST' === $request->get_method() ) {
			$action = sanitize_key( (string) $request->get_param( 'action' ) );
			if ( 'undo' !== $action && ( '' !== $action || ! is_bool( $request->get_param( 'enabled' ) ) ) ) {
				return new WP_Error( 'beacon_invalid_setting', __( 'Choose a valid setting before saving.', 'mantar-beacon-answer-readiness' ), array( 'status' => 400 ) );
			}
			$result = 'undo' === $action
				? beacon()->llms->undo( sanitize_text_field( wp_unslash( (string) $request->get_param( 'journalId' ) ) ) )
				: beacon()->llms->set_enabled( rest_sanitize_boolean( $request->get_param( 'enabled' ) ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return rest_ensure_response( array( 'owner' => beacon()->llms->owner(), 'enabled' => beacon()->llms->enabled(), 'preview' => beacon()->llms->content(), 'nonce' => wp_create_nonce( 'beacon_site_settings' ), 'journal' => Beacon_Site_Journal::latest( 'llms' ) ) );
	}

	/** Read progress or advance one bounded import batch. */
	public function site_scan( WP_REST_Request $request ) {
		if ( 'POST' === $request->get_method() ) {
			beacon()->importer->run_batch();
		}
		return rest_ensure_response( array( 'progress' => beacon()->importer->state(), 'nonce' => wp_create_nonce( 'beacon_site_settings' ) ) );
	}

	/**
	 * Permission: logged in and can edit the post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function can_read( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_not_logged_in', __( 'You need to be logged in.', 'mantar-beacon-answer-readiness' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( 'edit_post', (int) $request['id'] ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You are not allowed to edit this page.', 'mantar-beacon-answer-readiness' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Permission: can read, plus a valid per-post nonce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function can_change( WP_REST_Request $request ) {
		$allowed = $this->can_read( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$nonce = (string) $request->get_header( 'X-Beacon-Nonce' );
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'beacon_change_' . (int) $request['id'] ) ) {
			return new WP_Error( 'beacon_bad_nonce', __( 'This page has been open too long. Reload it and try again.', 'mantar-beacon-answer-readiness' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * GET the panel for a post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_panel( WP_REST_Request $request ) {
		$allowed = $this->can_read( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$connection = beacon()->connection;
		$admitted   = beacon()->changes->read_admission();
		if ( is_wp_error( $admitted ) ) {
			return $this->read_postflight( $request, $admitted );
		}
		$post_id = (int) $request['id'];
		if ( ! beacon()->snapshot->is_eligible( $post_id ) ) {
			return new WP_Error( 'beacon_not_published', __( 'Beacon scores published pages. Publish this page to see its score and drafts.', 'mantar-beacon-answer-readiness' ), array( 'status' => 404 ) );
		}
		$records = beacon()->changes->read_checked( $post_id, $admitted );
		if ( is_wp_error( $records ) ) {
			return $this->read_postflight( $request, $admitted, $records );
		}

		$changes = array();
		foreach ( $records as $record ) {
			if ( 'superseded' === $record['status'] ) {
				continue;
			}
			// A display GET must not migrate or rewrite the durable undo journal.
			$status = beacon()->changes->display_status( $post_id, $record );
			if ( is_wp_error( $status ) ) {
				return $this->read_postflight( $request, $admitted, $status );
			}
			$record['status'] = $status;
			$changes[]        = $this->view_change( $post_id, $record );
		}
		// Waiting changes first, then applied, then the rest; newest first within each.
		$rank = array(
			'pending'  => 0,
			'stale'    => 1,
			'failed'   => 1,
			'applied'  => 2,
			'undone'   => 3,
			'rejected' => 4,
		);
		usort(
			$changes,
			static function ( $a, $b ) use ( $rank ) {
				$ra = isset( $rank[ $a['status'] ] ) ? $rank[ $a['status'] ] : 5;
				$rb = isset( $rank[ $b['status'] ] ) ? $rank[ $b['status'] ] : 5;
				return $ra === $rb ? $b['receivedAt'] <=> $a['receivedAt'] : $ra <=> $rb;
			}
		);

		$result = beacon()->changes->page_result_checked( $post_id, $admitted );
		if ( is_wp_error( $result ) ) {
			return $this->read_postflight( $request, $admitted, $result );
		}
		$response = array(
			'postId'          => $post_id,
			'postType'        => get_post_type( $post_id ),
			'connected'       => $connection->is_connected() && ! $connection->is_rejected(),
			'canSend'         => $connection->can_send_content(),
			'page'            => $connection->is_connected() ? beacon()->readiness->page( $post_id ) : null,
			'siteServices'    => $connection->is_connected() ? beacon()->readiness->service_rows() : array(),
			'siteChecks'      => $connection->is_connected() ? beacon()->readiness->site_failed_checks() : array(),
			'result'          => $result,
			'changes'         => $changes,
			'nonce'           => wp_create_nonce( 'beacon_change_' . $post_id ),
			'manualSelection' => beacon()->importer->manual_progress( $post_id ),
			'sheet'           => $this->sheet_context( $post_id ),
		);
		$checked  = $this->read_postflight( $request, $admitted );
		return is_wp_error( $checked ) ? $checked : rest_ensure_response( $response );
	}

	/**
	 * What the Apply sheet needs besides the changes: the page, who is applying
	 * and the contract text, from Beacon_Contract.
	 *
	 * @param int $post_id Post.
	 * @return array
	 */
	private function sheet_context( $post_id ) {
		$page = wp_strip_all_tags( get_the_title( $post_id ) );
		$page = '' === $page ? __( 'this page', 'mantar-beacon-answer-readiness' ) : $page;
		return array(
			'page'                => $page,
			'actor'               => (string) Beacon_Writer::actor_name( get_current_user_id() ),
			'today'               => wp_date( 'j M' ),
			'whatHappensHeading'  => Beacon_Contract::what_happens_heading(),
			'whatHappens'         => Beacon_Contract::what_happens( $page ),
			'whatHappensPhone'    => Beacon_Contract::what_happens_phone(),
			'neverChangesHeading' => Beacon_Contract::never_changes_heading(),
			'neverChanges'        => Beacon_Contract::never_changes(),
		);
	}

	/**
	 * Why Beacon holds a change back on this site, or ''.
	 *
	 * @param int   $post_id Post.
	 * @param array $record  Change.
	 * @return string
	 */
	private function held_back( $post_id, array $record ) {
		$seo   = beacon()->seo;
		$owned = $seo->field_owned_error( $record['field'] );
		if ( $owned ) {
			return Beacon_Contract::held_seo_plugin_owns_field( Beacon_Seo::NAMES[ $seo->active() ] );
		}
		if ( 'schema' === $record['field'] && Beacon_Writer::adds_own_schema( (string) $record['proposed'] ) ) {
			$owned = $seo->schema_owned_error();
			if ( $owned ) {
				return $owned->get_error_message();
			}
			$post = get_post( $post_id );
			if ( $post && beacon()->schema->page_has_faq( $post ) ) {
				$page = wp_strip_all_tags( get_the_title( $post_id ) );
				return Beacon_Contract::held_faq_already_on_page( '' === $page ? __( 'This page', 'mantar-beacon-answer-readiness' ) : $page );
			}
		}
		return '';
	}

	/**
	 * Where a change is written, for the Apply sheet, or ''.
	 *
	 * @param array $record Change.
	 * @return string
	 */
	private function destination( array $record ) {
		if ( in_array( $record['field'], array( 'seo_title', 'description' ), true ) ) {
			return beacon()->seo->destination( $record['field'] );
		}
		if ( 'alt' === $record['field'] ) {
			$file = get_attached_file( (int) $record['target'] );
			/* translators: %s: image file name. */
			return $file ? sprintf( __( 'Media Library Â· %s', 'mantar-beacon-answer-readiness' ), wp_basename( $file ) ) : __( 'Media Library', 'mantar-beacon-answer-readiness' );
		}
		return '';
	}

	/**
	 * Recheck access and generation after every private read, including errors.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param array|WP_Error  $admitted Captured read admission.
	 * @param WP_Error|null   $error Earlier read failure.
	 * @return true|WP_Error
	 */
	private function read_postflight( WP_REST_Request $request, $admitted, $error = null ) {
		$allowed = $this->can_read( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		if ( is_wp_error( $admitted ) ) {
			return $admitted;
		}
		$current = beacon()->changes->read_admission_current( $admitted );
		// A blog switch invalidates the namespace before checking a different
		// blog's same-numbered post. Never reinterpret it as missing permission.
		if ( get_current_blog_id() !== (int) $admitted['blog_id'] ) {
			return beacon()->changes->read_connection_changed();
		}
		$allowed = $this->can_read( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		return null === $error ? true : $error;
	}

	/**
	 * POST apply, reject or undo.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function act( WP_REST_Request $request ) {
		$post_id   = (int) $request['id'];
		$change_id = (string) $request['change'];
		switch ( $request['action'] ) {
			case 'apply':
				$value  = $request->get_param( 'value' );
				$result = beacon()->writer->apply( $post_id, $change_id, is_string( $value ) ? $value : null );
				break;
			case 'undo':
				$result = beacon()->writer->undo( $post_id, $change_id );
				break;
			default:
				$result = beacon()->writer->reject( $post_id, $change_id );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'change' => $result ) );
	}

	/**
	 * POST: ask Beacon to draft this post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function request_draft( WP_REST_Request $request ) {
		$allowed = $this->can_change( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$result = beacon()->list_table->request_drafts( array( (int) $request['id'] ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( $result );
	}

	/**
	 * A change as the editor shows it.
	 *
	 * @param int   $post_id Post.
	 * @param array $record  Change.
	 * @return array
	 */
	public function view_change( $post_id, array $record ) {
		$changes  = beacon()->changes;
		$live     = beacon()->writer->read( $post_id, $record );
		$written  = $changes->written_value( $record );
		$previous = $changes->previous_value( $record );
		$status   = $record['status'];
		$matches  = beacon()->writer->matches_written( $record, $live );
		$can_edit = beacon()->writer->can_edit( $post_id, $record );
		$fresh    = in_array( $status, array( 'pending', 'undone' ), true ) && $changes->is_fresh( $post_id, $record );
		$format   = 'body' === $record['field'] ? 'html' : ( 'schema' === $record['field'] ? 'json' : 'text' );
		$held     = in_array( $status, array( 'pending', 'undone' ), true ) ? $this->held_back( $post_id, $record ) : '';

		$current  = $live['value'];
		$proposed = $record['proposed'];
		if ( 'schema' === $record['field'] ) {
			// Select the actual authored types after an edited Apply, without
			// replacing the private map/hex bytes used by read-back and Undo.
			$authored = in_array( $status, array( 'applied', 'undone' ), true ) && isset( $record['schema_report_written'] ) ? $record['schema_report_written'] : $proposed;
			$types    = self::schema_types( $authored );
			$current  = self::pretty_piece( $current, $types );
			$proposed = self::pretty( json_decode( $proposed, true ) );
			$written  = self::pretty_piece( $written, $types );
			$previous = self::pretty_piece( $previous, $types );
		}

		$view                  = array(
			'id'          => $record['id'],
			'field'       => $record['field'],
			'fieldLabel'  => Beacon_Writer::label( $record['field'], get_post_type( $post_id ) ),
			'target'      => (int) $record['target'],
			'targetUrl'   => 'alt' === $record['field'] ? (string) wp_get_attachment_url( (int) $record['target'] ) : '',
			'format'      => $format,
			'status'      => $status,
			'current'     => $current,
			'proposed'    => $proposed,
			'previous'    => in_array( $status, array( 'applied', 'undone' ), true ) ? $previous : null,
			'written'     => in_array( $status, array( 'applied', 'undone' ), true ) ? $written : null,
			'reason'      => $record['reason'],
			'checks'      => $record['checks'],
			'edited'      => ! empty( $record['edited'] ),
			'dropped'     => isset( $record['dropped'] ) ? array_values( (array) $record['dropped'] ) : array(),
			'error'       => $record['error'],
			'receivedAt'  => (int) $record['received_at'],
			'appliedAt'   => $record['applied_at'] ? beacon_iso_time( $record['applied_at'] ) : null,
			'liveAt'      => $record['live_at'] ? beacon_iso_time( $record['live_at'] ) : null,
			'undoneAt'    => $record['undone_at'] ? beacon_iso_time( $record['undone_at'] ) : null,
			'reported'    => ! empty( $record['reported'] ),
			'destination' => $this->destination( $record ),
			'heldBack'    => $held,
			'canApply'    => $can_edit && $fresh && '' === $held,
			'canUndo'     => $can_edit && 'applied' === $status && $matches,
			'canReject'   => $can_edit && in_array( $status, array( 'pending', 'stale', 'undone', 'failed' ), true ),
			'liveCheck'   => null,
			'result'      => isset( $record['result'], $record['connection_id'] ) && beacon()->connection->connection_id() === $record['connection_id'] ? $record['result'] : null,
		);
		$view['reportBlocked'] = ! empty( $record['report_blocked'] );
		if ( 'applied' === $status ) {
			$view['liveCheck'] = array(
				'matches'   => $matches,
				'checkedAt' => beacon_iso_time(),
			);
			if ( null === beacon()->writer->written_exists( $record ) ) {
				$view['liveCheck']['reason'] = 'written_existence_unknown';
				// Display-only explanation: do not guess or migrate historical ledgers.
				$view['error'] = trim( $view['error'] . ' ' . __( 'This older metadata receipt did not record written field existence. Undo is unavailable because Beacon cannot safely distinguish a retained value from a later deletion. Edit this field directly in WordPress.', 'mantar-beacon-answer-readiness' ) );
			}
		}
		return $view;
	}

	/**
	 * Supported types in a single node, root graph or producer node array.
	 *
	 * @param string $json JSON.
	 * @return string[] Unique supported types in authored order.
	 */
	private static function schema_types( $json ) {
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$nodes = isset( $data['@graph'] ) ? $data['@graph'] : ( isset( $data['@type'] ) ? array( $data ) : $data );
		$types = array();
		foreach ( is_array( $nodes ) ? $nodes : array() as $node ) {
			$type = is_array( $node ) ? ( $node['@type'] ?? null ) : null;
			if ( is_string( $type ) && in_array( $type, Beacon_Schema::TYPES, true ) && ! in_array( $type, $types, true ) ) {
				$types[] = $type;
			}
		}
		return $types;
	}

	/**
	 * Pretty JSON for display.
	 *
	 * @param mixed $data Data.
	 * @return string
	 */
	private static function pretty( $data ) {
		return null === $data || '' === $data ? '' : (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Authored types from a private full-schema map, for display only.
	 * Single-node display stays compatible; multiple types form one graph.
	 * An absent side is empty, not a fabricated node or receipt.
	 *
	 * @param string $json Full stored value.
	 * @param array  $types Authored supported types.
	 * @return string
	 */
	private static function pretty_piece( $json, array $types ) {
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) || ! $types ) {
			return '';
		}
		$nodes = array();
		foreach ( $types as $type ) {
			if ( isset( $data[ $type ] ) ) {
				$nodes[] = $data[ $type ];
			}
		}
		if ( ! $nodes ) {
			return '';
		}
		return 1 === count( $types ) ? self::pretty( $nodes[0] ) : self::pretty(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => $nodes,
			)
		);
	}
}
