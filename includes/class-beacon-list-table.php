<?php
/**
 * A Beacon score column and a "Draft with Beacon" bulk action on the posts,
 * pages and products lists.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Score column and bulk action.
 */
class Beacon_List_Table {

	const COLUMN = 'beacon_score';
	const ACTION = 'beacon_draft';

	/**
	 * Register hooks. Post types exist only after init, so the per-type hooks wait for it.
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_type_hooks' ), 99 );
		add_action( 'admin_notices', array( $this, 'bulk_notice' ) );
	}

	/**
	 * Hook the column and bulk action into each supported list screen.
	 */
	public function register_type_hooks() {
		foreach ( beacon_post_types() as $type ) {
			add_filter( "manage_edit-{$type}_columns", array( $this, 'add_column' ) );
			add_action( "manage_{$type}_posts_custom_column", array( $this, 'render_column' ), 10, 2 );
			add_filter( "bulk_actions-edit-{$type}", array( $this, 'add_bulk_action' ) );
			add_filter( "handle_bulk_actions-edit-{$type}", array( $this, 'handle_bulk_action' ), 10, 3 );
		}
	}

	/**
	 * Add the column after the title.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		if ( ! current_user_can( Beacon_Admin_Home::capability() ) ) {
			return $columns;
		}
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( in_array( $key, array( 'title', 'name' ), true ) ) {
				$out[ self::COLUMN ] = __( 'Beacon', 'mantar-beacon-answer-readiness' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Beacon', 'mantar-beacon-answer-readiness' );
		}
		return $out;
	}

	/**
	 * Render a row's score, grade and pending changes.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post.
	 */
	public function render_column( $column, $post_id ) {
		if ( self::COLUMN !== $column ) {
			return;
		}
		if ( ! beacon()->connection->is_connected() ) {
			echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Not connected', 'mantar-beacon-answer-readiness' ) . '</span>';
			return;
		}
		if ( 'publish' !== get_post_status( $post_id ) ) {
			echo '<span class="beacon-column-meta">' . esc_html__( 'Not published', 'mantar-beacon-answer-readiness' ) . '</span>';
			return;
		}
		$page = beacon()->readiness->page( $post_id );
		if ( $page && null !== $page['score'] ) {
			echo '<span class="beacon-column-score"' . ( '' !== $page['reason'] ? ' title="' . esc_attr( $page['reason'] ) . '"' : '' ) . '>' . esc_html( (string) $page['score'] ) . '</span>';
			if ( '' !== $page['grade'] ) {
				echo ' <span class="beacon-grade">' . esc_html( $page['grade'] ) . '</span>';
			}
			if ( 'stale' === ( $page['availability'] ?? '' ) ) {
				echo '<span class="beacon-column-meta">' . esc_html__( 'Old score', 'mantar-beacon-answer-readiness' ) . '</span>';
			}
		} elseif ( $page && in_array( $page['availability'] ?? '', array( 'stale', 'unavailable' ), true ) ) {
			echo '<span class="beacon-column-meta">' . esc_html__( 'Scores unavailable', 'mantar-beacon-answer-readiness' ) . '</span>';
		} else {
			echo '<span class="beacon-column-meta">' . esc_html__( 'Not scanned', 'mantar-beacon-answer-readiness' ) . '</span>';
		}
		$received_at   = $page['fetchedAt'] ?? null;
		$received_time = is_int( $received_at ) && $received_at > 0 && $received_at <= time() ? beacon_format_time( $received_at ) : '';
		echo '<span class="beacon-column-meta">' . esc_html__( 'Last received:', 'mantar-beacon-answer-readiness' ) . ' ';
		if ( '' !== $received_time ) {
			echo '<time datetime="' . esc_attr( beacon_iso_time( $received_at ) ) . '">' . esc_html( $received_time ) . '</time>';
		} else {
			echo esc_html__( 'Unknown', 'mantar-beacon-answer-readiness' );
		}
		echo '</span>';
		$visibility = $page ? beacon()->lift->visibility_view( $page['mentions'] ) : null;
		if ( $visibility ) {
			echo '<span class="beacon-column-meta">' . esc_html( $visibility['label'] ) . '</span>';
			if ( $visibility['questions'] ) {
				echo '<details class="beacon-column-meta"><summary>' . esc_html__( 'Questions', 'mantar-beacon-answer-readiness' ) . '</summary><ul>';
				foreach ( $visibility['questions'] as $question ) {
					echo '<li>' . esc_html( $question ) . '</li>';
				}
				echo '</ul></details>';
			}
		}
		$pending = beacon()->changes->pending_count( $post_id );
		$result  = beacon()->changes->page_result( $post_id );
		if ( $result ) {
			$view = beacon()->lift->lift_view( $result['lift'] );
			echo '<span class="beacon-column-meta">' . esc_html__( 'Beacon measurement:', 'mantar-beacon-answer-readiness' ) . ' ' . esc_html( $view['label'] ) . '</span>';
			if ( '' !== $view['line'] ) {
				echo '<span class="beacon-column-meta">' . esc_html( $view['line'] ) . '</span>';
			}
		}
		if ( is_wp_error( $pending ) ) {
			echo '<span class="beacon-column-meta">' . esc_html__( 'Changes unavailable', 'mantar-beacon-answer-readiness' ) . '</span>';
		} elseif ( $pending > 0 ) {
			$link = get_edit_post_link( $post_id );
			/* translators: %s: number of changes. */
			$text = sprintf( _n( '%s change to review', '%s changes to review', $pending, 'mantar-beacon-answer-readiness' ), number_format_i18n( $pending ) );
			echo '<span class="beacon-column-meta">' . ( $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $text ) . '</a>' : esc_html( $text ) ) . '</span>';
		}
	}

	/**
	 * Offer the bulk action when page content may be sent.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public function add_bulk_action( $actions ) {
		if ( beacon()->connection->can_send_content() && current_user_can( 'edit_posts' ) ) {
			$actions[ self::ACTION ] = __( 'Draft with Beacon', 'mantar-beacon-answer-readiness' );
		}
		return $actions;
	}

	/**
	 * Handle the bulk action.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      Post IDs.
	 * @return string
	 */
	public function handle_bulk_action( $redirect, $action, $ids ) {
		if ( self::ACTION !== $action ) {
			return $redirect;
		}
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'bulk-posts' ) ) {
			return $redirect;
		}
		if ( count( (array) $ids ) > Beacon_Importer::MANUAL_MAX_IDS || strlen( maybe_serialize( $ids ) ) > 262144 ) {
			return add_query_arg( 'beacon_draft_error', '1', remove_query_arg( array( 'beacon_drafted', 'beacon_draft_local_queued' ), $redirect ) );
		}
		$allowed = array_values(
			array_filter(
				array_map( 'intval', (array) $ids ),
				static function ( $id ) {
					return current_user_can( 'edit_post', $id );
				}
			)
		);

		$redirect = remove_query_arg( array( 'beacon_drafted', 'beacon_draft_local_queued', 'beacon_draft_error' ), $redirect );
		$result   = $this->request_drafts( $allowed );
		if ( is_wp_error( $result ) ) {
			return add_query_arg( 'beacon_draft_error', '1', $redirect );
		}
		return add_query_arg( 'beacon_draft_local_queued', (string) $result['localQueued'], $redirect );
	}

	/**
	 * Queue selected eligible posts locally for bounded background sending.
	 *
	 * @param int[] $post_ids Post IDs the current user may edit.
	 * @return array|WP_Error Local durable receipt, distinct from server acceptance.
	 */
	public function request_drafts( array $post_ids ) {
		$admitted = beacon()->connection->admission();
		$result   = beacon()->importer->queue_manual( $post_ids, $admitted );
		if ( ! beacon()->connection->admission_is_current( $admitted ) ) {
			return new WP_Error( 'beacon_connection_changed', __( 'The Beacon connection changed. Refresh before retrying.', 'mantar-beacon-answer-readiness' ), array( 'status' => 409 ) );
		}
		return $result;
	}

	/**
	 * The result notice after a bulk action.
	 */
	public function bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only: a count in the redirect after the nonce-checked bulk action.
		if ( isset( $_GET['beacon_draft_error'] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Beacon could not be asked to draft these items. Check the connection in Settings → Beacon and try again.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
			return;
		}
		if ( ! isset( $_GET['beacon_draft_local_queued'] ) ) {
			return;
		}
		$count = absint( $_GET['beacon_draft_local_queued'] );
		// phpcs:enable
		if ( 0 === $count ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'No eligible published items were queued for this selection.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
			return;
		}
		/* translators: %s: number of items. */
		$message = sprintf( _n( '%s item was queued locally for background sending to Beacon. Refresh the editor to check progress.', '%s items were queued locally for background sending to Beacon. Refresh the editor to check progress.', $count, 'mantar-beacon-answer-readiness' ), number_format_i18n( $count ) );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
	}
}
