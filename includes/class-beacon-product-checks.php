<?php
/**
 * Privacy-bounded WooCommerce product signals.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/** Reads public catalog identity and content completeness only. */
class Beacon_Product_Checks {

	public function register() {}

	/** Product signals sent with the page snapshot. */
	public function signals( $product, array $images, $description, array $completeness = array() ) {
		$gtin = method_exists( $product, 'get_global_unique_id' ) ? (string) $product->get_global_unique_id( 'edit' ) : '';
		$mpn  = '';
		$brand = '';
		foreach ( (array) $product->get_attributes( 'edit' ) as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute || ! $attribute->get_visible() ) {
				continue;
			}
			$name = sanitize_title( preg_replace( '/^pa_/', '', strtolower( (string) $attribute->get_name() ) ) );
			if ( ! in_array( $name, array( 'brand', 'manufacturer', 'mpn', 'manufacturer-part-number' ), true ) ) {
				continue;
			}
			$values = $attribute->is_taxonomy() ? wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) ) : $attribute->get_options();
			$value  = is_array( $values ) ? implode( ', ', array_map( 'strval', $values ) ) : '';
			if ( '' === $mpn && in_array( $name, array( 'mpn', 'manufacturer-part-number' ), true ) ) {
				$mpn = $value;
			}
			if ( '' === $brand && in_array( $name, array( 'brand', 'manufacturer' ), true ) ) {
				$brand = $value;
			}
		}
		if ( '' === $brand && taxonomy_exists( 'product_brand' ) ) {
			$brands = wp_get_post_terms( $product->get_id(), 'product_brand', array( 'fields' => 'names', 'number' => 5 ) );
			if ( ! is_wp_error( $brands ) ) {
				$brand = implode( ', ', $brands );
			}
		}
		$with_alt = 0;
		foreach ( $images as $image ) {
			$with_alt += ! empty( $image['alt'] ) ? 1 : 0;
		}
		return array(
			'identifiers'       => array( 'gtin' => sanitize_text_field( $gtin ), 'mpn' => sanitize_text_field( $mpn ) ),
			'brand'             => sanitize_text_field( $brand ),
			'descriptionLength' => function_exists( 'mb_strlen' ) ? mb_strlen( wp_strip_all_tags( $description ) ) : strlen( wp_strip_all_tags( $description ) ),
			'images'            => array( 'total' => count( $images ), 'withAlt' => $with_alt ),
			'variantsComplete'  => ! $product->is_type( 'variable' ) || ( ! empty( $completeness['attributes'] ) && ! empty( $completeness['variations'] ) ),
		);
	}
}
