<?php
/**
 * BreadcrumbList integration that joins an owning graph and never prints a second graph.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/** Adds a conservative breadcrumb node when no producer already has one. */
class Beacon_Breadcrumbs {

	public function register() {
		add_filter( 'wpseo_schema_graph', array( $this, 'graph' ), 98 );
		add_filter( 'rank_math/json_ld', array( $this, 'rank_math' ), 98 );
	}

	public function node() {
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || is_front_page() || ! is_singular() || ! beacon()->snapshot->is_eligible( $post ) ) {
			return null;
		}
		$items = array( array( '@type' => 'ListItem', 'position' => 1, 'name' => get_bloginfo( 'name' ), 'item' => home_url( '/' ) ) );
		$parents = array_reverse( get_post_ancestors( $post ) );
		foreach ( $parents as $parent_id ) {
			if ( ! beacon()->snapshot->is_eligible( $parent_id ) ) {
				continue;
			}
			$items[] = array( '@type' => 'ListItem', 'position' => count( $items ) + 1, 'name' => wp_strip_all_tags( get_the_title( $parent_id ) ), 'item' => get_permalink( $parent_id ) );
		}
		$items[] = array( '@type' => 'ListItem', 'position' => count( $items ) + 1, 'name' => wp_strip_all_tags( get_the_title( $post ) ), 'item' => get_permalink( $post ) );
		return array( '@type' => 'BreadcrumbList', '@id' => get_permalink( $post ) . '#breadcrumb', 'itemListElement' => $items );
	}

	public function graph( $graph ) {
		foreach ( (array) $graph as $node ) {
			if ( is_array( $node ) && in_array( 'BreadcrumbList', (array) ( $node['@type'] ?? array() ), true ) ) {
				return $graph;
			}
		}
		$node = $this->node();
		if ( $node ) {
			$graph[] = $node;
		}
		return $graph;
	}

	public function rank_math( $data ) {
		foreach ( (array) $data as $node ) {
			if ( is_array( $node ) && in_array( 'BreadcrumbList', (array) ( $node['@type'] ?? array() ), true ) ) {
				return $data;
			}
		}
		$node = $this->node();
		if ( $node ) {
			$data['BeaconBreadcrumbList'] = $node;
		}
		return $data;
	}
}
