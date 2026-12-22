<?php
/**
 * Structured data Beacon was approved to add.
 *
 * Output only happens after a reviewer applies a structured-data change.
 *
 * Supported SEO providers and WooCommerce own their native graphs.
 * Only use the standalone head fallback when no SEO provider is active.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Structured data output.
 */
class Beacon_Schema {

	const META  = '_beacon_schema';
	const TYPES = array( 'FAQPage', 'Product', 'Organization' );

	/**
	 * Product properties Beacon may add, each checked against the page.
	 */
	const PRODUCT_PROPS = array( 'name', 'description', 'sku', 'mpn', 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14', 'brand', 'color', 'material', 'category', 'model' );

	/**
	 * Visible text per post for this request.
	 *
	 * @var array
	 */
	private $visible = array();

	/**
	 * Guard against rendering content inside itself.
	 *
	 * @var bool
	 */
	private $rendering = false;

	/**
	 * Forget per-request caches.
	 */
	public function reset() {
		$this->visible = array();
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'print_head' ), 20 );
		add_filter( 'pre_get_document_title', array( $this, 'document_title' ), 20 );
		add_filter( 'wpseo_schema_graph', array( $this, 'organization_graph' ), 99 );
		add_filter( 'aioseo_schema_output', array( $this, 'native_graph' ), 99 );
		add_filter( 'seopress_schemas_graph', array( $this, 'native_graph' ), 99 );
		add_filter( 'seopress_schemas_website', array( $this, 'seopress_website' ), 99 );
		add_filter( 'seopress_schemas_organization_html', array( $this, 'seopress_organization' ), 99 );
		add_filter( 'the_seo_framework_schema_graph_data', array( $this, 'native_graph' ), 99, 2 );
		add_filter( 'wpseo_schema_graph_pieces', array( $this, 'yoast_pieces' ), 20, 2 );
		add_filter( 'rank_math/json_ld', array( $this, 'rank_math_json_ld' ), 99, 2 );
		add_filter( 'woocommerce_structured_data_product', array( $this, 'woocommerce_product' ), 20, 2 );
		add_action( 'save_post', array( $this, 'forget_visible' ) );
	}

	/**
	 * Forget a post's cached visible text after it is saved.
	 *
	 * @param int $post_id Post ID.
	 */
	public function forget_visible( $post_id ) {
		unset( $this->visible[ (int) $post_id ] );
	}

	/**
	 * Check a proposed structured-data change against the page.
	 *
	 * @param int    $post_id Post.
	 * @param string $json    Proposed JSON.
	 * @return array|WP_Error Supported node map, dropped facts and receipt JSON.
	 */
	public function validate_json( $post_id, $json ) {
		$decoded = $this->decode_proposal( $post_id, $json );
		if ( is_wp_error( $decoded ) ) {
			return $decoded; }
		$post = get_post( $post_id );
		unset( $this->visible[ (int) $post_id ] );
		$nodes   = array();
		$dropped = array();
		foreach ( $decoded['nodes'] as $data ) {
			$type = $data['@type'];
			if ( $decoded['graph'] || 'Organization' === $type ) {
				$checked = $this->ground_graph_node( $post, $data );
				if ( is_wp_error( $checked ) ) {
					return $checked; }
				$nodes[ $type ] = $checked;
			} else {
				// Preserve the existing single-node review behavior: explicitly show
				// dropped facts. Graph documents instead require complete fidelity.
				$checked = $this->validate( $post, $data );
				if ( null === $checked['node'] ) {
					return $this->schema_error( 'beacon_schema_not_on_page' ); }
				$nodes[ $type ] = $checked['node'];
				$dropped        = $checked['dropped'];
			}
		}
		return array(
			'nodes'     => $nodes,
			'dropped'   => $dropped,
			'graph'     => $decoded['graph'],
			'canonical' => $decoded['graph'] || isset( $nodes['Organization'] ) ? (string) $json : (string) wp_json_encode( reset( $nodes ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
		);
	}

	/**
	 * Admit supported document structure without claiming its facts are grounded.
	 *
	 * @param int    $post_id Source post ID.
	 * @param string $json Proposed JSON document.
	 * @return array|WP_Error Nodes and graph/legacy shape.
	 */
	public function decode_proposal( $post_id, $json ) {
		if ( ! is_string( $json ) || strlen( $json ) > Beacon_Snapshot::MAX_BODY ) {
			return $this->schema_error(); }
		$data = json_decode( $json, true, 32 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
			return $this->schema_error(); }
		$graph = ! isset( $data['@type'] );
		if ( isset( $data['@graph'] ) ) {
			if ( array_diff( array_keys( $data ), array( '@context', '@graph' ) ) || ( isset( $data['@context'] ) && 'https://schema.org' !== $data['@context'] ) ) {
				return $this->schema_error(); }
			$nodes = $data['@graph'];
		} else {
			$nodes = $graph ? $data : array( $data );
		}
		if ( ! is_array( $nodes ) || ! $nodes || count( $nodes ) > 20 || array_keys( $nodes ) !== range( 0, count( $nodes ) - 1 ) ) {
			return $this->schema_error(); }
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return $this->schema_error(); }
		$types = array();
		foreach ( $nodes as $node ) {
			$type = is_array( $node ) ? ( $node['@type'] ?? null ) : null;
			if ( ! is_string( $type ) || ! in_array( $type, self::TYPES, true ) || isset( $types[ $type ] ) || ( 'Product' === $type && ( 'product' !== $post->post_type || ! beacon_has_woocommerce() ) ) ) {
				return $this->schema_error(); }
			if ( $graph && 'Product' === $type && ( ! is_string( $node['name'] ?? null ) || '' === trim( $node['name'] ) ) ) {
				return $this->schema_error(); }
			$types[ $type ] = true;
		}
		return array(
			'nodes' => $nodes,
			'graph' => $graph,
		);
	}

	/**
	 * A refusal is visible, durable and never a claim of partial preservation.
	 *
	 * @param string $code Refusal code.
	 * @return WP_Error
	 */
	private function schema_error( $code = 'beacon_schema_invalid' ) {
		return new WP_Error( $code, __( 'This structured data could not be preserved and verified against the page. No structured-data write was made.', 'mantar-beacon-answer-readiness' ), array( 'status' => 422 ) );
	}

	/**
	 * A conservative graph rewrite must preserve exact existing facts. Arrays
	 * may reorder, but each old fact consumes a distinct matching new entry.
	 *
	 * @param mixed $before Existing structured value.
	 * @param mixed $after Proposed structured value.
	 * @param int   $depth Bounded recursive depth.
	 * @return bool Whether every existing fact survives.
	 */
	public function preserves_structure( $before, $after, $depth = 0 ) {
		if ( $depth > 12 ) {
			return false;
		}
		if ( ! is_array( $before ) ) {
			return $before === $after;
		}
		if ( ! is_array( $after ) || count( $before ) > 2000 || count( $after ) > 2000 ) {
			return false;
		}
		$before_list = ! $before || array_keys( $before ) === range( 0, count( $before ) - 1 );
		$after_list  = ! $after || array_keys( $after ) === range( 0, count( $after ) - 1 );
		if ( $before_list !== $after_list ) {
			return false;
		}
		if ( $before_list ) {
			$available = $after;
			foreach ( $before as $value ) {
				$matched = false;
				foreach ( $available as $index => $candidate ) {
					if ( $this->preserves_structure( $value, $candidate, $depth + 1 ) ) {
						unset( $available[ $index ] );
						$matched = true;
						break;
					}
				}
				if ( ! $matched ) {
					return false;
				}
			}
			return true;
		}
		foreach ( $before as $key => $value ) {
			if ( ! array_key_exists( $key, $after ) || ! $this->preserves_structure( $value, $after[ $key ], $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Verify every property of a supported producer node; never silently trim it.
	 *
	 * @param WP_Post $post Source post.
	 * @param array   $node Proposed node.
	 * @return array|WP_Error Exact grounded node or refusal.
	 */
	private function ground_graph_node( WP_Post $post, array $node ) {
		if ( 'Organization' === ( $node['@type'] ?? '' ) ) {
			return $this->ground_organization( $post, $node );
		}
		$visible = $this->visible_text( $post );
		if ( 'FAQPage' === ( $node['@type'] ?? '' ) ) {
			$entities = $node['mainEntity'] ?? null;
			if ( array_diff( array_keys( $node ), array( '@type', 'mainEntity' ) ) || ! is_array( $entities ) || ! $entities || count( $entities ) > 20 || array_keys( $entities ) !== range( 0, count( $entities ) - 1 ) ) {
				return $this->schema_error(); }
			foreach ( $entities as $entity ) {
				$answer = is_array( $entity ) ? ( $entity['acceptedAnswer'] ?? null ) : null;
				if ( ! is_array( $entity ) || array_diff( array_keys( $entity ), array( '@type', 'name', 'acceptedAnswer' ) ) || 'Question' !== ( $entity['@type'] ?? '' ) || ! is_string( $entity['name'] ?? null ) || ! is_array( $answer ) || array_diff( array_keys( $answer ), array( '@type', 'text' ) ) || 'Answer' !== ( $answer['@type'] ?? '' ) || ! is_string( $answer['text'] ?? null ) ) {
					return $this->schema_error(); }
				if ( ! self::is_visible( $entity['name'], $visible ) || ! self::is_visible( $answer['text'], $visible ) ) {
					return $this->schema_error( 'beacon_schema_not_on_page' ); }
			}
			return $node;
		}
		if ( 'Product' !== ( $node['@type'] ?? '' ) || 'product' !== $post->post_type || ! beacon_has_woocommerce() ) {
			return $this->schema_error(); }
		$product = wc_get_product( $post->ID );
		// Legacy single-node approvals may enrich only a brand or material. The
		// graph admission above requires its authored Product name, while render
		// validation must not fabricate one or suppress those older enrichments.
		if ( ! $product || count( $node ) < 2 ) {
			return $this->schema_error( 'beacon_schema_not_on_page' ); }
		$allowed = array_merge( array( '@type', 'image', 'sameAs', 'additionalProperty' ), self::PRODUCT_PROPS );
		if ( array_diff( array_keys( $node ), $allowed ) ) {
			return $this->schema_error(); }
		foreach ( $node as $key => $value ) {
			if ( '@type' === $key ) {
				continue; }
			if ( 'image' === $key || 'sameAs' === $key ) {
				if ( ! $this->ground_urls( $post, $key, $value ) ) {
					return $this->schema_error( 'beacon_schema_not_on_page' ); }
			} elseif ( 'additionalProperty' === $key ) {
				if ( ! is_array( $value ) || ! $value || count( $value ) > 50 || array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
					return $this->schema_error(); }
				foreach ( $value as $property ) {
					if ( ! is_array( $property ) || array_diff( array_keys( $property ), array( '@type', 'name', 'value' ) ) || 'PropertyValue' !== ( $property['@type'] ?? '' ) || ! is_string( $property['name'] ?? null ) || ! isset( $property['value'] ) || ! is_scalar( $property['value'] ) ) {
						return $this->schema_error(); }
					$text = is_bool( $property['value'] ) ? ( $property['value'] ? 'true' : 'false' ) : (string) $property['value'];
					if ( ! self::is_visible( $property['name'], $visible ) || ! self::is_visible( $text, $visible ) ) {
						return $this->schema_error( 'beacon_schema_not_on_page' ); }
				}
			} else {
				if ( 'brand' === $key && is_array( $value ) ) {
					if ( array_diff( array_keys( $value ), array( '@type', 'name' ) ) || 'Brand' !== ( $value['@type'] ?? '' ) ) {
						return $this->schema_error(); }
					$value = $value['name'] ?? null;
				}
				if ( ! is_string( $value ) || ! self::is_visible( $value, $visible ) || ( 'sku' === $key && $product->get_sku( 'edit' ) !== $value ) ) {
					return $this->schema_error( 'beacon_schema_not_on_page' ); }
			}
		}
		return $node;
	}

	/**
	 * Bind URLs to actual image or anchor elements, never JSON-LD marker text.
	 *
	 * @param WP_Post $post Source post.
	 * @param string  $kind image or sameAs.
	 * @param mixed   $urls Proposed URL list.
	 * @return bool
	 */
	private function ground_urls( WP_Post $post, $kind, $urls ) {
		if ( ! is_array( $urls ) || ! $urls || count( $urls ) > 50 || array_keys( $urls ) !== range( 0, count( $urls ) - 1 ) ) {
			return false; }
		$known = array();
		$tags  = new WP_HTML_Tag_Processor( $this->rendered_content( $post ) );
		while ( $tags->next_tag( 'image' === $kind ? 'IMG' : 'A' ) ) {
			$url = $tags->get_attribute( 'image' === $kind ? 'src' : 'href' );
			if ( is_string( $url ) ) {
				$known[] = $url; }
		}
		if ( 'image' === $kind ) {
			foreach ( beacon()->snapshot->fields( $post )['images'] as $image ) {
				$known[] = $image['url']; }
		}
		foreach ( $urls as $url ) {
			if ( ! is_string( $url ) ) {
				return false; }
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ! in_array( $url, $known, true ) ) {
				return false; }
		}
		return true;
	}

	/**
	 * Keep only values that appear on the page.
	 *
	 * @param WP_Post $post Post.
	 * @param array   $data Schema node.
	 * @return array { node: array|null, dropped: string[] }
	 */
	public function validate( WP_Post $post, array $data ) {
		$visible = $this->visible_text( $post );
		$dropped = array();

		if ( 'FAQPage' === $data['@type'] ) {
			$kept     = array();
			$entities = isset( $data['mainEntity'] ) && is_array( $data['mainEntity'] ) ? $data['mainEntity'] : array();
			foreach ( $entities as $entity ) {
				$question = is_array( $entity ) && isset( $entity['name'] ) && is_string( $entity['name'] ) ? trim( wp_strip_all_tags( $entity['name'] ) ) : '';
				$answer   = is_array( $entity ) && isset( $entity['acceptedAnswer']['text'] ) && is_string( $entity['acceptedAnswer']['text'] ) ? trim( wp_strip_all_tags( $entity['acceptedAnswer']['text'] ) ) : '';
				if ( self::is_visible( $question, $visible ) && self::is_visible( $answer, $visible ) ) {
					$kept[] = array(
						'@type'          => 'Question',
						'name'           => $question,
						'acceptedAnswer' => array(
							'@type' => 'Answer',
							'text'  => $answer,
						),
					);
				} elseif ( '' !== $question ) {
					$dropped[] = $question;
				}
			}
			return array(
				'node'    => $kept ? array(
					'@type'      => 'FAQPage',
					'mainEntity' => $kept,
				) : null,
				'dropped' => $dropped,
			);
		}

		$node = array( '@type' => 'Product' );
		foreach ( $data as $key => $value ) {
			if ( '@type' === $key ) {
				continue;
			}
			if ( ! in_array( $key, self::PRODUCT_PROPS, true ) ) {
				$dropped[] = (string) $key;
				continue;
			}
			if ( 'brand' === $key && is_array( $value ) ) {
				$value = isset( $value['name'] ) ? $value['name'] : '';
			}
			$text = is_scalar( $value ) ? trim( wp_strip_all_tags( (string) $value ) ) : '';
			if ( ! self::is_visible( $text, $visible ) ) {
				$dropped[] = (string) $key;
				continue;
			}
			$node[ $key ] = 'brand' === $key ? array(
				'@type' => 'Brand',
				'name'  => $text,
			) : $text;
		}
		return array(
			'node'    => count( $node ) > 1 ? $node : null,
			'dropped' => $dropped,
		);
	}

	/**
	 * Admit the canonical homepage identity and only facts WordPress can corroborate.
	 * A review applies the complete business node or leaves the previous graph alone.
	 *
	 * @param WP_Post $post Homepage being reviewed.
	 * @param array   $node Proposed organization.
	 * @return array|WP_Error Grounded node or refusal.
	 */
	private function ground_organization( WP_Post $post, array $node ) {
		$home = trailingslashit( home_url( '/' ) );
		if ( ! beacon()->snapshot->is_eligible( $post ) || 'https' !== wp_parse_url( $home, PHP_URL_SCHEME ) || ( $node['url'] ?? null ) !== $home
			|| ( $node['@id'] ?? null ) !== ( $home . '#organization' ) || 'https://schema.org' !== ( $node['@context'] ?? 'https://schema.org' )
			|| array_diff( array_keys( $node ), array( '@type', '@context', '@id', 'name', 'url', 'description', 'logo', 'sameAs', 'contactPoint' ) ) ) {
			return $this->schema_error();
		}
		$visible = $this->visible_text( $post );
		$name    = $node['name'] ?? null;
		if ( ! is_string( $name ) || '' === trim( $name ) || ( self::normalize( $name ) !== self::normalize( get_bloginfo( 'name' ) ) && ! self::is_visible( $name, $visible ) ) ) {
			return $this->schema_error( 'beacon_schema_not_on_page' );
		}
		if ( array_key_exists( 'description', $node ) && ( ! is_string( $node['description'] ) || ! self::is_visible( $node['description'], $visible ) ) ) {
			return $this->schema_error( 'beacon_schema_not_on_page' );
		}
		if ( array_key_exists( 'logo', $node ) ) {
			$logo      = $node['logo'];
			$site_logo = wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'full' );
			if ( ! is_string( $logo ) || 'https' !== wp_parse_url( $logo, PHP_URL_SCHEME ) || ( $logo !== $site_logo && ! $this->ground_urls( $post, 'image', array( $logo ) ) ) ) {
				return $this->schema_error( 'beacon_schema_not_on_page' );
			}
		}
		if ( array_key_exists( 'sameAs', $node ) && ( ! is_array( $node['sameAs'] ) || ! $node['sameAs'] || count( $node['sameAs'] ) > 32
			|| array_keys( $node['sameAs'] ) !== range( 0, count( $node['sameAs'] ) - 1 ) || ! $this->ground_urls( $post, 'link', $node['sameAs'] ) ) ) {
			return $this->schema_error( 'beacon_schema_not_on_page' );
		}
		if ( array_key_exists( 'contactPoint', $node ) ) {
			$contact = $node['contactPoint'];
			if ( ! is_array( $contact ) || array_diff( array_keys( $contact ), array( '@type', 'contactType', 'email' ) )
				|| 'ContactPoint' !== ( $contact['@type'] ?? null ) || 'customer support' !== ( $contact['contactType'] ?? null )
				|| ! is_string( $contact['email'] ?? null ) || ! is_email( $contact['email'] ) || ! self::is_visible( $contact['email'], $visible ) ) {
				return $this->schema_error( 'beacon_schema_not_on_page' );
			}
		}
		return $node;
	}

	/**
	 * Check only the approved node the current renderer needs.
	 *
	 * @param WP_Post $post Current page.
	 * @param string  $type Requested schema type.
	 * @return array|null Grounded node, if available.
	 */
	private function approved_node( WP_Post $post, $type ) {
		$map  = get_post_meta( $post->ID, self::META, true );
		$node = is_array( $map ) ? ( $map[ $type ] ?? null ) : null;
		if ( ! is_array( $node ) ) {
			return null;
		}
		$node['@type'] = $type;
		$checked       = $this->ground_graph_node( $post, $node );
		return is_wp_error( $checked ) ? null : $checked;
	}

	/**
	 * Add the reviewed homepage entity without replacing native facts or unrelated nodes.
	 *
	 * @param mixed $graph Native graph.
	 * @param bool  $keyed Whether the graph uses keyed nodes.
	 * @return mixed Graph with the reviewed entity when appropriate.
	 */
	public function organization_graph( $graph, $keyed = false ) {
		$post = $this->current_post();
		if ( ! $post || ! is_array( $graph ) ) {
			return $graph;
		}
		$node = $this->approved_node( $post, 'Organization' );
		if ( ! $node ) {
			return $graph;
		}
		unset( $node['@context'] ); // The enclosing native graph supplies the Schema.org context.
		foreach ( $graph as $key => $entity ) {
			if ( ! is_array( $entity ) ) {
				continue;
			}
			if ( ( $entity['@id'] ?? null ) !== $node['@id'] ) {
				if ( ( $entity['url'] ?? null ) === $node['url'] && in_array( 'Organization', (array) ( $entity['@type'] ?? array() ), true ) ) {
					return $graph; // The site's own plugin already identifies this business under another ID.
				}
				continue;
			}
			if ( in_array( 'Organization', (array) ( $entity['@type'] ?? array() ), true ) ) {
				$graph[ $key ] = $entity + $node;
			}
			return $graph;
		}
		if ( ! $keyed ) {
			$graph[] = $node;
		} elseif ( ! isset( $graph['BeaconOrganization'] ) ) {
			$graph['BeaconOrganization'] = $node;
		}
		return $graph;
	}

	/**
	 * The approved nodes for a post, re-checked against the page as it is now.
	 *
	 * @param WP_Post $post Post.
	 * @return array Keyed by @type.
	 */
	public function nodes( WP_Post $post ) {
		$approved = get_post_meta( $post->ID, self::META, true );
		if ( ! is_array( $approved ) ) {
			return array();
		}
		$nodes = array();
		foreach ( $approved as $type => $node ) {
			if ( ! is_array( $node ) || ! in_array( $type, self::TYPES, true ) ) {
				continue;
			}
			$node['@type'] = $type;
			$checked       = $this->ground_graph_node( $post, $node );
			if ( ! is_wp_error( $checked ) ) {
				$nodes[ $type ] = $checked;
			}
		}
		return $nodes;
	}

	/**
	 * The singular, published post being viewed, or null.
	 *
	 * @return WP_Post|null
	 */
	public function current_post() {
		if ( ! is_singular() ) {
			return null;
		}
		$post = get_queried_object();
		return $post instanceof WP_Post && beacon()->snapshot->is_eligible( $post ) ? $post : null;
	}

	/**
	 * Whether the page already has FAQ markup of its own.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public function page_has_faq( WP_Post $post ) {
		if ( has_block( 'yoast/faq-block', $post ) || has_block( 'rank-math/faq-block', $post ) ) {
			return true;
		}
		if ( preg_match_all( '#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $post->post_content, $matches ) ) {
			foreach ( $matches[1] as $json ) {
				if ( preg_match( '/"@type"\s*:\s*(\[[^\]]*)?"FAQPage"/', $json ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The FAQ node to output for a post, or null.
	 *
	 * @param WP_Post $post Post.
	 * @return array|null
	 */
	public function faq_node( WP_Post $post ) {
		if ( $this->page_has_faq( $post ) ) {
			return null;
		}
		$node = $this->approved_node( $post, 'FAQPage' );
		if ( ! $node ) {
			return null;
		}
		$node['@id'] = get_permalink( $post ) . '#beacon-faq';
		return $node;
	}

	/** Add only missing, grounded entities to an existing sequential graph. */
	public function native_graph( $graph, $args = null ) {
		$post = $this->current_post();
		if ( ! is_array( $graph ) || ! $post || ( is_array( $args ) && ! empty( $args['id'] ) && (int) $args['id'] !== $post->ID ) ) {
			return $graph;
		}
		$has_faq = false;
		foreach ( $graph as $key => $entity ) {
			$types = (array) ( $entity['@type'] ?? array() );
			if ( in_array( 'FAQPage', $types, true ) ) {
				$has_faq = true;
			}
			if ( in_array( 'Product', $types, true ) ) {
				$graph[ $key ] = $this->merge_product( $entity, $post );
			}
		}
		if ( ! $has_faq ) {
			$faq = $this->faq_node( $post );
			if ( $faq ) {
				$graph[] = $faq;
			}
		}
		return beacon()->breadcrumbs->graph( $this->organization_graph( $graph ) );
	}

	/** Add approved homepage facts to the legacy standalone WebSite node. */
	public function seopress_website( $entity ) {
		if ( ! is_array( $entity ) || empty( $entity['@type'] ) || ! $this->current_post() ) {
			return $entity;
		}
		$collector = function_exists( 'seopress_get_service' ) ? seopress_get_service( 'SchemaGraph' ) : null;
		if ( is_callable( array( $collector, 'is_enabled' ) ) && $collector->is_enabled() ) {
			return $entity;
		}
		$context = $entity['@context'] ?? 'https://schema.org';
		unset( $entity['@context'] );
		return array( '@context' => $context, '@graph' => $this->native_graph( array( $entity ) ) );
	}

	/** Legacy SEOPress serializes its homepage entity before offering this filter. */
	public function seopress_organization( $json ) {
		if ( ! is_string( $json ) || ! $this->current_post() ) {
			return $json;
		}
		$entity = json_decode( $json, true );
		if ( ! is_array( $entity ) || empty( $entity['@type'] ) || isset( $entity['@graph'] ) ) {
			return $json;
		}
		// The collector accepts native nodes and calls native_graph on its complete list.
		if ( function_exists( 'seopress_get_service' ) ) {
			$collector = seopress_get_service( 'SchemaGraph' );
			if ( is_object( $collector ) && is_callable( array( $collector, 'is_enabled' ) ) && $collector->is_enabled() ) {
				return $json;
			}
		}
		$context = $entity['@context'] ?? 'https://schema.org';
		unset( $entity['@context'] );
		$output = wp_json_encode( array( '@context' => $context, '@graph' => $this->native_graph( array( $entity ) ) ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );
		return false === $output ? $json : $output;
	}

	/**
	 * Print approved structured data and the fallback meta description.
	 *
	 * Yoast SEO and Rank Math carry the approved nodes inside their own graphs.
	 */
	public function print_head() {
		$post   = $this->current_post();
		$active = beacon()->seo->active();
		if ( ! $post || 'none' !== $active ) {
			return;
		}

		$description = (string) get_post_meta( $post->ID, '_beacon_meta_description', true );
		if ( '' !== $description ) {
			$tag = sprintf( '<meta name="description" content="%s" />' . "\n", esc_attr( wp_strip_all_tags( $description ) ) );
			echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute escaped above.
		}

		// WooCommerce publishes a Product graph in the footer. Native adapters
		// enrich the owning graph on those pages.
		if ( 'product' === $post->post_type ) {
			return;
		}
		$nodes = array();
		$faq = $this->faq_node( $post );
		if ( $faq ) {
			$faq['url'] = get_permalink( $post );
			$nodes[] = $faq;
		}
		$organization = $this->approved_node( $post, 'Organization' );
		if ( $organization && ! self::has_json_ld_type( $post->post_content, 'Organization' ) ) {
			unset( $organization['@context'] );
			$nodes[] = $organization;
		}
		if ( doing_action( 'wp_head' ) && ! self::has_json_ld_type( $post->post_content, 'BreadcrumbList' ) ) {
			$nodes = beacon()->breadcrumbs->graph( $nodes );
		}
		if ( ! $nodes || preg_match( '#<script[^>]+type\s*=\s*["\']application/ld\+json["\']#i', $post->post_content ) ) {
			return;
		}
		$graph = array( '@context' => 'https://schema.org', '@graph' => $nodes );
		echo '<script type="application/ld+json" class="beacon-schema">' . wp_json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Tag-escaped JSON.
	}

	/**
	 * Whether markup carries a JSON-LD node of a type.
	 *
	 * @param string $html Markup.
	 * @param string $type Schema.org type.
	 * @return bool
	 */
	private static function has_json_ld_type( $html, $type ) {
		if ( ! preg_match_all( '#<script[^>]+type\s*=\s*["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $matches ) ) {
			return false;
		}
		$pattern = '/"@type"\s*:\s*(\[[^\]]*)?"' . preg_quote( $type, '/' ) . '"/';
		foreach ( $matches[1] as $json ) {
			if ( ! preg_match( $pattern, $json ) ) {
				continue;
			}
			if ( 'Organization' !== $type || self::has_home_organization( $json ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A separately identified sponsor or partner can share a page with the site's own business.
	 *
	 * @param string $json Existing JSON-LD.
	 * @return bool Whether the home organization is present or cannot be identified safely.
	 */
	private static function has_home_organization( $json ) {
		$data = json_decode( $json, true, 32 );
		if ( ! is_array( $data ) ) {
			return true; // Keep the site's existing output when its owner cannot be identified.
		}
		$home  = trailingslashit( home_url( '/' ) );
		$nodes = $data['@graph'] ?? ( isset( $data[0] ) ? $data : array( $data ) );
		foreach ( (array) $nodes as $node ) {
			if ( ! is_array( $node ) || ! in_array( 'Organization', (array) ( $node['@type'] ?? array() ), true ) ) {
				continue;
			}
			$url = $node['url'] ?? null;
			$id  = $node['@id'] ?? null;
			if ( $id === $home . '#organization' || ( is_string( $url ) && trailingslashit( $url ) === $home ) || ( ! $id && ! $url ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The approved SEO title, when no SEO plugin handles titles.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public function document_title( $title ) {
		$post = $this->current_post();
		if ( ! $post || 'none' !== beacon()->seo->active() ) {
			return $title;
		}
		$seo_title = (string) get_post_meta( $post->ID, '_beacon_seo_title', true );
		return '' === $seo_title ? $title : wp_strip_all_tags( $seo_title );
	}

	/**
	 * Yoast SEO: add Beacon's FAQ as a piece of Yoast's graph.
	 *
	 * @param array  $pieces  Graph pieces.
	 * @param object $context Yoast's meta tags context.
	 * @return array
	 */
	public function yoast_pieces( $pieces, $context ) {
		if ( 'yoast' !== beacon()->seo->active() || ! class_exists( 'Yoast\WP\SEO\Generators\Schema\Abstract_Schema_Piece' ) ) {
			return $pieces;
		}
		require_once BEACON_PLUGIN_DIR . 'includes/class-beacon-yoast-schema-piece.php';
		$pieces   = is_array( $pieces ) ? $pieces : array();
		$pieces[] = new Beacon_Yoast_Schema_Piece( $context );
		return $pieces;
	}

	/**
	 * Rank Math: add Beacon's FAQ to Rank Math's graph and merge product properties.
	 *
	 * @param array $data   Rank Math's entities.
	 * @param mixed $jsonld Rank Math's JsonLD instance.
	 * @return array
	 */
	public function rank_math_json_ld( $data, $jsonld = null ) {
		unset( $jsonld );
		$post = $this->current_post();
		if ( ! is_array( $data ) || ! $post || 'rankmath' !== beacon()->seo->active() ) {
			return $data;
		}
		$has_faq = false;
		foreach ( $data as $key => $entity ) {
			$types = is_array( $entity ) && isset( $entity['@type'] ) ? (array) $entity['@type'] : array();
			if ( in_array( 'FAQPage', $types, true ) ) {
				$has_faq = true;
			}
			if ( in_array( 'Product', $types, true ) ) {
				$data[ $key ] = $this->merge_product( $entity, $post );
			}
		}
		if ( ! $has_faq ) {
			$faq = $this->faq_node( $post );
			if ( $faq ) {
				$data['BeaconFAQPage'] = $faq;
			}
		}
		return $this->organization_graph( $data, true );
	}

	/**
	 * WooCommerce: merge approved product properties into WooCommerce's Product.
	 *
	 * @param array      $markup  WooCommerce's product markup.
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public function woocommerce_product( $markup, $product ) {
		if ( ! is_array( $markup ) || ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return $markup;
		}
		$post = get_post( $product->get_id() );
		if ( ! $post || ! beacon()->snapshot->is_eligible( $post ) ) {
			return $markup;
		}
		return $this->merge_product( $markup, $post );
	}

	/**
	 * Merge approved, visible product properties into an existing Product entity.
	 *
	 * @param array   $entity Existing entity.
	 * @param WP_Post $post   Product post.
	 * @return array
	 */
	private function merge_product( array $entity, WP_Post $post ) {
		$nodes = $this->nodes( $post );
		if ( empty( $nodes['Product'] ) ) {
			return $entity;
		}
		foreach ( $nodes['Product'] as $key => $value ) {
			if ( '@type' !== $key ) {
				$entity[ $key ] = isset( $entity[ $key ] ) ? $this->merge_native_value( $entity[ $key ], $value ) : $value;
			}
		}
		return $entity;
	}

	/**
	 * Enrich native Brand/Offer objects without deleting their IDs, availability,
	 * URLs or other renderer-owned facts. Native lists keep every existing entry.
	 * Incompatible object/list shapes stay native rather than collapsing variants.
	 *
	 * @param mixed $native Native renderer's value.
	 * @param mixed $approved Grounded approved value.
	 * @return mixed Merged value.
	 */
	private function merge_native_value( $native, $approved ) {
		if ( ! is_array( $native ) || ! is_array( $approved ) ) {
			return is_array( $native ) || is_array( $approved ) ? $native : $approved;
		}
		$native_list   = ! $native || array_keys( $native ) === range( 0, count( $native ) - 1 );
		$approved_list = ! $approved || array_keys( $approved ) === range( 0, count( $approved ) - 1 );
		if ( $native_list !== $approved_list ) {
			return $native;
		}
		foreach ( $approved as $key => $value ) {
			if ( $native_list ) {
				if ( ! in_array( $value, $native, true ) ) {
					$native[] = $value;
				}
			} else {
				$native[ $key ] = array_key_exists( $key, $native ) ? $this->merge_native_value( $native[ $key ], $value ) : $value;
			}
		}
		return $native;
	}

	/**
	 * What a visitor can read on the page, normalised for matching.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public function visible_text( WP_Post $post ) {
		if ( isset( $this->visible[ $post->ID ] ) ) {
			return $this->visible[ $post->ID ];
		}
		$parts = array( $post->post_title, $post->post_excerpt, $this->rendered_content( $post ) );

		if ( 'product' === $post->post_type && beacon_has_woocommerce() ) {
			$product = wc_get_product( $post->ID );
			if ( $product ) {
				$parts[] = $product->get_sku();
				$parts[] = $product->get_short_description();
				foreach ( $product->get_attributes() as $attribute ) {
					if ( is_object( $attribute ) && method_exists( $attribute, 'get_visible' ) && $attribute->get_visible() ) {
						$parts[] = implode( ' ', wc_get_product_terms( $post->ID, $attribute->get_name(), array( 'fields' => 'names' ) ) );
						$parts[] = implode( ' ', (array) $attribute->get_options() );
					}
				}
				$parts[] = wp_strip_all_tags( wc_get_product_category_list( $post->ID, ' ' ) );
			}
		}

		$this->visible[ $post->ID ] = self::normalize( implode( ' ', array_map( 'strval', $parts ) ) );
		return $this->visible[ $post->ID ];
	}

	/**
	 * The post content as the theme would render it.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private function rendered_content( WP_Post $post ) {
		if ( $this->rendering ) {
			return $post->post_content;
		}
		$this->rendering = true;
		$previous        = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below; shortcodes expect the post being rendered.
		setup_postdata( $post );
		$html = apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.

		$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( $previous instanceof WP_Post ) {
			setup_postdata( $previous );
		}
		$this->rendering = false;
		return (string) $html;
	}

	/**
	 * Lower case, plain text, plain quotes and dashes, single spaces.
	 *
	 * @param string $text Text or HTML.
	 * @return string
	 */
	public static function normalize( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace(
			array( "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2013}", "\u{2014}", "\u{00A0}", "\u{2026}" ),
			array( "'", "'", '"', '"', '-', '-', ' ', '...' ),
			$text
		);
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Whether a value appears in the page's visible text.
	 *
	 * @param string $value   Value.
	 * @param string $visible Normalised visible text.
	 * @return bool
	 */
	public static function is_visible( $value, $visible ) {
		$needle = self::normalize( $value );
		return '' !== $needle && false !== strpos( $visible, $needle );
	}
}
