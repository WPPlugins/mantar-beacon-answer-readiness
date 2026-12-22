<?php
/**
 * Beacon's FAQ as a piece of Yoast SEO's schema graph. Loaded only when Yoast
 * SEO's piece base class exists (see Beacon_Schema::yoast_pieces()).
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Yoast SEO graph piece for approved FAQ markup.
 */
class Beacon_Yoast_Schema_Piece extends \Yoast\WP\SEO\Generators\Schema\Abstract_Schema_Piece {

	/**
	 * Constructor.
	 *
	 * @param object $context Yoast's meta tags context (Yoast also sets it after construction).
	 */
	public function __construct( $context = null ) {
		$this->context = $context;
	}

	/**
	 * Output only on a published page with approved FAQ markup and no FAQ of its own.
	 *
	 * @return bool
	 */
	public function is_needed() {
		$post = beacon()->schema->current_post();
		return $post && null !== beacon()->schema->faq_node( $post );
	}

	/**
	 * The FAQPage node, linked to Yoast's WebPage.
	 *
	 * @return array|false
	 */
	public function generate() {
		$post = beacon()->schema->current_post();
		$node = $post ? beacon()->schema->faq_node( $post ) : null;
		if ( ! $node ) {
			return false;
		}
		if ( is_object( $this->context ) && ! empty( $this->context->canonical ) ) {
			$node['@id'] = $this->context->canonical . '#beacon-faq';
		}
		if ( is_object( $this->context ) && ! empty( $this->context->main_schema_id ) ) {
			$node['isPartOf'] = array( '@id' => $this->context->main_schema_id );
		}
		return $node;
	}
}
