<?php
/**
 * Connect flow and the Settings → Beacon screen.
 *
 * Linking happens in Beacon: a workspace member creates a connection there and
 * copies its key. Here the administrator pastes the key and consents to sending
 * published content. The plugin asks Beacon which workspace domain the key
 * belongs to and only stores it when that domain is this site's domain.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connect flow and settings screen.
 */
class Beacon_Connect {

	const PAGE        = 'beacon-settings';
	const KEY_PATTERN = '/^bpk_([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})_([A-Za-z0-9_-]{43})$/';
	const TERMS_URL   = 'https://prompeteer.ai/terms';
	const PRIVACY_URL = 'https://prompeteer.ai/privacy';
	const BEACON_URL  = 'https://prompeteer.ai/beacon?view=plugins';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_beacon_connect', array( $this, 'admin_post_connect' ) );
		add_action( 'admin_post_beacon_disconnect', array( $this, 'admin_post_disconnect' ) );
		add_action( 'admin_post_beacon_rotate', array( $this, 'admin_post_rotate' ) );
		add_action( 'admin_post_beacon_consent', array( $this, 'admin_post_consent' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BEACON_PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Add Settings → Beacon.
	 */
	public function add_menu() {
		add_options_page(
			__( 'Beacon settings', 'mantar-beacon-answer-readiness' ),
			__( 'Beacon', 'mantar-beacon-answer-readiness' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * A Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		$links[] = sprintf( '<a href="%s">%s</a>', esc_url( $this->settings_url() ), esc_html__( 'Settings', 'mantar-beacon-answer-readiness' ) );
		return $links;
	}

	/**
	 * The settings screen URL.
	 *
	 * @return string
	 */
	public function settings_url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/**
	 * Connect this site with a key.
	 *
	 * @param string $key     Connection key from Beacon.
	 * @param bool   $consent Whether the admin consented to sending published content.
	 * @return array|WP_Error Connection summary.
	 */
	public function connect( $key, $consent ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'beacon_forbidden', __( 'Only administrators can connect this site to Beacon.', 'mantar-beacon-answer-readiness' ) );
		}
		if ( ! $consent ) {
			return new WP_Error( 'beacon_consent_required', __( 'Tick the consent box to let Beacon read this site’s published content. Beacon cannot score or improve pages without it.', 'mantar-beacon-answer-readiness' ) );
		}
		$key = trim( (string) $key );
		if ( ! preg_match( self::KEY_PATTERN, $key, $parts ) ) {
			return new WP_Error( 'beacon_invalid_key', __( 'That does not look like a Beacon connection key. It starts with bpk_ and is about 85 characters long.', 'mantar-beacon-answer-readiness' ) );
		}
		$key_connection_id = $parts[1];
		$admitted          = beacon()->connection->admission();

		$response = beacon()->api->post(
			'/api/beacon/plugin/connect',
			$this->handshake_body(),
			array(
				'key'      => $key,
				'admitted' => $admitted,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$verified = $this->verify_handshake( $response, $key_connection_id );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$saved = beacon()->connection->save(
			array(
				'key'            => $key,
				'webhook_secret' => $verified['webhook_secret'],
				'push_enabled'   => $verified['push_enabled'],
				'connection_id'  => $verified['connection_id'],
				'domain'         => $verified['domain'],
				'workspace'      => $verified['workspace'],
				'connected_by'   => get_current_user_id(),
			),
			$admitted,
			static function () use ( $verified ) {
				$cancelled = beacon()->importer->cancel_manual();
				if ( is_wp_error( $cancelled ) ) {
					return $cancelled;
				}
				$consented = beacon()->connection->give_consent( get_current_user_id() );
				if ( is_wp_error( $consented ) ) {
					return $consented;
				}
				delete_transient( 'beacon_api_retry_after' );
				foreach ( array( Beacon_Api_Client::RETRY_OPTION, Beacon_Push::LAST_OPTION, '_transient_beacon_api_retry_after', '_transient_timeout_beacon_api_retry_after' ) as $name ) {
					if ( ! beacon()->local_store->delete_option_verified( $name ) ) {
						return new WP_Error( 'beacon_connection_storage_failed', __( 'Previous Beacon connection state could not be cleared safely.', 'mantar-beacon-answer-readiness' ) );
					}
				}
				$flushed = beacon()->readiness->flush( beacon()->connection->admission() );
				if ( is_wp_error( $flushed ) ) {
					return $flushed;
				}
				$started = 'inactive' === $verified['plan'] ? beacon()->importer->hold_for_plan() : beacon()->importer->start();
				if ( ! $started ) {
					return new WP_Error( 'beacon_import_storage_failed', __( 'The initial page import could not be saved. Reconnect to retry safely.', 'mantar-beacon-answer-readiness' ) );
				}
				beacon()->importer->schedule_maintenance();
				return true;
			}
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return $verified;
	}

	/**
	 * What the site tells Beacon when connecting. No page content.
	 *
	 * @return array
	 */
	private function handshake_body() {
		return array(
			'platform'         => 'wordpress',
			'domain'           => beacon_site_host(),
			'siteUrl'          => home_url( '/' ),
			'pushUrl'          => rest_url( 'beacon/v1/push' ),
			'pluginVersion'    => BEACON_VERSION,
			'wordpressVersion' => get_bloginfo( 'version' ),
			'woocommerce'      => beacon_has_woocommerce(),
			'multisite'        => is_multisite(),
		);
	}

	/**
	 * Check Beacon's handshake response: same connection as the key, same domain as this site.
	 *
	 * @param array  $response          Decoded response.
	 * @param string $key_connection_id Connection ID embedded in the key.
	 * @return array|WP_Error
	 */
	private function verify_handshake( array $response, $key_connection_id ) {
		$connection = isset( $response['connection'] ) && is_array( $response['connection'] ) ? $response['connection'] : array();
		$id         = isset( $connection['id'] ) ? (string) $connection['id'] : '';
		if ( ! hash_equals( $key_connection_id, $id ) ) {
			return new WP_Error( 'beacon_connection_mismatch', __( 'Beacon answered for a different connection than this key. Nothing was saved.', 'mantar-beacon-answer-readiness' ) );
		}

		$domain = isset( $connection['domain'] ) ? beacon_normalize_host( $connection['domain'] ) : '';
		$site   = beacon_site_host();
		if ( '' === $domain || $domain !== $site ) {
			return new WP_Error(
				'beacon_domain_mismatch',
				sprintf(
					/* translators: 1: domain of the Beacon workspace, 2: this site's domain. */
					__( 'This key belongs to %1$s in Beacon, but this site is %2$s. Create a key for %2$s in Beacon, or change the website in Beacon’s brand setup.', 'mantar-beacon-answer-readiness' ),
					'' === $domain ? __( 'another website', 'mantar-beacon-answer-readiness' ) : $domain,
					$site
				)
			);
		}

		return array(
			'connection_id'  => $id,
			'domain'         => $domain,
			'workspace'      => isset( $connection['workspaceName'] ) ? sanitize_text_field( $connection['workspaceName'] ) : '',
			'webhook_secret' => isset( $response['webhookSecret'] ) && is_string( $response['webhookSecret'] ) ? trim( $response['webhookSecret'] ) : '',
			'push_enabled'   => isset( $connection['pushEnabled'] ) && true === $connection['pushEnabled'],
			// Beacon reports the workspace's plan; a server that sends none predates the check and serves the site.
			'plan'           => isset( $response['plan'] ) && 'inactive' === $response['plan'] ? 'inactive' : 'active',
		);
	}

	/**
	 * Get a new key from Beacon, authorised by the current key.
	 *
	 * @return array|WP_Error
	 */
	public function rotate() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'beacon_forbidden', __( 'Only administrators can rotate the Beacon key.', 'mantar-beacon-answer-readiness' ) );
		}
		$admitted = beacon()->connection->request_context();
		if ( is_wp_error( $admitted ) ) {
			return $admitted;
		}
		$response = beacon()->api->post( '/api/beacon/plugin/connection/rotate', array( 'platform' => 'wordpress' ), array( 'admitted' => $admitted ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$connection = isset( $response['connection'] ) && is_array( $response['connection'] ) ? $response['connection'] : array();
		$new_key    = isset( $connection['key'] ) && is_string( $connection['key'] ) ? trim( $connection['key'] ) : '';
		if ( ! preg_match( self::KEY_PATTERN, $new_key, $parts ) || ! hash_equals( (string) $admitted['record']['connection_id'], $parts[1] ) ) {
			return new WP_Error( 'beacon_rotate_failed', __( 'Beacon did not return a usable new key, so the locally stored key was not updated. Remote rotation could not be confirmed. Create a new connection key in Beacon and reconnect this site.', 'mantar-beacon-answer-readiness' ) );
		}
		$data = array(
			'key'        => $new_key,
			'rotated_at' => time(),
		);
		if ( ! empty( $response['webhookSecret'] ) && is_string( $response['webhookSecret'] ) ) {
			$data['webhook_secret'] = trim( $response['webhookSecret'] );
		}
		$saved = beacon()->connection->save(
			$data,
			$admitted,
			static function () {
				return beacon()->importer->cancel_manual();
			}
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return array( 'masked_key' => 'bpk_…' . substr( $new_key, -4 ) );
	}

	/**
	 * Disconnect: tell Beacon (best effort), then forget the key, consent, caches and queued work.
	 *
	 * @return true|WP_Error
	 */
	public function disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'beacon_forbidden', __( 'Only administrators can disconnect Beacon.', 'mantar-beacon-answer-readiness' ) );
		}
		$admitted = beacon()->connection->admission();
		beacon()->connection->revoke_remote( $admitted ); // Best effort; never re-admit after IO.
		return beacon()->connection->clear(
			$admitted,
			static function () use ( $admitted ) {
				$flushed = beacon()->readiness->flush( $admitted );
				if ( is_wp_error( $flushed ) ) {
					return $flushed;
				}
				$reset = beacon()->importer->reset_state();
				if ( is_wp_error( $reset ) ) {
					return $reset;
				}
				$unscheduled = beacon()->importer->unschedule_all();
				if ( is_wp_error( $unscheduled ) ) {
					return $unscheduled;
				}
				foreach ( array( Beacon_Importer::MANUAL_OPTION, Beacon_Importer::UNPUBLISH_OPTION, Beacon_Changes::QUEUE_OPTION, Beacon_Push::LAST_OPTION ) as $name ) {
					if ( ! beacon()->local_store->delete_option_verified( $name ) ) {
						return new WP_Error( 'beacon_connection_storage_failed', __( 'Beacon queued work could not be cleared safely. The local disconnect was not committed.', 'mantar-beacon-answer-readiness' ) );
					}
				}
				return true;
			}
		);
	}

	/**
	 * Validate and run a connect form submission.
	 *
	 * @param array $input Submitted fields (unslashed).
	 * @return array|WP_Error
	 */
	public function handle_connect_request( array $input ) {
		$nonce = isset( $input['_wpnonce'] ) ? sanitize_text_field( $input['_wpnonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, 'beacon_connect' ) ) {
			return new WP_Error( 'beacon_bad_nonce', __( 'This form has expired. Reload the page and try again.', 'mantar-beacon-answer-readiness' ) );
		}
		$key     = isset( $input['beacon_key'] ) ? sanitize_text_field( $input['beacon_key'] ) : '';
		$consent = ! empty( $input['beacon_consent'] );
		return $this->connect( $key, $consent );
	}

	/**
	 * Form handler: connect.
	 */
	public function admin_post_connect() {
		$this->guard( 'beacon_connect' );
		$result = $this->handle_connect_request( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_connect_request().
		if ( is_wp_error( $result ) ) {
			beacon_flash( 'error', $result->get_error_message() );
		} else {
			list( $type, $message ) = $this->connected_notice( $result );
			beacon_flash( $type, $message );
		}
		$this->redirect();
	}

	/**
	 * The notice after a successful connect: a lapsed plan keeps the key but sends nothing yet.
	 *
	 * @param array $result Verified handshake from connect().
	 * @return array { 0: notice type, 1: message }
	 */
	public function connected_notice( array $result ) {
		if ( 'inactive' === ( $result['plan'] ?? 'active' ) ) {
			return array( 'warning', __( 'Connected, but your Beacon workspace has no active plan, so no pages were sent. Renew it in Beacon, or talk to us about Beacon for Business or Beacon for Agencies. Beacon starts reading your pages within an hour of the plan becoming active.', 'mantar-beacon-answer-readiness' ) );
		}
		return array( 'success', __( 'Connected. Beacon will read your published pages in the background.', 'mantar-beacon-answer-readiness' ) );
	}

	/**
	 * Form handler: disconnect.
	 */
	public function admin_post_disconnect() {
		$this->guard( 'beacon_disconnect' );
		check_admin_referer( 'beacon_disconnect' );
		$result = $this->disconnect();
		if ( is_wp_error( $result ) ) {
			beacon_flash( 'error', $result->get_error_message() );
		} else {
			beacon_flash( 'success', __( 'Disconnected locally. The saved connection key, consent and queued work were removed from this site. Revocation of the key in Beacon could not be confirmed.', 'mantar-beacon-answer-readiness' ) );
		}
		$this->redirect();
	}

	/**
	 * Form handler: rotate key.
	 */
	public function admin_post_rotate() {
		$this->guard( 'beacon_rotate' );
		check_admin_referer( 'beacon_rotate' );
		$result = $this->rotate();
		if ( is_wp_error( $result ) ) {
			beacon_flash( 'error', $result->get_error_message() );
		} else {
			beacon_flash( 'success', __( 'Connection key replaced. The previous key may still work for up to five minutes.', 'mantar-beacon-answer-readiness' ) );
		}
		$this->redirect();
	}

	/**
	 * Form handler: give or withdraw consent.
	 */
	public function admin_post_consent() {
		$this->guard( 'beacon_consent' );
		check_admin_referer( 'beacon_consent' );
		$admitted = beacon()->connection->admission();
		if ( ! empty( $_POST['beacon_consent'] ) ) {
			$result  = beacon()->connection->give_consent(
				get_current_user_id(),
				$admitted,
				static function () {
					return beacon()->importer->start();
				}
			);
			$message = __( 'Consent given. Beacon will read your published pages in the background.', 'mantar-beacon-answer-readiness' );
		} else {
			$result  = beacon()->connection->withdraw_consent(
				$admitted,
				static function () {
					$cancelled = beacon()->importer->cancel_manual();
					return is_wp_error( $cancelled ) ? $cancelled : beacon()->importer->reset_state();
				}
			);
			$message = __( 'Consent withdrawn. No page content will be sent to Beacon.', 'mantar-beacon-answer-readiness' );
		}
		beacon_flash( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : $message );
		$this->redirect();
	}

	/**
	 * Capability gate for form handlers.
	 *
	 * @param string $action Action name, for the error.
	 */
	private function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only administrators can change the Beacon connection.', 'mantar-beacon-answer-readiness' ), '', array( 'response' => 403 ) );
		}
		unset( $action );
	}

	/**
	 * Back to the settings screen.
	 */
	private function redirect() {
		wp_safe_redirect( $this->settings_url() );
		exit;
	}

	/**
	 * Render Settings → Beacon.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$connection = beacon()->connection;
		echo '<div class="wrap beacon-settings">';
		echo '<h1>' . esc_html__( 'Beacon settings', 'mantar-beacon-answer-readiness' ) . '</h1>';
		beacon_print_flash();

		if ( $connection->is_connected() ) {
			$this->render_connected();
		} else {
			if ( $connection->needs_reconnect() ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The saved key can no longer be read, usually because this site’s security keys changed. Paste the key again to reconnect.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
			}
			$this->render_connect_form();
		}
		$this->render_contract();
		echo '</div>';
	}

	/**
	 * Who can apply, and what Beacon never changes: the same words as the Apply sheet and Beacon's Connections page.
	 */
	private function render_contract() {
		echo '<h2>' . esc_html__( 'Who can apply', 'mantar-beacon-answer-readiness' ) . '</h2>';
		echo '<table class="form-table beacon-roles" role="presentation"><tbody>';
		foreach ( Beacon_Contract::wordpress_roles() as $role ) {
			echo '<tr><th scope="row">' . esc_html( $role['title'] ) . '</th><td>' . esc_html( $role['body'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<h2>' . esc_html( Beacon_Contract::never_changes_heading() ) . '</h2>';
		echo '<ul class="beacon-never-changes">';
		foreach ( Beacon_Contract::never_changes() as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * The consent text, shared by both forms.
	 */
	private function consent_description() {
		echo '<p class="description">';
		esc_html_e( 'With your consent, this site sends Beacon the title, text, excerpt, SEO title and description, image alt text and structured data of published, public posts, pages and products. For products, it also sends SKU, categories, bounded public product options, variation IDs and attributes, product identifiers, brand, image-alt coverage and description length. Beacon uses these facts to keep relevant drafts grounded in the product options and to score each page. Review drafts in the WordPress editor. Only someone with permission to edit the item can apply or undo changes here. Beacon does not read or send drafts, private posts, users, orders, customers or payments, and does not read or send prices, stock, reviews or ratings.', 'mantar-beacon-answer-readiness' );
		echo '</p><p class="description">';
		printf(
			/* translators: 1: terms of service link, 2: privacy policy link. */
			esc_html__( 'See the %1$s and %2$s.', 'mantar-beacon-answer-readiness' ),
			'<a href="' . esc_url( self::TERMS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Terms of Service', 'mantar-beacon-answer-readiness' ) . '</a>',
			'<a href="' . esc_url( self::PRIVACY_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Privacy Policy', 'mantar-beacon-answer-readiness' ) . '</a>'
		);
		echo '</p>';
	}

	/**
	 * The not-connected form.
	 */
	private function render_connect_form() {
		echo '<p>';
		printf(
			/* translators: %s: link to Beacon. */
			esc_html__( 'Connect this site to your Beacon workspace. In %s, choose the matching workspace and open Connections. Choose Set up WordPress, confirm your website, choose Create connection key, then choose Copy key.', 'mantar-beacon-answer-readiness' ),
			'<a href="' . esc_url( self::BEACON_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Beacon', 'mantar-beacon-answer-readiness' ) . '</a>'
		);
		echo '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="beacon_connect" />';
		wp_nonce_field( 'beacon_connect' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="beacon-key">' . esc_html__( 'Connection key', 'mantar-beacon-answer-readiness' ) . '</label></th><td>';
		echo '<input type="password" id="beacon-key" name="beacon_key" class="regular-text code" autocomplete="off" spellcheck="false" required />';
		echo '<p class="description">';
		/* translators: %s: this site's domain. */
		printf( esc_html__( 'The key must belong to %s in Beacon.', 'mantar-beacon-answer-readiness' ), '<code>' . esc_html( beacon_site_host() ) . '</code>' );
		echo '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Consent', 'mantar-beacon-answer-readiness' ) . '</th><td><fieldset>';
		echo '<label for="beacon-consent"><input type="checkbox" id="beacon-consent" name="beacon_consent" value="1" required /> ';
		esc_html_e( 'Send this site’s published content to Beacon', 'mantar-beacon-answer-readiness' );
		echo '</label>';
		$this->consent_description();
		echo '</fieldset></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Connect', 'mantar-beacon-answer-readiness' ), 'primary', 'submit', true, array( 'id' => 'beacon-connect-submit' ) );
		echo '</form>';
	}

	/**
	 * The connected summary with Rotate and Disconnect.
	 */
	private function render_connected() {
		$connection = beacon()->connection;
		$record     = $connection->get();
		$consent    = $connection->consent();
		$state      = beacon()->importer->state();

		if ( $connection->is_rejected() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'An earlier attempt to verify the saved key failed. Paste a Beacon connection key for this website to reconnect. Your saved connection stays in place until the key is verified.', 'mantar-beacon-answer-readiness' ) . '</p></div>';
		}

		echo '<table class="form-table" role="presentation"><tbody>';
		$this->row( __( 'Status', 'mantar-beacon-answer-readiness' ), $connection->is_rejected() ? __( 'Key rejected by Beacon', 'mantar-beacon-answer-readiness' ) : __( 'Connected', 'mantar-beacon-answer-readiness' ) );
		$this->row( __( 'Workspace', 'mantar-beacon-answer-readiness' ), '' === $connection->workspace() ? '—' : $connection->workspace() );
		$this->row( __( 'Website', 'mantar-beacon-answer-readiness' ), $connection->domain() );
		echo '<tr><th scope="row">' . esc_html__( 'Connection key', 'mantar-beacon-answer-readiness' ) . '</th><td><code>' . esc_html( $connection->masked_key() ) . '</code></td></tr>';
		$this->row( __( 'Connected on', 'mantar-beacon-answer-readiness' ), isset( $record['connected_at'] ) ? beacon_format_time( $record['connected_at'] ) : '—' );
		if ( ! empty( $record['rotated_at'] ) ) {
			$this->row( __( 'Key rotated on', 'mantar-beacon-answer-readiness' ), beacon_format_time( $record['rotated_at'] ) );
		}
		$this->row( __( 'Receives drafts at', 'mantar-beacon-answer-readiness' ), $connection->push_enabled() ? rest_url( 'beacon/v1/push' ) : __( 'This site checks for drafts every hour because Beacon has no usable push address.', 'mantar-beacon-answer-readiness' ) );
		$this->row( __( 'Pages sent', 'mantar-beacon-answer-readiness' ), beacon()->importer->describe_state( $state ) );
		echo '</tbody></table>';

		if ( $connection->is_rejected() ) {
			echo '<h2>' . esc_html__( 'Reconnect', 'mantar-beacon-answer-readiness' ) . '</h2>';
			$this->render_connect_form();
			echo '<h2>' . esc_html__( 'Connection', 'mantar-beacon-answer-readiness' ) . '</h2>';
			$this->render_disconnect_form();
			return;
		}

		echo '<h2>' . esc_html__( 'Consent', 'mantar-beacon-answer-readiness' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="beacon_consent" />';
		wp_nonce_field( 'beacon_consent' );
		echo '<fieldset><label for="beacon-consent"><input type="checkbox" id="beacon-consent" name="beacon_consent" value="1" ' . checked( $connection->has_consent(), true, false ) . ' /> ';
		esc_html_e( 'Send this site’s published content to Beacon', 'mantar-beacon-answer-readiness' );
		echo '</label>';
		if ( $connection->has_consent() && ! empty( $consent['user_id'] ) ) {
			$user = get_userdata( (int) $consent['user_id'] );
			echo '<p class="description">';
			printf(
				/* translators: 1: user display name, 2: date. */
				esc_html__( 'Given by %1$s on %2$s.', 'mantar-beacon-answer-readiness' ),
				esc_html( $user ? $user->display_name : __( 'a former administrator', 'mantar-beacon-answer-readiness' ) ),
				esc_html( beacon_format_time( $consent['given_at'] ) )
			);
			echo '</p>';
		}
		$this->consent_description();
		echo '</fieldset>';
		submit_button( __( 'Save consent', 'mantar-beacon-answer-readiness' ), 'secondary', 'submit', true, array( 'id' => 'beacon-consent-submit' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Connection', 'mantar-beacon-answer-readiness' ) . '</h2>';
		echo '<p>' . esc_html__( 'Replace the key if it may have been exposed. Beacon issues a new key; the previous key may still work for up to five minutes.', 'mantar-beacon-answer-readiness' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		echo '<input type="hidden" name="action" value="beacon_rotate" />';
		wp_nonce_field( 'beacon_rotate' );
		submit_button( __( 'Replace connection key', 'mantar-beacon-answer-readiness' ), 'secondary', 'submit', false, array( 'id' => 'beacon-rotate-submit' ) );
		echo '</form>';
		$this->render_disconnect_form();
	}

	/** Render the optional, nonce-protected disconnect without requiring it to reconnect. */
	private function render_disconnect_form() {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block" onsubmit="return window.confirm(this.dataset.confirm);" data-confirm="' . esc_attr__( 'Disconnect Beacon? Scores and drafts stop arriving until you connect again.', 'mantar-beacon-answer-readiness' ) . '">';
		echo '<input type="hidden" name="action" value="beacon_disconnect" />';
		wp_nonce_field( 'beacon_disconnect' );
		submit_button( __( 'Disconnect', 'mantar-beacon-answer-readiness' ), 'delete', 'submit', false, array( 'id' => 'beacon-disconnect-submit' ) );
		echo '</form>';
	}

	/**
	 * One read-only row.
	 *
	 * @param string $label Label.
	 * @param string $value Value (plain text).
	 */
	private function row( $label, $value ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}
}
