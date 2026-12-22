<?php
/**
 * Loads the editor panel: a sidebar in the block editor and a meta box in the
 * classic editor. Both render the same script, built on WordPress's own
 * script globals (wp.element, wp.components, wp.data, wp.apiFetch) with no
 * build step.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Editor panel assets.
 */
class Beacon_Editor {

	/**
	 * Whether the config has been printed for this request.
	 *
	 * @var bool
	 */
	private $configured = false;

	/**
	 * Forget per-request state.
	 */
	public function reset() {
		$this->configured = false;
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_assets' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 10, 2 );
	}

	/**
	 * Register the scripts.
	 */
	public function register_assets() {
		if ( wp_script_is( 'beacon-panel', 'registered' ) ) {
			return;
		}
		$url = BEACON_PLUGIN_URL . 'assets/js/';
		wp_register_script( 'beacon-panel', $url . 'panel.js', array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n', 'wp-data', 'wp-html-entities' ), BEACON_VERSION, true );
		wp_set_script_translations( 'beacon-panel', 'mantar-beacon-answer-readiness' );
		wp_register_script( 'beacon-sidebar', $url . 'sidebar.js', array( 'beacon-panel', 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-data', 'wp-element', 'wp-i18n' ), BEACON_VERSION, true );
		wp_register_script( 'beacon-metabox', $url . 'metabox.js', array( 'beacon-panel', 'wp-dom-ready' ), BEACON_VERSION, true );
	}

	/**
	 * Whether the panel belongs on this post for this user.
	 *
	 * @param WP_Post|null $post Post.
	 * @return bool
	 */
	private function should_load( $post ) {
		return $post instanceof WP_Post
			&& beacon()->connection->is_connected()
			&& in_array( $post->post_type, beacon_post_types(), true )
			&& current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Block editor: load the sidebar.
	 */
	public function enqueue_block_editor() {
		$post = get_post();
		if ( ! $this->should_load( $post ) ) {
			return;
		}
		$this->register_assets();
		$this->configure( $post );
		wp_enqueue_script( 'beacon-sidebar' );
		wp_enqueue_style( 'beacon-admin', BEACON_PLUGIN_URL . 'assets/css/admin.css', array(), BEACON_VERSION );
	}

	/**
	 * Classic editor: add the meta box.
	 *
	 * @param string  $post_type Post type.
	 * @param WP_Post $post      Post.
	 */
	public function add_meta_box( $post_type, $post ) {
		if ( ! $post instanceof WP_Post || use_block_editor_for_post( $post ) || ! $this->should_load( $post ) ) {
			return;
		}
		add_meta_box( 'beacon-panel', __( 'Beacon', 'mantar-beacon-answer-readiness' ), array( $this, 'render_meta_box' ), $post_type, 'side', 'default' );
		$this->register_assets();
		$this->configure( $post );
		wp_enqueue_script( 'beacon-metabox' );
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style( 'beacon-admin', BEACON_PLUGIN_URL . 'assets/css/admin.css', array(), BEACON_VERSION );
	}

	/**
	 * The meta box mount point.
	 *
	 * @param WP_Post $post Post.
	 */
	public function render_meta_box( $post ) {
		echo '<div id="beacon-panel-root" class="beacon-metabox-root" data-post-id="' . esc_attr( (string) (int) $post->ID ) . '"><p>' . esc_html__( 'Loading Beacon…', 'mantar-beacon-answer-readiness' ) . '</p></div>';
	}

	/**
	 * Print the panel's configuration once.
	 *
	 * @param WP_Post $post Post.
	 */
	private function configure( WP_Post $post ) {
		if ( $this->configured ) {
			return;
		}
		$this->configured = true;
		$config           = array(
			'postId'      => (int) $post->ID,
			'postType'    => $post->post_type,
			'published'   => 'publish' === $post->post_status,
			'settingsUrl' => current_user_can( 'manage_options' ) ? beacon()->connect->settings_url() : '',
			'homeUrl'     => admin_url( 'admin.php?page=' . Beacon_Admin_Home::PAGE ),
		);
		wp_add_inline_script( 'beacon-panel', 'window.beaconPanelConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}
}
