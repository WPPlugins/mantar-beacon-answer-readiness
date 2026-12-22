<?php
/**
 * The Beacon home screen (a top-level menu) and the dashboard widget.
 *
 * Both show Beacon's scan exactly as Beacon reports it: score, grade, the
 * groups, the failed checks with their fixes, and what to do next.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Home screen and dashboard widget.
 */
class Beacon_Admin_Home {

	const PAGE           = 'beacon';
	const PIPELINE_LIMIT = 100;
	const CURSOR_TTL     = 15 * MINUTE_IN_SECONDS;

	/**
	 * Current read's continuation; never a persisted/cache projection.
	 *
	 * @var array
	 */
	private $pipeline_window = array();

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'add_widget' ) );
		add_action( 'admin_post_beacon_refresh', array( $this, 'admin_post_refresh' ) );
		add_action( 'admin_post_beacon_import_start', array( $this, 'admin_post_import_start' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Who may see scores: anyone who edits content, by default.
	 *
	 * @return string
	 */
	public static function capability() {
		/**
		 * Filters the capability needed to see Beacon scores and the home screen.
		 *
		 * @param string $capability Capability. Default 'edit_posts'.
		 */
		return (string) apply_filters( 'beacon_view_capability', 'edit_posts' );
	}

	/**
	 * Add the top-level Beacon menu.
	 */
	public function add_menu() {
		add_menu_page(
			__( 'Beacon', 'mantar-beacon-answer-readiness' ),
			__( 'Beacon', 'mantar-beacon-answer-readiness' ),
			self::capability(),
			self::PAGE,
			array( $this, 'render_page' ),
			BEACON_PLUGIN_URL . 'assets/brand/beacon-aperture.svg',
			59
		);
	}

	/**
	 * Register the dashboard widget.
	 */
	public function add_widget() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		if ( ! beacon()->connection->is_connected() && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'beacon_dashboard', __( 'Beacon', 'mantar-beacon-answer-readiness' ), array( $this, 'render_widget' ) );
	}

	/**
	 * Admin styles on Beacon screens and the dashboard.
	 *
	 * @param string $hook_suffix Screen hook.
	 */
	public function enqueue( $hook_suffix ) {
		if ( 'settings_page_beacon-settings' === $hook_suffix && ! beacon()->connection->is_connected() ) {
			wp_enqueue_script( 'beacon-connect-steps', BEACON_PLUGIN_URL . 'assets/js/connect-steps.js', array( 'wp-i18n' ), BEACON_VERSION, true );
			wp_set_script_translations( 'beacon-connect-steps', 'mantar-beacon-answer-readiness' );
		}
		if ( in_array( $hook_suffix, array( 'toplevel_page_beacon', 'index.php', 'settings_page_beacon-settings', 'edit.php', 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_style( 'beacon-admin', BEACON_PLUGIN_URL . 'assets/css/admin.css', array(), BEACON_VERSION );
		}
	}

	/**
	 * Refresh from Beacon, after a nonce check.
	 *
	 * @param array $input Submitted fields.
	 * @return true|WP_Error
	 */
	public function handle_refresh( array $input ) {
		$nonce = isset( $input['_wpnonce'] ) ? sanitize_text_field( $input['_wpnonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, 'beacon_refresh' ) ) {
			return new WP_Error( 'beacon_bad_nonce', __( 'This form has expired. Reload the page and try again.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( ! current_user_can( self::capability() ) ) {
			return new WP_Error( 'beacon_forbidden', __( 'You are not allowed to do that.', 'mantar-beacon-answer-readiness' ) );
		}
		$site  = beacon()->readiness->site( true );
		$pages = beacon()->readiness->pages_state( true );
		if ( 'unavailable' === $site['status'] || ! empty( $site['stale'] ) ) {
			return new WP_Error( 'beacon_unreachable', isset( $site['error'] ) ? $site['error'] : __( 'Beacon could not be reached.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( 'fresh' !== $pages['status'] ) {
			return new WP_Error( 'stale' === $pages['status'] ? 'beacon_pages_stale' : 'beacon_pages_unavailable', 'stale' === $pages['status'] ? __( 'The site score updated, but page scores could not be refreshed. Showing older page scores.', 'mantar-beacon-answer-readiness' ) : __( 'The site score updated, but page scores are unavailable. Try again in a few minutes.', 'mantar-beacon-answer-readiness' ) );
		}
		return true;
	}

	/**
	 * Form handler: refresh.
	 */
	public function admin_post_refresh() {
		$result = $this->handle_refresh( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_refresh().
		if ( is_wp_error( $result ) ) {
			beacon_flash( 'error', $result->get_error_message() );
		} elseif ( ! beacon()->readiness->pages_state()['complete'] ) {
			beacon_flash( 'warning', __( 'Only part of the page results was refreshed. Other pages show older saved scores or are unavailable.', 'mantar-beacon-answer-readiness' ) );
		} else {
			beacon_flash( 'success', __( 'Updated from Beacon.', 'mantar-beacon-answer-readiness' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Form handler: send pages now.
	 */
	public function admin_post_import_start() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only administrators can send pages to Beacon.', 'mantar-beacon-answer-readiness' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'beacon_import_start' );
		if ( beacon()->importer->start() ) {
			beacon_flash( 'success', __( 'Sending published pages to Beacon in the background.', 'mantar-beacon-answer-readiness' ) );
		} else {
			beacon_flash( 'error', __( 'Pages cannot be sent until the site is connected and consent is given.', 'mantar-beacon-answer-readiness' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Render the home screen.
	 */
	public function render_page() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		echo '<div class="wrap beacon-home">';
		echo '<h1><img src="' . esc_url( BEACON_PLUGIN_URL . 'assets/brand/beacon-lockup.svg' ) . '" alt="' . esc_attr__( 'Mantar Beacon Answer Readiness', 'mantar-beacon-answer-readiness' ) . '" width="240" height="72" /></h1>';
		beacon_print_flash();

		if ( ! beacon()->connection->is_connected() ) {
			$this->render_not_connected();
			echo '</div>';
			return;
		}

		$site = beacon()->readiness->site();
		$this->render_status_notices( $site );
		$this->render_pages_notice( beacon()->readiness->pages_state() );

		if ( 'scanned' === $site['status'] ) {
			echo '<div class="beacon-home-grid">';
			echo '<div class="beacon-card beacon-card-score">';
			$this->render_score( $site );
			echo '</div>';
			echo '<div class="beacon-card beacon-card-next">';
			$this->render_next_actions( $site['nextActions'] );
			echo '</div>';
			echo '</div>';
			$this->render_groups( $site['groups'] );
			$this->render_failed_checks( $site );
		}

		$this->render_services( $site );
		$this->render_plan( $site['planLabel'] ?? '' );
		$this->render_pipeline();
		$this->render_toolbar();
		echo '</div>';
	}

	private function render_services( array $site ) {
		echo '<section class="beacon-card"><h2>' . esc_html__( 'AI services checking this site', 'mantar-beacon-answer-readiness' ) . '</h2><ul>';
		foreach ( beacon()->readiness->service_rows( $site ) as $row ) {
			echo '<li><strong>' . esc_html( $row['name'] ) . '</strong> ' . esc_html( $row['reading'] ) . '</li>';
		}
		echo '</ul></section>';
	}

	/**
	 * Point plan and billing management back to Beacon without gating locally.
	 */
	private function render_plan( $plan ) {
		$workspace = beacon()->connection->workspace();
		echo '<section class="beacon-card beacon-plan">';
		echo '<h2>' . esc_html__( 'Plan and billing', 'mantar-beacon-answer-readiness' ) . '</h2>';
		echo '<img src="' . esc_url( BEACON_PLUGIN_URL . 'assets/brand/mantar-logo.svg' ) . '" alt="' . esc_attr__( 'Mantar.ai', 'mantar-beacon-answer-readiness' ) . '" width="120" />';
		if ( '' !== $plan ) {
			echo '<p>' . esc_html( $plan ) . '</p>';
		}
		if ( '' !== $workspace ) {
			echo '<p><strong>' . esc_html( $workspace ) . '</strong></p>';
		}
		echo '<p>' . esc_html__( 'Plan and billing are managed in Beacon. This plugin does not lock local features by plan.', 'mantar-beacon-answer-readiness' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( 'https://prompeteer.ai/beacon' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Upgrade in Beacon', 'mantar-beacon-answer-readiness' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'mantar-beacon-answer-readiness' ) . '</span></a></p>';
		echo '</section>';
	}

	/**
	 * Render the dashboard widget.
	 */
	public function render_widget() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		echo '<div class="beacon-widget">';
		if ( ! beacon()->connection->is_connected() ) {
			$this->render_not_connected();
			echo '</div>';
			return;
		}
		$site = beacon()->readiness->site();
		$this->render_status_notices( $site );
		if ( 'scanned' === $site['status'] ) {
			$this->render_score( $site );
			if ( ! empty( $site['nextActions'] ) ) {
				$first = (string) $site['nextActions'][0];
				echo '<p class="beacon-widget-next"><strong>' . esc_html__( 'Do this next:', 'mantar-beacon-answer-readiness' ) . '</strong> ' . esc_html( $first ) . '</p>';
			}
		}
		echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Open Beacon', 'mantar-beacon-answer-readiness' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Not connected: point to settings.
	 */
	private function render_not_connected() {
		if ( current_user_can( 'manage_options' ) ) {
			echo '<p>' . esc_html__( 'This site is not connected to Beacon yet.', 'mantar-beacon-answer-readiness' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( beacon()->connect->settings_url() ) . '">' . esc_html__( 'Connect to Beacon', 'mantar-beacon-answer-readiness' ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'This site is not connected to Beacon yet. Ask an administrator to connect it.', 'mantar-beacon-answer-readiness' ) . '</p>';
		}
	}

	/**
	 * Honest status messages: not scanned, scanning, unreachable, old result.
	 *
	 * @param array $pages Page readiness state.
	 */
	private function render_pages_notice( array $pages ) {
		if ( 'stale' === $pages['status'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Page scores could not be refreshed. Showing older page scores; missing page results are unavailable.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
		} elseif ( 'fresh' !== $pages['status'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Page scores are unavailable. Try refreshing in a few minutes; this does not mean the pages have not been scanned.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
		} elseif ( ! $pages['complete'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Only part of the page results was refreshed. Other pages show older saved scores or are unavailable.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
		}
	}

	/**
	 * Render site-readiness notices without recalculating scores.
	 *
	 * @param array $site Site readiness state.
	 */
	private function render_status_notices( array $site ) {
		if ( 'not_scanned' === $site['status'] ) {
			echo '<div class="beacon-empty"><p><strong>' . esc_html__( 'Beacon has not scanned this site yet.', 'mantar-beacon-answer-readiness' ) . '</strong></p><p>' . esc_html__( 'Scans run in Beacon. The score, the checks and what to fix appear here after the first scan finishes.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
		} elseif ( 'scanning' === $site['status'] ) {
			echo '<div class="beacon-empty"><p><strong>' . esc_html__( 'Beacon is scanning this site.', 'mantar-beacon-answer-readiness' ) . '</strong></p><p>' . esc_html__( 'Results appear here when the scan finishes.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
		} elseif ( 'unavailable' === $site['status'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Beacon could not be reached, so there is no score to show right now. Try again in a few minutes.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
		}
		if ( ! empty( $site['stale'] ) ) {
			echo '<div class="notice notice-warning inline"><p>';
			printf(
				/* translators: %s: date and time the result was fetched. */
				esc_html__( 'Beacon could not be reached. This is the last result, from %s.', 'mantar-beacon-answer-readiness' ),
				esc_html( beacon_format_time( isset( $site['fetchedAt'] ) ? $site['fetchedAt'] : '' ) )
			);
			echo '</p></div>';
		}
		if ( beacon()->connection->is_rejected() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Beacon no longer accepts this site’s key. An administrator can reconnect in Settings → Beacon.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
		}
	}

	/**
	 * Score and grade.
	 *
	 * @param array $site Site readiness.
	 */
	private function render_score( array $site ) {
		echo '<div class="beacon-score">';
		echo '<span class="beacon-score-label">' . esc_html__( 'Beacon score', 'mantar-beacon-answer-readiness' ) . '</span> ';
		echo '<span class="beacon-score-value">' . esc_html( (string) $site['score'] ) . '</span>';
		if ( null !== $site['maxScore'] ) {
			echo '<span class="beacon-score-max"> / ' . esc_html( (string) $site['maxScore'] ) . '</span>';
		}
		if ( '' !== $site['grade'] ) {
			echo ' <span class="beacon-grade" aria-label="' . esc_attr__( 'Grade', 'mantar-beacon-answer-readiness' ) . '">' . esc_html( $site['grade'] ) . '</span>';
		}
		echo '</div>';
		if ( is_array( $site['checksSummary'] ) && null !== $site['checksSummary']['failed'] && null !== $site['checksSummary']['total'] ) {
			echo '<p class="beacon-score-summary">';
			printf(
				/* translators: 1: checks that need work, 2: total checks. */
				esc_html__( '%1$s of %2$s checks need work.', 'mantar-beacon-answer-readiness' ),
				esc_html( (string) $site['checksSummary']['failed'] ),
				esc_html( (string) $site['checksSummary']['total'] )
			);
			echo '</p>';
		}
		if ( '' !== $site['scannedAt'] ) {
			/* translators: %s: date and time of the scan. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Scanned %s', 'mantar-beacon-answer-readiness' ), beacon_format_time( $site['scannedAt'] ) ) ) . '</p>';
		}
	}

	/**
	 * "Do this next", in Beacon's order. Each action is the fix text of a failing check.
	 *
	 * @param array $actions Next actions (strings).
	 */
	private function render_next_actions( array $actions ) {
		echo '<h2>' . esc_html__( 'Do this next', 'mantar-beacon-answer-readiness' ) . '</h2>';
		if ( empty( $actions ) ) {
			echo '<p>' . esc_html__( 'Beacon has no next step for this site right now.', 'mantar-beacon-answer-readiness' ) . '</p>';
			return;
		}
		echo '<ol class="beacon-next">';
		foreach ( $actions as $action ) {
			echo '<li>' . esc_html( (string) $action ) . '</li>';
		}
		echo '</ol>';
	}

	/**
	 * The groups, with Beacon's per-group scores.
	 *
	 * @param array $groups Groups.
	 */
	private function render_groups( array $groups ) {
		if ( empty( $groups ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Score by area', 'mantar-beacon-answer-readiness' ) . '</h2>';
		echo '<table class="widefat striped beacon-groups"><thead><tr><th scope="col">' . esc_html__( 'Area', 'mantar-beacon-answer-readiness' ) . '</th><th scope="col">' . esc_html__( 'Score', 'mantar-beacon-answer-readiness' ) . '</th></tr></thead><tbody>';
		foreach ( $groups as $group ) {
			$value = null === $group['score'] ? '—' : (string) $group['score'];
			if ( null !== $group['score'] && null !== $group['maxScore'] ) {
				$value .= ' / ' . $group['maxScore'];
			}
			echo '<tr><td>' . esc_html( $group['label'] ) . '</td><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Failed and warning checks with their fixes, grouped by area.
	 *
	 * @param array $site Site readiness.
	 */
	private function render_failed_checks( array $site ) {
		$labels = array();
		foreach ( $site['groups'] as $group ) {
			$labels[ $group['id'] ] = $group['label'];
		}
		$failed = array_filter(
			$site['checks'],
			static function ( $check ) {
				return in_array( $check['status'], array( 'fail', 'warn' ), true );
			}
		);
		echo '<h2>' . esc_html__( 'Checks that need work', 'mantar-beacon-answer-readiness' ) . '</h2>';
		if ( empty( $failed ) ) {
			echo '<p>' . esc_html__( 'Every check Beacon ran passed.', 'mantar-beacon-answer-readiness' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped beacon-checks"><thead><tr><th scope="col">' . esc_html__( 'Check', 'mantar-beacon-answer-readiness' ) . '</th><th scope="col">' . esc_html__( 'Area', 'mantar-beacon-answer-readiness' ) . '</th><th scope="col">' . esc_html__( 'How to fix it', 'mantar-beacon-answer-readiness' ) . '</th></tr></thead><tbody>';
		foreach ( $failed as $check ) {
			$area = isset( $labels[ $check['groupId'] ] ) ? $labels[ $check['groupId'] ] : '';
			echo '<tr><td><strong>' . esc_html( $check['label'] ) . '</strong>';
			if ( 'warn' === $check['status'] ) {
				echo ' <span class="beacon-tag">' . esc_html__( 'Warning', 'mantar-beacon-answer-readiness' ) . '</span>';
			}
			if ( null !== $check['pagesAffected'] ) {
				/* translators: %s: number of pages. */
				echo '<br /><span class="description">' . esc_html( sprintf( _n( '%s page', '%s pages', (int) $check['pagesAffected'], 'mantar-beacon-answer-readiness' ), (string) $check['pagesAffected'] ) ) . '</span>';
			}
			echo '</td><td>' . esc_html( $area ) . '</td><td>' . esc_html( $check['fix'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Pages with drafts waiting, like Beacon's Page drafts board: to review,
	 * applied and out of date, each linking to the editor panel.
	 */
	private function render_pipeline() {
		$rows = $this->pages_with_changes();
		echo '<h2>' . esc_html__( 'Changes to review', 'mantar-beacon-answer-readiness' ) . '</h2>';
		if ( is_wp_error( $rows ) ) {
			echo '<p class="notice notice-error inline">' . esc_html__( 'Beacon change history is unavailable. Retry to read the verified history.', 'mantar-beacon-answer-readiness' ) . '</p>';
			return;
		}
		if ( empty( $rows ) ) {
			if ( ! empty( $this->pipeline_window['continuation'] ) && empty( $this->pipeline_window['next'] ) ) {
				echo '<p>' . esc_html__( 'No accessible changes were found in this window. Earlier windows may still contain changes.', 'mantar-beacon-answer-readiness' ) . '</p>';
			} elseif ( empty( $this->pipeline_window['next'] ) ) {
				echo '<p>' . esc_html__( 'No changes are waiting for review.', 'mantar-beacon-answer-readiness' ) . ' ' . esc_html__( 'Beacon’s drafts appear here and in the editor. Nothing changes on your site until someone approves them.', 'mantar-beacon-answer-readiness' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'No accessible changes were found in this window. More published pages remain to be checked.', 'mantar-beacon-answer-readiness' ) . '</p>';
			}
			$this->render_pipeline_window();
			return;
		}
		echo '<table class="widefat striped beacon-pipeline-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Page', 'mantar-beacon-answer-readiness' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'To review', 'mantar-beacon-answer-readiness' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Applied', 'mantar-beacon-answer-readiness' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Out of date', 'mantar-beacon-answer-readiness' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td><a href="' . esc_url( $row['edit'] ) . '"><strong>' . esc_html( $row['title'] ) . '</strong></a> <span class="description">' . esc_html( $row['type'] ) . '</span></td>';
			echo '<td data-colname="' . esc_attr__( 'To review', 'mantar-beacon-answer-readiness' ) . '">' . esc_html( (string) $row['pending'] ) . '</td>';
			echo '<td data-colname="' . esc_attr__( 'Applied', 'mantar-beacon-answer-readiness' ) . '">' . esc_html( (string) $row['applied'] ) . '</td>';
			echo '<td data-colname="' . esc_attr__( 'Out of date', 'mantar-beacon-answer-readiness' ) . '">' . esc_html( (string) $row['stale'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$this->render_pipeline_window();
	}

	/** Explain the actual order/window, without claiming a global modified order. */
	private function render_pipeline_window() {
		echo '<p class="description">' . esc_html__( 'Published-page window, newest post IDs first. Counts apply only to the pages shown.', 'mantar-beacon-answer-readiness' ) . '</p>';
		if ( ! empty( $this->pipeline_window['next'] ) ) {
			$url = add_query_arg(
				array(
					'page'          => self::PAGE,
					'beacon_cursor' => $this->pipeline_window['next'],
				),
				admin_url( 'admin.php' )
			);
			echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Continue to older pages', 'mantar-beacon-answer-readiness' ) . '</a></p>';
		}
	}

	/**
	 * Bind continuation to current effective access, not merely a numeric user ID.
	 *
	 * @return string Capability fingerprint, never a private capability projection.
	 */
	private function pipeline_access() {
		$caps = wp_get_current_user()->allcaps;
		ksort( $caps, SORT_STRING );
		return hash( 'sha256', wp_json_encode( $caps ) );
	}

	/**
	 * Encode a bounded authenticated read cursor; repeated reads need no journal.
	 *
	 * @param array $position Captured context and descending keyset position.
	 * @return string Signed base64url payload.
	 */
	private function pipeline_cursor( array $position ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data-only base64url cursor; HMAC binds context, no executable content.
		$encoded = rtrim( strtr( base64_encode( wp_json_encode( $position ) ), '+/', '-_' ), '=' );
		return $encoded . '.' . hash_hmac( 'sha256', $encoded, wp_salt( 'nonce' ) );
	}

	/**
	 * Validate before any candidate/history read. No truncation or inferred context.
	 *
	 * @param mixed $cursor Submitted cursor.
	 * @param array $context Captured blog/user/access/generation/filter context.
	 * @return array|WP_Error Exact admitted position or unavailable.
	 */
	private function pipeline_position( $cursor, array $context ) {
		if ( ! is_string( $cursor ) || strlen( $cursor ) > 2048 || ! preg_match( '/^([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D', $cursor, $parts ) || ! hash_equals( hash_hmac( 'sha256', $parts[1], wp_salt( 'nonce' ) ), $parts[2] ) ) {
			return beacon()->changes->read_unavailable();
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode the verified bounded data-only cursor; never eval or include.
		$decoded  = base64_decode( strtr( $parts[1], '-_', '+/' ), true );
		$position = is_string( $decoded ) && strlen( $decoded ) <= 1500 ? json_decode( $decoded, true ) : null;
		if ( ! is_array( $position ) || array_keys( $position ) !== array_merge( array_keys( $context ), array( 'ceiling', 'after', 'expires' ) ) ) {
			return beacon()->changes->read_unavailable();
		}
		foreach ( $context as $key => $value ) {
			if ( $position[ $key ] !== $value ) {
				return beacon()->changes->read_unavailable();
			}
		}
		if ( ! is_int( $position['ceiling'] ) || ! is_int( $position['after'] ) || ! is_int( $position['expires'] ) || $position['after'] < 1 || $position['after'] > $position['ceiling'] || $position['expires'] <= time() || $position['expires'] > time() + self::CURSOR_TTL ) {
			return beacon()->changes->read_unavailable();
		}
		return $position;
	}

	/**
	 * Published pages the current user can edit that have changes waiting or out of date.
	 *
	 * @return array[]
	 */
	private function pages_with_changes() {
		global $wpdb;
		$this->pipeline_window = array();
		$admitted              = beacon()->changes->read_admission();
		if ( is_wp_error( $admitted ) ) {
			return $admitted;
		}
		$user_id = get_current_user_id();
		$types   = beacon_post_types();
		sort( $types, SORT_STRING );
		$context  = array(
			'version'    => 1,
			'blog'       => (int) $admitted['blog_id'],
			'user'       => $user_id,
			'access'     => $this->pipeline_access(),
			'generation' => $admitted['generation'],
			'connection' => hash( 'sha256', (string) $admitted['raw'] ),
			'types'      => $types,
		);
		$position = array_merge(
			$context,
			array(
				'ceiling' => 0,
				'after'   => 0,
				'expires' => time() + self::CURSOR_TTL,
			)
		);
		// Read-only navigation needs no nonce; authenticate every cursor byte and
		// recheck current permissions after the final connection SELECT below.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only signed pagination; no mutation, per-user capability checks remain mandatory.
		$input = wp_unslash( $_GET );
		if ( array_key_exists( 'beacon_cursor', $input ) ) {
			$position = $this->pipeline_position( $input['beacon_cursor'], $context );
			if ( is_wp_error( $position ) ) {
				return $position;
			}
		}
		$ids = array();
		if ( $types ) {
			if ( 0 === $position['after'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded fresh custom history index; cached results would conceal failures or stale generation state.
				$ceiling = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(p.ID),0) FROM %i p WHERE p.post_status = 'publish' AND FIND_IN_SET(p.post_type,%s) > 0 AND EXISTS (SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = %s)", $wpdb->posts, implode( ',', $types ), $wpdb->postmeta, Beacon_Changes::META ) );
				if ( '' !== $wpdb->last_error || ! is_string( $ceiling ) || ! preg_match( '/^(0|[1-9][0-9]*)$/D', $ceiling ) || (string) (int) $ceiling !== $ceiling ) {
					return beacon()->changes->read_unavailable();
				}
				$position['ceiling'] = (int) $ceiling;
			}
			$limit = self::PIPELINE_LIMIT + 1;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded keyset read; final admission rechecks current database state, not cached history.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p WHERE p.post_status = 'publish' AND FIND_IN_SET(p.post_type,%s) > 0 AND EXISTS (SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = %s) AND p.ID <= %d AND (%d = 0 OR p.ID < %d) ORDER BY p.ID DESC LIMIT %d", $wpdb->posts, implode( ',', $types ), $wpdb->postmeta, Beacon_Changes::META, $position['ceiling'], $position['after'], $position['after'], $limit ) );
			if ( '' !== $wpdb->last_error || ! is_array( $ids ) || count( $ids ) > $limit ) {
				return beacon()->changes->read_unavailable();
			}
		}
		$previous = null;
		foreach ( $ids as $id ) {
			if ( ! is_string( $id ) || ! preg_match( '/^[1-9][0-9]*$/D', $id ) || (string) (int) $id !== $id || (int) $id > $position['ceiling'] || ( $position['after'] && (int) $id >= $position['after'] ) || ( null !== $previous && (int) $id >= $previous ) ) {
				return beacon()->changes->read_unavailable();
			}
			$previous = (int) $id;
		}
		$more = count( $ids ) > self::PIPELINE_LIMIT;
		$ids  = array_slice( $ids, 0, self::PIPELINE_LIMIT );
		$rows = array();
		foreach ( $ids as $id ) {
			$id                = (int) $id;
			$position['after'] = $id; // Advance past EVERY examined marker, including denied/terminal rows.
			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$counts  = array(
				'pending' => 0,
				'applied' => 0,
				'stale'   => 0,
			);
			$changes = beacon()->changes->read_checked( $id, $admitted );
			if ( is_wp_error( $changes ) ) {
				return $changes;
			}
			foreach ( $changes as $change ) {
				$status = beacon()->changes->display_status( $id, $change );
				if ( is_wp_error( $status ) ) {
					return $status;
				}
				if ( isset( $counts[ $status ] ) ) {
					++$counts[ $status ];
				}
			}
			if ( 0 === $counts['pending'] && 0 === $counts['stale'] ) {
				continue;
			}
			$type   = get_post_type_object( get_post_type( $id ) );
			$rows[] = array_merge(
				$counts,
				array(
					'id'    => $id,
					'title' => get_the_title( $id ),
					'type'  => $type ? $type->labels->singular_name : '',
					'edit'  => (string) get_edit_post_link( $id, 'raw' ),
				)
			);
		}
		$current = beacon()->changes->read_admission_current( $admitted );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( get_current_user_id() !== $user_id || ! current_user_can( self::capability() ) || ! current_user_can( 'edit_posts' ) || $context['access'] !== $this->pipeline_access() ) {
			return beacon()->changes->read_unavailable();
		}
		foreach ( $rows as $row ) {
			if ( ! current_user_can( 'edit_post', $row['id'] ) ) {
				return beacon()->changes->read_unavailable();
			}
		}
		if ( get_current_blog_id() !== (int) $admitted['blog_id'] ) {
			return beacon()->changes->read_connection_changed();
		}
		$this->pipeline_window = array(
			'next'         => $more ? $this->pipeline_cursor( $position ) : '',
			'continuation' => array_key_exists( 'beacon_cursor', $input ),
		);
		return $rows;
	}

	/**
	 * Refresh, send pages and import status.
	 */
	private function render_toolbar() {
		echo '<div class="beacon-toolbar">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="beacon_refresh" />';
		wp_nonce_field( 'beacon_refresh' );
		submit_button( __( 'Refresh from Beacon', 'mantar-beacon-answer-readiness' ), 'secondary', 'submit', false, array( 'id' => 'beacon-refresh-submit' ) );
		echo '</form>';
		if ( current_user_can( 'manage_options' ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="beacon_import_start" />';
			wp_nonce_field( 'beacon_import_start' );
			submit_button( __( 'Send pages now', 'mantar-beacon-answer-readiness' ), 'secondary', 'submit', false, array( 'id' => 'beacon-import-submit' ) );
			echo '</form>';
		}
		// A stalled import restarts here instead of waiting for hourly maintenance.
		beacon()->importer->watchdog();
		echo '<p class="description">' . esc_html( beacon()->importer->describe_state( beacon()->importer->state() ) ) . '</p>';
		echo '</div>';
	}
}
