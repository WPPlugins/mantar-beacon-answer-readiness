<?php
/**
 * Wires Beacon's services together and registers their hooks.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin container.
 */
final class Beacon_Plugin {

	/**
	 * Services, in load order. Property name => class.
	 */
	const SERVICES = array(
		'local_store'    => 'Beacon_Local_Store',
		'connection'     => 'Beacon_Connection',
		'api'            => 'Beacon_Api_Client',
		'seo'            => 'Beacon_Seo',
		'llms'           => 'Beacon_Llms',
		'robots'         => 'Beacon_Robots',
		'product_checks' => 'Beacon_Product_Checks',
		'breadcrumbs'    => 'Beacon_Breadcrumbs',
		'snapshot'       => 'Beacon_Snapshot',
		'readiness'      => 'Beacon_Readiness',
		'lift'           => 'Beacon_Lift',
		'connect'        => 'Beacon_Connect',
		'home'           => 'Beacon_Admin_Home',
		'importer'       => 'Beacon_Importer',
		'changes'        => 'Beacon_Changes',
		'writer'         => 'Beacon_Writer',
		'list_table'     => 'Beacon_List_Table',
		'rest'           => 'Beacon_Rest',
		'push'           => 'Beacon_Push',
		'schema'         => 'Beacon_Schema',
		'editor'         => 'Beacon_Editor',
		'crawler_hits'   => 'Beacon_Crawler_Hits',
		'copies'         => 'Beacon_Copies',
	);

	/**
	 * Singleton.
	 *
	 * @var Beacon_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether hooks are registered.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Atomic local state.
	 *
	 * @var Beacon_Local_Store
	 */
	public $local_store;

	/**
	 * Connection storage.
	 *
	 * @var Beacon_Connection
	 */
	public $connection;

	/**
	 * Beacon API client.
	 *
	 * @var Beacon_Api_Client
	 */
	public $api;

	/**
	 * SEO plugin detection.
	 *
	 * @var Beacon_Seo
	 */
	public $seo;
	/** @var Beacon_Llms */
	public $llms;
	/** @var Beacon_Robots */
	public $robots;
	/** @var Beacon_Product_Checks */
	public $product_checks;
	/** @var Beacon_Breadcrumbs */
	public $breadcrumbs;

	/**
	 * Page snapshots.
	 *
	 * @var Beacon_Snapshot
	 */
	public $snapshot;

	/**
	 * Readiness cache.
	 *
	 * @var Beacon_Readiness
	 */
	public $readiness;

	/** @var Beacon_Lift */
	public $lift;

	/**
	 * Connect flow and settings screen.
	 *
	 * @var Beacon_Connect
	 */
	public $connect;

	/**
	 * Home screen and dashboard widget.
	 *
	 * @var Beacon_Admin_Home
	 */
	public $home;

	/**
	 * Import of published content.
	 *
	 * @var Beacon_Importer
	 */
	public $importer;

	/**
	 * Pending changes store.
	 *
	 * @var Beacon_Changes
	 */
	public $changes;

	/**
	 * Apply and undo.
	 *
	 * @var Beacon_Writer
	 */
	public $writer;

	/**
	 * List column and bulk action.
	 *
	 * @var Beacon_List_Table
	 */
	public $list_table;

	/**
	 * Editor REST routes.
	 *
	 * @var Beacon_Rest
	 */
	public $rest;

	/**
	 * Push receiver.
	 *
	 * @var Beacon_Push
	 */
	public $push;

	/**
	 * Structured data output.
	 *
	 * @var Beacon_Schema
	 */
	public $schema;

	/**
	 * Editor panel assets.
	 *
	 * @var Beacon_Editor
	 */
	public $editor;

	/**
	 * AI crawler visit counts.
	 *
	 * @var Beacon_Crawler_Hits
	 */
	public $crawler_hits;

	/**
	 * Other installed copies of Beacon.
	 *
	 * @var Beacon_Copies
	 */
	public $copies;

	/**
	 * The instance.
	 *
	 * @return Beacon_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Load classes and build services.
	 */
	private function __construct() {
		require_once BEACON_PLUGIN_DIR . 'includes/functions.php';
		require_once BEACON_PLUGIN_DIR . 'includes/class-beacon-contract.php';
		require_once BEACON_PLUGIN_DIR . 'includes/class-beacon-site-journal.php';
		foreach ( self::SERVICES as $property => $class ) {
			require_once BEACON_PLUGIN_DIR . 'includes/class-' . str_replace( '_', '-', strtolower( $class ) ) . '.php';
			$this->$property = new $class();
		}
	}

	/**
	 * Register hooks once.
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;
		foreach ( array_keys( self::SERVICES ) as $property ) {
			if ( method_exists( $this->$property, 'register' ) ) {
				$this->$property->register();
			}
		}
	}

	/**
	 * Clear in-memory caches between tests.
	 */
	public function reset_for_tests() {
		foreach ( array_keys( self::SERVICES ) as $property ) {
			if ( method_exists( $this->$property, 'reset' ) ) {
				$this->$property->reset();
			}
		}
	}

	/**
	 * Activation: schedule maintenance for this site, or every site when network-activated.
	 *
	 * @param bool $network_wide Whether network-activated.
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( $site_id );
				self::instance()->importer->schedule_maintenance();
				restore_current_blog();
			}
			return;
		}
		self::instance()->importer->schedule_maintenance();
		self::instance()->llms->rewrite();
		flush_rewrite_rules();
	}

	/**
	 * Deactivation: stop scheduled work. Data stays until uninstall.
	 *
	 * @param bool $network_wide Whether network-deactivated.
	 */
	public static function deactivate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( $site_id );
				self::instance()->importer->unschedule_all();
				restore_current_blog();
			}
			return;
		}
		self::instance()->importer->unschedule_all();
		flush_rewrite_rules();
	}
}
