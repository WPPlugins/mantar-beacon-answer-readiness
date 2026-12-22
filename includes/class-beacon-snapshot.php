<?php
/**
 * Builds the page snapshot Beacon receives, and its content hash.
 *
 * Only published, public, non-password-protected posts, pages and products
 * are eligible. A snapshot holds the stored content (the same values Beacon's
 * drafts propose to replace), never author, user or order data.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Page snapshots.
 */
class Beacon_Snapshot {

	/**
	 * Limits from Beacon's plugin contract, in bytes (a safe bound for its UTF-16 limits).
	 */
	const MAX_FIELD          = 8000;
	const MAX_BODY           = 500000;
	const MAX_SNAPSHOT_BYTES = 524288;
	const MAX_FAQ            = 500;
	const MAX_IMAGES         = 2000;
	const MAX_ATTRIBUTES     = 20;
	const MAX_OPTIONS        = 50;
	const MAX_OPTION_BYTES   = 128;
	const MAX_VARIATIONS     = 30;
	const MAX_CONTEXT_BYTES  = 24000;
	// Historical checkpoints remain removable by uninstall, but are no longer
	// overwrite authority. Version-two hashes bind complete raw source bytes.
	const SHORTENED_META_PREFIX = '_beacon_checkpoint_shortened_';

	/**
	 * Fingerprint of complete local source fields, never transmitted.
	 *
	 * @var string
	 */
	private $source_fingerprint = '';

	/**
	 * Non-body fields alone exceed the final serialized wire budget.
	 *
	 * @var bool
	 */
	private $snapshot_oversized = false;

	/** Whether the untrimmed field projection exceeded the catalog import budget. */
	private $import_oversized = false;

	/**
	 * Whether a post may be sent to Beacon.
	 *
	 * @param WP_Post|int|null $post Post.
	 * @return bool
	 */
	public function is_eligible( $post ) {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		$eligible = 'publish' === $post->post_status
			&& '' === $post->post_password
			&& in_array( $post->post_type, beacon_post_types(), true );
		if ( $eligible && 'product' === $post->post_type && beacon_has_woocommerce() ) {
			$product = wc_get_product( $post->ID );
			return $product && 'hidden' !== $product->get_catalog_visibility( 'edit' ) && $product->is_visible();
		}
		return $eligible;
	}

	/** Whole-site imports skip and report over-budget pages instead of sending excerpts. */
	public function build_for_import( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return null;
		}
		if ( strlen( $post->post_content ) > self::MAX_SNAPSHOT_BYTES ) {
			return new WP_Error( 'beacon_snapshot_oversized' );
		}
		$this->import_oversized = false;
		$snapshot = $this->build( $post_id );
		return $this->import_oversized ? new WP_Error( 'beacon_snapshot_oversized' ) : $snapshot;
	}

	/**
	 * The snapshot for a post, or null when it is not eligible.
	 *
	 * @param WP_Post|int $post Post.
	 * @return array|null
	 */
	public function build( $post ) {
		$post = get_post( $post );
		if ( ! $this->is_eligible( $post ) ) {
			return null;
		}
		$fields = $this->fields( $post );
		if ( $this->snapshot_oversized ) {
			return null;
		}
		return array(
			'platform'    => 'wordpress',
			'externalId'  => (string) $post->ID,
			'url'         => (string) get_permalink( $post ),
			'fields'      => $fields,
			'contentHash' => $this->content_hash( $fields ),
		);
	}

	/**
	 * The hash of a post's current content, or '' when it is not eligible.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function current_hash( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $this->is_eligible( $post ) ) {
			return '';
		}
		$fields = $this->fields( $post );
		return $this->snapshot_oversized ? '' : $this->content_hash( $fields );
	}

	/**
	 * Only version-two, complete overwrite sources are safe. Legacy proposals
	 * cannot establish the complete source, even if their old projection matches.
	 * Other fields may be shortened without preventing a complete title/SEO write.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $record Change's normalized field and optional attachment target.
	 * @return bool
	 */
	public function overwrite_source_is_complete( $post_id, array $record ) {
		if ( ! isset( $record['snapshot_hash'] ) || ! preg_match( '/^sha256:v2:[0-9a-f]{64}$/', $record['snapshot_hash'] ) ) {
			return false;
		}
		$post = get_post( $post_id );
		if ( ! $this->is_eligible( $post ) ) {
			return false;
		}
		$fields = $this->fields( $post );
		if ( $this->snapshot_oversized ) {
			return false;
		}
		$field     = $record['field'];
		$object_id = 'alt' === $field ? (int) $record['target'] : (int) $post_id;
		$keys      = array(
			'title'       => 'title',
			'body'        => 'body',
			'excerpt'     => 'excerpt',
			'seo_title'   => 'seoTitle',
			'description' => 'description',
		);
		$current   = beacon()->writer->read( $post_id, $record );
		$raw       = $current['value'];
		if ( 'schema' === $field ) {
			$raw = $this->existing_schema( $post );
			return $raw === $fields['existingSchema'];
		}
		if ( 'alt' === $field ) {
			foreach ( $fields['images'] as $image ) {
				if ( (int) $image['attachmentId'] === $object_id ) {
					return $raw === $image['alt'];
				}
			}
			return false;
		}
		if ( ! isset( $keys[ $field ] ) ) {
			return false;
		}
		if ( 'description' === $field && '' === $raw ) {
			// A fallback excerpt is not the meta value this write would replace.
			return (string) $post->post_excerpt === $fields['description'];
		}
		return $raw === $fields[ $keys[ $field ] ];
	}

	/**
	 * Domain-separated full-source provenance. The server treats contentHash as
	 * an opaque identity; the v2 namespace deliberately retires old wire-only
	 * proposals and prevents their reuse through historical hash lineage.
	 *
	 * @param array $fields Transport projection.
	 * @return string
	 */
	private function content_hash( array $fields ) {
		return 'sha256:v2:' . hash( 'sha256', 'beacon-wordpress-source-v2:' . $this->hash( $fields ) . ':' . $this->source_fingerprint );
	}

	/**
	 * A stable hash of snapshot fields: SHA-256 of canonical JSON (sorted keys).
	 *
	 * @param array $fields Fields.
	 * @return string sha256:<hex>
	 */
	public function hash( array $fields ) {
		return 'sha256:' . hash( 'sha256', (string) wp_json_encode( self::canonical( $fields ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * The snapshot fields for a post.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	public function fields( WP_Post $post ) {
		$this->snapshot_oversized = false;
		$this->source_fingerprint = '';
		$seo                      = beacon()->seo;
		$title                    = $post->post_title;
		$body                     = $post->post_content;
		$excerpt                  = $post->post_excerpt;
		$product                  = null;
		$seo_title                = $seo->get( $post->ID, 'title' );
		$description              = $seo->get( $post->ID, 'description' );

		if ( 'product' === $post->post_type && beacon_has_woocommerce() ) {
			$product = wc_get_product( $post->ID );
			if ( $product ) {
				$title   = $product->get_name( 'edit' );
				$body    = $product->get_description( 'edit' );
				$excerpt = $product->get_short_description( 'edit' );
			}
		}

		$images         = $this->images( $post, $product );
		$schema         = $this->existing_schema( $post );
		$faq_projection = $this->faq_projection( $body );
		$projected_body = self::cut( $body, self::MAX_BODY );
		$fields         = array(
			'title'              => self::cut( $title, self::MAX_FIELD ),
			'description'        => self::cut( '' !== $description ? $description : $excerpt, self::MAX_FIELD ),
			'body'               => $projected_body,
			'faq'                => $faq_projection['faq'],
			'altTexts'           => array_map(
				static function ( $image ) {
					return $image['alt'];
				},
				$images
			),
			'existingSchema'     => self::cut( $schema, self::MAX_BODY ),
			'excerpt'            => self::cut( $excerpt, self::MAX_FIELD ),
			'seoTitle'           => self::cut( $seo_title, self::MAX_FIELD ),
			'images'             => $images,
			'postType'           => $post->post_type,
			// FAQ completeness concerns supported stored blocks, not every theme's
			// semantic FAQ. The body flag is recomputed after the wire-budget cut.
			'sourceCompleteness' => array(
				'body' => $body === $projected_body,
				'faq'  => $faq_projection['complete'],
			),
		);
		if ( $product ) {
			$fields['product']                  = $this->product_fields( $product );
			$fields['product']['productSignals'] = beacon()->product_checks->signals( $product, $images, $body, $fields['product']['contextCompleteness'] ?? array() );
		}

		// Keep the whole snapshot inside Beacon's per-page limit by shortening the body.
		$size = strlen( (string) wp_json_encode( $fields ) );
		$this->import_oversized = $size > self::MAX_SNAPSHOT_BYTES;
		if ( $this->import_oversized ) {
			$fields['body'] = self::cut( $fields['body'], max( 0, strlen( $fields['body'] ) - ( $size - self::MAX_SNAPSHOT_BYTES ) - 1024 ) );
		}
		$fields['sourceCompleteness']['body'] = $body === $fields['body'];
		$raw                                  = array(
			'title'          => $title,
			'body'           => $body,
			'excerpt'        => $excerpt,
			'seoTitle'       => $seo_title,
			'existingSchema' => $schema,
		);
		if ( '' !== $description ) {
			$raw['description'] = $description;
		}
		$fingerprints = array();
		foreach ( $raw as $key => $value ) {
			$fingerprints[ $key ] = hash( 'sha256', (string) $value );
		}
		foreach ( $images as $image ) {
			$fingerprints[ 'alt:' . $image['attachmentId'] ] = hash( 'sha256', (string) get_post_meta( $image['attachmentId'], '_wp_attachment_image_alt', true ) );
		}
		if ( $product ) {
			// Local provenance includes every raw attribute and option, including
			// private and omitted tails. Only its digest enters the content hash.
			$fingerprints['productAttributes'] = hash(
				'sha256',
				// Preserve raw PHP types for the digest only; this string is never stored or deserialized.
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				serialize( array( get_post_meta( $post->ID, '_product_attributes', true ), $product->get_attributes( 'edit' ) ) )
			);
		}
		$this->source_fingerprint = $this->hash( $fingerprints );
		// Escaped JSON can be larger than the source strings. Reducing body is
		// insufficient for large image/FAQ/schema data; never send an over-budget
		// projection or silently drop contextual facts to make it appear complete.
		$this->snapshot_oversized = strlen( (string) wp_json_encode( $fields ) ) > self::MAX_SNAPSHOT_BYTES;
		return $fields;
	}

	/**
	 * Product facts shown on the product page, used to check drafted structured data.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private function product_fields( $product ) {
		$categories = array();
		foreach ( (array) $product->get_category_ids() as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$categories[] = $term->name;
			}
		}
		return array_merge(
			array(
				'sku'        => (string) $product->get_sku( 'edit' ),
				'categories' => $categories,
			),
			$this->product_context( $product )
		);
	}

	/**
	 * Bounded catalog options and public selectors, never concrete combinations.
	 * The visible flag describes the additional-information tab; a variable
	 * selector can still be public when that tab's flag is false.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private function product_context( $product ) {
		$type      = (string) $product->get_type();
		$type      = strlen( $type ) <= self::MAX_OPTION_BYTES && '' !== $type ? $type : 'unknown';
		$context   = array(
			'type'                => $type,
			'attributes'          => array(),
			'attributeDetails'    => array(),
			'variations'          => array(),
			'contextCompleteness' => array(
				'attributes' => false,
				'variations' => false,
			),
		);
		$complete  = true;
		$selectors = array();
		$labels    = array();
		$seen      = 0;
		foreach ( (array) $product->get_attributes( 'edit' ) as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				$complete = false;
				continue;
			}
			if ( ! $attribute->get_visible() && ! ( 'variable' === $type && $attribute->get_variation() ) ) {
				continue;
			}
			if ( ++$seen > self::MAX_ATTRIBUTES ) {
				$complete = false;
				continue;
			}
			$name = sanitize_title( $attribute->get_name() );
			if ( '' === $name || strlen( $name ) > self::MAX_OPTION_BYTES ) {
				$complete = false;
				continue;
			}
			$label = $this->attribute_label( $attribute );
			if ( '' === $label || strlen( $label ) > self::MAX_OPTION_BYTES ) {
				$complete = false;
				continue;
			}
			$projection                      = $this->attribute_options( $attribute );
			$detail                          = array(
				'name'      => $name,
				'label'     => $label,
				'taxonomy'  => $attribute->is_taxonomy(),
				'visible'   => (bool) $attribute->get_visible(),
				'variation' => (bool) $attribute->get_variation(),
				'options'   => $projection['options'],
				'complete'  => $projection['complete'],
			);
			$candidate                       = $context;
			$candidate['attributeDetails'][] = $detail;
			$labels[ $label ]                = isset( $labels[ $label ] ) ? $labels[ $label ] + 1 : 1;
			if ( $labels[ $label ] > 1 ) {
				unset( $candidate['attributes'][ $label ] );
				$complete = false;
			}
			if ( $detail['visible'] && $detail['complete'] && $detail['options'] ) {
				if ( 1 === $labels[ $label ] ) {
					$candidate['attributes'][ $label ] = implode( ', ', $detail['options'] );
				}
			}
			if ( strlen( (string) wp_json_encode( $candidate ) ) > self::MAX_CONTEXT_BYTES ) {
				$complete = false;
				continue;
			}
			$context  = $candidate;
			$complete = $complete && $detail['complete'];
			if ( 'variable' === $type && $detail['variation'] ) {
				$selectors[ $name ] = $projection;
			}
		}
		$context['contextCompleteness']['attributes'] = $complete;
		if ( 'variable' === $type ) {
			$context = $this->variation_context( $product, $context, $selectors );
		} else {
			$context['contextCompleteness']['variations'] = in_array( $type, array( 'simple', 'grouped', 'external' ), true );
		}
		return $context;
	}

	/**
	 * Read the native merchant label without Woo's persistent transient warming.
	 * Only the twenty eligible attributes reach here. Each taxonomy lookup is
	 * bounded by its exact ID and slug in the current blog's table; no registry
	 * or cross-blog cache can supply another attribute's label on a failed read.
	 *
	 * @param WC_Product_Attribute $attribute Eligible public attribute.
	 * @return string Empty when the native definition cannot be established.
	 */
	private function attribute_label( $attribute ) {
		$name = (string) $attribute->get_name();
		if ( ! $attribute->is_taxonomy() ) {
			return self::plain( $name );
		}
		if ( 0 !== strpos( $name, 'pa_' ) || strlen( $name ) > self::MAX_OPTION_BYTES ) {
			return '';
		}
		global $wpdb;
		try {
			// Woo's cached helper can persist a transient during this read-only operation.
			// This prepared current-blog lookup is bounded to twenty exact ID/slug reads.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$definition = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT attribute_id, attribute_name, attribute_label FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_id = %d AND attribute_name = %s LIMIT 1",
					$attribute->get_id(),
					substr( $name, 3 )
				)
			);
		} catch ( Throwable $error ) {
			return '';
		}
		if ( ! $definition || (int) $definition->attribute_id !== $attribute->get_id() || 'pa_' . $definition->attribute_name !== $name ) {
			return '';
		}
		return self::plain( (string) $definition->attribute_label );
	}

	/**
	 * Resolve stored taxonomy options without WC's term-creating convenience
	 * getters. Oversized or unresolved options are omitted, never shortened.
	 *
	 * @param WC_Product_Attribute $attribute Attribute.
	 * @return array Options and selector identities, bounded to fifty entries.
	 */
	private function attribute_options( $attribute ) {
		$raw      = (array) $attribute->get_options();
		$result   = array(
			'options'  => array(),
			'values'   => array(),
			'complete' => count( $raw ) <= self::MAX_OPTIONS,
		);
		$taxonomy = $attribute->is_taxonomy();
		foreach ( array_slice( $raw, 0, self::MAX_OPTIONS ) as $option ) {
			$identity = $option;
			if ( $taxonomy ) {
				$term = is_int( $option ) ? get_term( $option, $attribute->get_name() ) : ( is_string( $option ) ? get_term_by( 'name', $option, $attribute->get_name() ) : false );
				if ( ! $term instanceof WP_Term || is_wp_error( $term ) ) {
					$result['complete'] = false;
					continue;
				}
				$option   = $term->name;
				$identity = $term->slug;
			}
			if ( ! is_string( $option ) && ! is_int( $option ) ) {
				$result['complete'] = false;
				continue;
			}
			$value = self::plain( (string) $option );
			if ( '' === $value || strlen( (string) $option ) > self::MAX_OPTION_BYTES || strlen( (string) $identity ) > self::MAX_OPTION_BYTES ) {
				$result['complete'] = false;
				continue;
			}
			$result['options'][]                    = $value;
			$result['values'][ (string) $identity ] = $value;
		}
		return $result;
	}

	/**
	 * One published ID query with one lookahead. Never traverse all children or
	 * call get_available_variations(), which exposes descriptions/SKUs/quantity.
	 *
	 * @param WC_Product $product   Public parent.
	 * @param array      $context   Attribute projection.
	 * @param array      $selectors Public parent selectors.
	 * @return array
	 */
	private function variation_context( $product, array $context, array $selectors ) {
		// Resolve Woo's configured store through its public loader. Only the
		// exact stock CPT store has the read-only adapter below; subclasses,
		// custom objects and unavailable configuration cannot establish facts.
		// Loading resolves identity only: never call this store's read method.
		try {
			$store = WC_Data_Store::load( 'product-variation' );
			if ( 'WC_Product_Variation_Data_Store_CPT' !== $store->get_current_class_name() ) {
				return $context;
			}
		} catch ( Throwable $error ) {
			return $context;
		}
		$ids = wc_get_products(
			array(
				'type'     => 'variation',
				'status'   => 'publish',
				'parent'   => $product->get_id(),
				'limit'    => self::MAX_VARIATIONS + 1,
				'return'   => 'ids',
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'paginate' => false,
			)
		);
		if ( ! is_array( $ids ) ) {
			return $context;
		}
		$complete = count( $ids ) <= self::MAX_VARIATIONS;
		foreach ( array_slice( $ids, 0, self::MAX_VARIATIONS ) as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post || 'product_variation' !== $post->post_type || (int) $post->post_parent !== $product->get_id() ) {
				$complete = false;
				continue;
			}
			if ( 'publish' !== $post->post_status || '' !== $post->post_password ) {
				continue;
			}
			$variation = $this->read_only_variation( $post );
			if ( ! $variation instanceof WC_Product_Variation ) {
				$complete = false;
				continue;
			}
			// Project published catalog selectors independently of checkout availability.
			// Let stores veto a catalog record without consulting prices or inventory.
			if ( ! $variation->variation_is_active() || ! apply_filters( 'woocommerce_variation_is_visible', true, $id, $post->post_parent, $variation ) || ! apply_filters( 'woocommerce_variation_is_purchasable', true, $variation ) ) {
				continue;
			}
			$stored = $this->variation_selectors( $post->ID );
			if ( null === $stored ) {
				$complete = false;
				continue;
			}
			$raw = array_merge( array_fill_keys( array_keys( $selectors ), '' ), $stored );
			$record = array(
				'id'         => (string) $variation->get_id(),
				'attributes' => array(),
				// Woo normalizes away undeclared stored keys. Keep their presence
				// as an incompleteness signal without transmitting their values.
				'complete'     => $context['contextCompleteness']['attributes'] && ! array_diff_key( $stored, $selectors ) && ! array_diff_key( $selectors, $stored ) && ! array_diff_key( $raw, $selectors ),
			);
			foreach ( $selectors as $name => $selector ) {
				if ( ! array_key_exists( $name, $raw ) || ! is_string( $raw[ $name ] ) ) {
					$record['complete'] = false;
				} elseif ( '' === $raw[ $name ] ) {
					$record['attributes'][ $name ] = null; // Any option, never a concrete combination.
				} elseif ( isset( $selector['values'][ $raw[ $name ] ] ) ) {
					$record['attributes'][ $name ] = $selector['values'][ $raw[ $name ] ];
				} else {
					$record['complete'] = false;
				}
			}
			$candidate                 = $context;
			$candidate['variations'][] = $record;
			if ( strlen( (string) wp_json_encode( $candidate ) ) > self::MAX_CONTEXT_BYTES ) {
				$complete = false;
				continue;
			}
			$context  = $candidate;
			$complete = $complete && $record['complete'];
		}
		$context['contextCompleteness']['variations'] = $complete;
		return $context;
	}

	/**
	 * Build the object passed to merchant visibility filters without loading
	 * commercial metadata or invoking WooCommerce's stale-title repair.
	 *
	 * @param WP_Post $post Published variation already checked against its parent.
	 * @return WC_Product_Variation|null Null when configured storage is unsupported.
	 */
	private function read_only_variation( WP_Post $post ) {
		try {
			// An empty Woo object loads its configured store but reads no product.
			// Recheck identity here in case a filter changed after enumeration.
			$variation = new WC_Product_Variation();
			$store     = $variation->get_data_store();
			if ( ! $store instanceof WC_Data_Store || 'WC_Product_Variation_Data_Store_CPT' !== $store->get_current_class_name() ) {
				return null;
			}
		} catch ( Throwable $error ) {
			return null;
		}
		$variation->set_id( $post->ID );
		$variation->set_parent_id( (int) $post->post_parent );
		$variation->set_status( $post->post_status );
		$variation->set_object_read( true );
		return $variation;
	}

	/** Read selector metadata only. A failed query or duplicate key is ambiguous. */
	private function variation_selectors( $id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_id LIMIT %d", $id, $wpdb->esc_like( 'attribute_' ) . '%', self::MAX_ATTRIBUTES + 1 ), ARRAY_A );
		if ( ! is_array( $rows ) || $wpdb->last_error || count( $rows ) > self::MAX_ATTRIBUTES ) {
			return null;
		}
		$selectors = array();
		foreach ( $rows as $row ) {
			$key = substr( $row['meta_key'], strlen( 'attribute_' ) );
			if ( array_key_exists( $key, $selectors ) ) {
				return null;
			}
			$selectors[ $key ] = $row['meta_value'];
		}
		return $selectors;
	}

	/**
	 * Images on the page: featured image, images in the content and the product gallery.
	 *
	 * @param WP_Post         $post    Post.
	 * @param WC_Product|null $product Product.
	 * @return array[] { attachmentId, alt, url }
	 */
	private function images( WP_Post $post, $product ) {
		$ids   = array();
		$thumb = (int) get_post_thumbnail_id( $post );
		if ( $thumb ) {
			$ids[] = $thumb;
		}
		if ( preg_match_all( '/wp-image-(\d+)/', $post->post_content, $matches ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $matches[1] ) );
		}
		foreach ( $this->blocks( parse_blocks( $post->post_content ) ) as $block ) {
			if ( 'core/image' === $block['blockName'] && ! empty( $block['attrs']['id'] ) ) {
				$ids[] = (int) $block['attrs']['id'];
			}
		}
		if ( $product ) {
			$ids = array_merge( $ids, array_map( 'intval', (array) $product->get_gallery_image_ids( 'edit' ) ) );
		}

		$images = array();
		foreach ( array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, self::MAX_IMAGES ) as $id ) {
			if ( 'attachment' !== get_post_type( $id ) ) {
				continue;
			}
			$raw_alt  = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
			$alt      = self::cut( $raw_alt, self::MAX_FIELD );
			$images[] = array(
				'attachmentId' => $id,
				'alt'          => $alt,
				'url'          => (string) wp_get_attachment_url( $id ),
			);
		}
		return $images;
	}

	/**
	 * Questions and answers from Yoast, Rank Math and core Details blocks.
	 *
	 * @param string $content Post content.
	 * @return array[] { question, answer }
	 */
	public function faq( $content ) {
		return $this->faq_projection( $content )['faq'];
	}

	/**
	 * Attest to the supported stored-block projection without running render
	 * callbacks. Missing, unsupported, clipped or omitted visible pairs cannot
	 * masquerade as a complete empty list. No attestation is persisted globally.
	 *
	 * @param string $content Complete native post/Woo edit-context body.
	 * @return array { faq: array, complete: bool }
	 */
	private function faq_projection( $content ) {
		$items         = array();
		$complete      = true;
		$details_count = 0;
		foreach ( $this->blocks( parse_blocks( $content ) ) as $block ) {
			$attrs = isset( $block['attrs'] ) ? $block['attrs'] : array();
			if ( in_array( $block['blockName'], array( 'yoast/faq-block', 'rank-math/faq-block' ), true ) ) {
				if ( ! isset( $attrs['questions'] ) || ! is_array( $attrs['questions'] ) ) {
					$complete = false;
					continue;
				}
				$is_rank_math = 'rank-math/faq-block' === $block['blockName'];
				foreach ( $attrs['questions'] as $q ) {
					if ( ! is_array( $q ) ) {
						$complete = false;
						continue;
					}
					if ( $is_rank_math && isset( $q['visible'] ) && false === $q['visible'] ) {
						continue;
					}
					if ( $is_rank_math && isset( $q['visible'] ) && true !== $q['visible'] ) {
						$complete = false;
						continue;
					}
					$question = $is_rank_math ? 'title' : 'jsonQuestion';
					$answer   = $is_rank_math ? 'content' : 'jsonAnswer';
					if ( ! isset( $q[ $question ], $q[ $answer ] ) || ! is_string( $q[ $question ] ) || ! is_string( $q[ $answer ] ) ) {
						$complete = false;
						continue;
					}
					$items[] = array( self::plain( $q[ $question ] ), self::plain( $q[ $answer ] ) );
				}
			} elseif ( 'core/details' === $block['blockName'] ) {
				++$details_count;
				$html       = isset( $block['innerHTML'] ) ? $block['innerHTML'] : '';
				$answer     = '';
				$attributes = self::static_faq_attributes();
				// Whole stored wrapper only: comments and unparsed answer markup
				// cannot supply a question or disappear from a completeness proof.
				$safe     = 1 === preg_match( '#\A\s*<details' . $attributes . '>\s*<summary' . $attributes . '>(.*?)</summary\s*>(\s*)</details\s*>\s*\z#is', $html, $summary, PREG_OFFSET_CAPTURE );
				$question = $safe ? $summary[1][0] : '';
				$safe     = $safe && self::static_faq_markup( $question ) && self::static_faq_slots( $block, $html, $summary[2][1], strlen( $summary[2][0] ) );
				foreach ( $block['innerBlocks'] as $inner ) {
					if ( 'core/paragraph' !== $inner['blockName'] || ! empty( $inner['innerBlocks'] ) || ! self::static_faq_markup( $inner['innerHTML'], true ) ) {
						$safe = false;
						break;
					}
					$answer .= ' ' . $inner['innerHTML'];
				}
				if ( ! $safe ) {
					$complete = false;
					continue;
				}
				$items[] = array( self::plain( $question ), self::plain( $answer ) );
			}
		}
		if ( preg_match_all( '#<details\b#i', $content ) > $details_count ) {
			// Classic/unrecognized Details do not establish duplicate-safe source.
			$complete = false;
		}

		$faq = array();
		foreach ( $items as $item ) {
			if ( '' === $item[0] || '' === $item[1] ) {
				$complete = false;
				continue;
			}
			$pair = array(
				'question' => self::cut( $item[0], self::MAX_FIELD ),
				'answer'   => self::cut( $item[1], self::MAX_BODY ),
			);
			if ( $pair['question'] !== $item[0] || $pair['answer'] !== $item[1] ) {
				$complete = false;
			}
			if ( count( $faq ) >= self::MAX_FAQ ) {
				$complete = false;
				continue;
			}
			$faq[] = $pair;
		}
		return array(
			'faq'      => $faq,
			'complete' => $complete,
		);
	}

	/**
	 * Child blocks must occupy only the validated answer region. Flattened
	 * parent HTML alone loses positions inside tags, Summary or the wrapper.
	 *
	 * @param array  $block Native parsed Details block.
	 * @param string $html Validated static parent bytes.
	 * @param int    $start Answer region byte offset.
	 * @param int    $length Answer region byte length.
	 * @return bool Whether every native child slot is accounted for in order.
	 */
	private static function static_faq_slots( $block, $html, $start, $length ) {
		if ( ! isset( $block['innerContent'], $block['innerBlocks'] ) || ! is_array( $block['innerContent'] ) || ! is_array( $block['innerBlocks'] ) ) {
			return false;
		}
		$static = '';
		$slots  = array();
		foreach ( $block['innerContent'] as $chunk ) {
			if ( null === $chunk ) {
				$slots[] = strlen( $static );
			} elseif ( is_string( $chunk ) ) {
				$static .= $chunk;
			} else {
				return false;
			}
		}
		if ( $static !== $html || count( $slots ) !== count( $block['innerBlocks'] ) ) {
			return false;
		}
		foreach ( $slots as $offset ) {
			if ( $offset < $start || $offset > $start + $length ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Quote-aware attributes for the deliberately narrow static FAQ grammar.
	 *
	 * @return string Regex fragment, not an HTML sanitizer or renderer.
	 */
	private static function static_faq_attributes() {
		$attribute = '[a-zA-Z_:][a-zA-Z0-9_:.-]*(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?';
		return '(?:\s+' . $attribute . ')*\s*';
	}

	/**
	 * Accept balanced text formatting, not media, comments or dynamic content.
	 * Avoid newer HTML token APIs so the same contract works on WordPress 6.4.
	 *
	 * @param string $html      Stored summary or paragraph markup.
	 * @param bool   $paragraph Require one enclosing static paragraph.
	 * @return bool
	 */
	private static function static_faq_markup( $html, $paragraph = false ) {
		$pattern = '#(?:<(/?)([a-zA-Z][a-zA-Z0-9-]*)(' . self::static_faq_attributes() . ')(/?)>)|([^<]+)#s';
		if ( ! is_string( $html ) || false === preg_match_all( $pattern, $html, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return false;
		}
		$allowed    = array( 'a', 'abbr', 'b', 'br', 'code', 'del', 'em', 'i', 'mark', 's', 'small', 'span', 'strong', 'sub', 'sup', 'u' );
		$stack      = array();
		$cursor     = 0;
		$paragraphs = 0;
		foreach ( $tokens as $token ) {
			if ( $token[0][1] !== $cursor ) {
				return false;
			}
			$cursor += strlen( $token[0][0] );
			if ( isset( $token[5] ) ) {
				if ( $paragraph && ! $stack && '' !== trim( $token[5][0] ) ) {
					return false;
				}
				continue;
			}
			$name   = strtolower( $token[2][0] );
			$closer = '/' === $token[1][0];
			if ( $closer && ( '' !== trim( $token[3][0] ) || '' !== $token[4][0] ) ) {
				return false;
			}
			if ( 'p' === $name && $paragraph ) {
				if ( ! $closer && ( $stack || $paragraphs ) ) {
					return false;
				}
				$paragraphs += $closer ? 0 : 1;
			} elseif ( ! in_array( $name, $allowed, true ) || ( $paragraph && ! in_array( 'p', $stack, true ) ) ) {
				return false;
			}
			if ( 'br' === $name ) {
				if ( $closer ) {
					return false;
				}
				continue;
			}
			if ( '' !== $token[4][0] ) {
				return false;
			}
			if ( $closer ) {
				if ( array_pop( $stack ) !== $name ) {
					return false;
				}
			} else {
				$stack[] = $name;
			}
		}
		return strlen( $html ) === $cursor && ! $stack && ( ! $paragraph || 1 === $paragraphs );
	}

	/**
	 * JSON-LD already on the page from the content, plus schema Beacon was approved to add.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private function existing_schema( WP_Post $post ) {
		$parts = array();
		if ( preg_match_all( '#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $post->post_content, $matches ) ) {
			foreach ( $matches[1] as $json ) {
				$parts[] = trim( $json );
			}
		}
		$approved = get_post_meta( $post->ID, '_beacon_schema', true );
		if ( is_array( $approved ) && ! empty( $approved ) ) {
			$parts[] = (string) wp_json_encode( array_values( $approved ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		if ( ! $parts ) {
			return '';
		}
		$nodes = array();
		foreach ( $parts as $part ) {
			$document = json_decode( $part, true, 32 );
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $document ) ) {
				// Keep malformed merchant source verbatim; do not silently remove it
				// to create the appearance of a supported, preservation-safe graph.
				return implode( "\n", $parts );
			}
			if ( isset( $document['@graph'] ) && is_array( $document['@graph'] )
				&& ! array_diff( array_keys( $document ), array( '@context', '@graph' ) )
				&& ( ! isset( $document['@context'] ) || 'https://schema.org' === $document['@context'] )
				&& ( ! $document['@graph'] || array_keys( $document['@graph'] ) === range( 0, count( $document['@graph'] ) - 1 ) ) ) {
				$nodes = array_merge( $nodes, $document['@graph'] );
			} elseif ( ! $document || array_keys( $document ) === range( 0, count( $document ) - 1 ) ) {
				$nodes = array_merge( $nodes, $document );
			} else {
				// Retain arbitrary node types, scoped contexts and graph metadata as
				// complete objects. The producer must explicitly refuse unsupported
				// rewrites rather than losing merchant data during this projection.
				$nodes[] = $document;
			}
		}
		return (string) wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => $nodes,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * Flatten nested blocks.
	 *
	 * @param array $blocks Blocks.
	 * @return array
	 */
	private function blocks( array $blocks ) {
		$flat = array();
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			$flat[] = $block;
			if ( ! empty( $block['innerBlocks'] ) ) {
				$flat = array_merge( $flat, $this->blocks( $block['innerBlocks'] ) );
			}
		}
		return $flat;
	}

	/**
	 * Plain text from HTML.
	 *
	 * @param mixed $html HTML.
	 * @return string
	 */
	private static function plain( $html ) {
		if ( ! is_string( $html ) ) {
			return '';
		}
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Shorten a string to at most $max bytes without splitting a UTF-8 character.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Byte limit.
	 * @return string
	 */
	public static function cut( $value, $max ) {
		$value = (string) $value;
		if ( strlen( $value ) <= $max ) {
			return $value;
		}
		$value = substr( $value, 0, $max );
		$len   = strlen( $value );
		$limit = min( 3, $len );
		// Drop a trailing partial multi-byte sequence.
		for ( $i = 1; $i <= $limit; $i++ ) {
			$byte = ord( $value[ $len - $i ] );
			if ( ( $byte & 0xC0 ) === 0x80 ) {
				continue; // Continuation byte: keep looking for the lead byte.
			}
			if ( $byte >= 0xC0 ) {
				$needed = $byte >= 0xF0 ? 4 : ( $byte >= 0xE0 ? 3 : 2 );
				if ( $needed > $i ) {
					$value = substr( $value, 0, $len - $i );
				}
			}
			break;
		}
		return $value;
	}

	/**
	 * Recursively sort associative keys so equal content always hashes the same.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function canonical( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $k => $v ) {
			$value[ $k ] = self::canonical( $v );
		}
		return $value;
	}
}
