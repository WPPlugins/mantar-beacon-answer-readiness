<?php
/**
 * Detects the active SEO plugin and maps SEO fields to its post meta keys.
 *
 * Beacon writes the SEO title and meta description through the active plugin's
 * own fields (Yoast SEO, Rank Math, SEOPress, The SEO Framework), so that
 * plugin prints them. All in One SEO keeps them in its own table and Slim SEO
 * in one serialized array, so Beacon defers to those plugins and writes
 * neither field. With no SEO plugin, Beacon keeps its own meta and prints it
 * itself (see Beacon_Schema).
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * SEO plugin detection.
 */
class Beacon_Seo {

	const KEYS = array(
		'yoast'        => array(
			'title'       => '_yoast_wpseo_title',
			'description' => '_yoast_wpseo_metadesc',
		),
		'rankmath'     => array(
			'title'       => 'rank_math_title',
			'description' => 'rank_math_description',
		),
		'seopress'     => array(
			'title'       => '_seopress_titles_title',
			'description' => '_seopress_titles_desc',
		),
		'seoframework' => array(
			'title'       => '_genesis_title',
			'description' => '_genesis_description',
		),
		// Deferred: these plugins do not keep each field in its own post meta key.
		'aioseo'       => array(),
		'slimseo'      => array(),
		'none'         => array(
			'title'       => '_beacon_seo_title',
			'description' => '_beacon_meta_description',
		),
	);

	/**
	 * Names shown when Beacon defers a field to the plugin that owns it.
	 */
	const NAMES = array(
		'yoast'        => 'Yoast SEO',
		'rankmath'     => 'Rank Math',
		'seopress'     => 'SEOPress',
		'seoframework' => 'The SEO Framework',
		'aioseo'       => 'All in One SEO',
		'slimseo'      => 'Slim SEO',
	);

	/**
	 * The active SEO plugin: yoast, rankmath, seopress, seoframework, aioseo,
	 * slimseo or none.
	 *
	 * @return string
	 */
	public function active() {
		$detected = 'none';
		if ( defined( 'WPSEO_VERSION' ) ) {
			$detected = 'yoast';
		} elseif ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			$detected = 'rankmath';
		} elseif ( defined( 'AIOSEO_VERSION' ) || defined( 'AIOSEO_FILE' ) || function_exists( 'aioseo' ) ) {
			$detected = 'aioseo';
		} elseif ( defined( 'SEOPRESS_VERSION' ) ) {
			$detected = 'seopress';
		} elseif ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) || function_exists( 'the_seo_framework' ) ) {
			$detected = 'seoframework';
		} elseif ( defined( 'SLIM_SEO_VER' ) ) {
			$detected = 'slimseo';
		}
		/**
		 * Filters which SEO plugin Beacon writes SEO fields and structured data through.
		 *
		 * @param string $detected yoast, rankmath, seopress, seoframework, aioseo, slimseo or none.
		 */
		$active = (string) apply_filters( 'beacon_active_seo_plugin', $detected );
		return isset( self::KEYS[ $active ] ) ? $active : 'none';
	}

	/**
	 * The meta key for an SEO field under the active plugin, or '' when the
	 * plugin keeps that field to itself.
	 *
	 * @param string $field title|description.
	 * @return string
	 */
	public function meta_key( $field ) {
		$keys = self::KEYS[ $this->active() ];
		return isset( $keys[ $field ] ) ? $keys[ $field ] : '';
	}

	/**
	 * Whether Beacon can write a change field through the active SEO plugin.
	 *
	 * @param string $field seo_title|description.
	 * @return bool
	 */
	public function writes_field( $field ) {
		return '' !== $this->meta_key( 'seo_title' === $field ? 'title' : $field );
	}

	/**
	 * The refusal for a change field the active SEO plugin keeps to itself, or null.
	 *
	 * @param string $field Change field.
	 * @return WP_Error|null
	 */
	public function field_owned_error( $field ) {
		if ( ! in_array( $field, array( 'seo_title', 'description' ), true ) || $this->writes_field( $field ) ) {
			return null;
		}
		$name = self::NAMES[ $this->active() ];
		return new WP_Error(
			'beacon_seo_plugin_owns_field',
			/* translators: %1$s: SEO plugin name, such as All in One SEO. */
			sprintf( __( '%1$s controls this page\'s SEO title and meta description, so Beacon didn’t write this change. Edit the field in %1$s.', 'mantar-beacon-answer-readiness' ), $name ),
			array( 'status' => 409 )
		);
	}

	/**
	 * The refusal for a structured-data change, or null when Beacon can add it
	 * without a second graph: with no SEO plugin (Beacon prints one block), or
	 * inside Yoast SEO's or Rank Math's own graph. Every other SEO plugin prints
	 * its own structured data, so structured-data changes are off on that site.
	 *
	 * @return WP_Error|null
	 */
	public function schema_owned_error() {
		$active = $this->active();
		if ( in_array( $active, array( 'none', 'yoast', 'rankmath' ), true ) ) {
			return null;
		}
		$name = self::NAMES[ $active ];
		return new WP_Error(
			'beacon_seo_plugin_owns_schema',
			/* translators: %s: SEO plugin name, such as SEOPress. */
			sprintf( __( '%s prints this site’s structured data, so Beacon turns off structured-data changes here. Beacon never prints a second, competing set.', 'mantar-beacon-answer-readiness' ), $name ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Where a change field is written, for the Apply sheet, or '' when the
	 * active plugin keeps the field to itself.
	 *
	 * @param string $field seo_title|description.
	 * @return string
	 */
	public function destination( $field ) {
		if ( ! $this->writes_field( $field ) ) {
			return '';
		}
		$active = $this->active();
		if ( 'none' === $active ) {
			return 'seo_title' === $field ? __( 'Title tag, printed by Beacon', 'mantar-beacon-answer-readiness' ) : __( 'Meta description tag, printed by Beacon', 'mantar-beacon-answer-readiness' );
		}
		return sprintf(
			/* translators: %s: SEO plugin name. */
			'seo_title' === $field ? __( '%s title field', 'mantar-beacon-answer-readiness' ) : __( '%s description field', 'mantar-beacon-answer-readiness' ),
			self::NAMES[ $active ]
		);
	}

	/**
	 * Read an SEO field.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $field   title|description.
	 * @return string
	 */
	public function get( $post_id, $field ) {
		$key = $this->meta_key( $field );
		return '' === $key ? '' : (string) get_post_meta( $post_id, $key, true );
	}

	/**
	 * After Beacon writes SEO meta, ask Yoast to rebuild its cached copy of the post.
	 *
	 * @param int $post_id Post ID.
	 */
	public function refresh_caches( $post_id ) {
		if ( 'yoast' !== $this->active() || ! function_exists( 'YoastSEO' ) ) {
			return;
		}
		try {
			$builder_class = 'Yoast\WP\SEO\Builders\Indexable_Builder';
			$repo_class    = 'Yoast\WP\SEO\Repositories\Indexable_Repository';
			if ( ! class_exists( $builder_class ) || ! class_exists( $repo_class ) ) {
				return;
			}
			$container = YoastSEO()->classes;
			$indexable = $container->get( $repo_class )->find_by_id_and_type( $post_id, 'post', false );
			$container->get( $builder_class )->build_for_id_and_type( $post_id, 'post', $indexable );
		} catch ( Throwable $e ) {
			// Yoast rebuilds the indexable on the next save; the meta itself is already written.
			unset( $e );
		}
	}
}
