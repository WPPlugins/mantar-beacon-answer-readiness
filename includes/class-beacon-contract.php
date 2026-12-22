<?php
/**
 * The Apply write contract: the words every Apply surface shows.
 *
 * A copy of shared/beacon-apply-contract.ts in the Beacon app, kept as literal
 * __() calls so the strings stay translatable. tests/apply-contract.test.ts
 * fails if this copy and the app's differ by one character.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Apply contract text.
 */
class Beacon_Contract {

	/**
	 * What Beacon never changes. The same list, word for word, on every surface.
	 *
	 * @return string[]
	 */
	public static function never_changes() {
		return array(
			__( 'Prices', 'mantar-beacon-answer-readiness' ),
			__( 'Stock', 'mantar-beacon-answer-readiness' ),
			__( 'Reviews and ratings', 'mantar-beacon-answer-readiness' ),
			__( 'Logins, passwords and keys', 'mantar-beacon-answer-readiness' ),
			__( 'Orders, customers and payments', 'mantar-beacon-answer-readiness' ),
			__( 'Page addresses and publish status', 'mantar-beacon-answer-readiness' ),
		);
	}

	/**
	 * Heading of the never-changes list.
	 *
	 * @return string
	 */
	public static function never_changes_heading() {
		return __( 'What Beacon never changes', 'mantar-beacon-answer-readiness' );
	}

	/**
	 * Every field Apply can change, with what it means on WordPress.
	 *
	 * @return array[] Rows with a field label and what that field is in WordPress.
	 */
	public static function fields() {
		return array(
			array(
				'field'     => __( 'Title', 'mantar-beacon-answer-readiness' ),
				'wordpress' => __( 'The post or page title. The product name for WooCommerce products.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'field'     => __( 'SEO title', 'mantar-beacon-answer-readiness' ),
				'wordpress' => __( 'The title field in Yoast SEO, Rank Math, SEOPress or The SEO Framework. With no SEO plugin, Beacon prints the title tag itself. With All in One SEO or Slim SEO active, Beacon doesn’t change it.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'field'     => __( 'Meta description', 'mantar-beacon-answer-readiness' ),
				'wordpress' => __( 'The description field in Yoast SEO, Rank Math, SEOPress or The SEO Framework. With no SEO plugin, Beacon prints the tag itself. With All in One SEO or Slim SEO active, Beacon doesn’t change it.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'field'     => __( 'Excerpt', 'mantar-beacon-answer-readiness' ),
				'wordpress' => __( 'The excerpt. The short description for WooCommerce products.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'field'     => __( 'Page text', 'mantar-beacon-answer-readiness' ),
				'wordpress' => __( 'The post or page content. The product description for WooCommerce products.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'field'     => __( 'Image alt text', 'mantar-beacon-answer-readiness' ),
				'wordpress' => __( 'One image’s alt text in the Media Library, for an image on the page.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'field'     => __( 'Structured data', 'mantar-beacon-answer-readiness' ),
				'wordpress' => __( 'FAQ markup, and product details added to the Product markup WooCommerce already prints.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'field'     => __( 'Questions and answers', 'mantar-beacon-answer-readiness' ),
				'wordpress' => __( 'Only as FAQ markup, for questions and answers already shown on the page.', 'mantar-beacon-answer-readiness' ),
			),
		);
	}

	/**
	 * The sheet's heading.
	 *
	 * @param int    $count Ticked changes.
	 * @param string $page  Page title.
	 * @return string
	 */
	public static function sheet_title( $count, $page ) {
		/* translators: 1: number of changes, 2: page title. */
		return sprintf( _n( 'Apply %1$d change to %2$s?', 'Apply %1$d changes to %2$s?', (int) $count, 'mantar-beacon-answer-readiness' ), (int) $count, $page );
	}

	/**
	 * The sheet's one filled button.
	 *
	 * @param int $count Ticked changes.
	 * @return string
	 */
	public static function button_label( $count ) {
		/* translators: %d: number of changes. */
		return sprintf( _n( 'Apply %d change', 'Apply %d changes', (int) $count, 'mantar-beacon-answer-readiness' ), (int) $count );
	}

	/**
	 * Heading of the what-happens list.
	 *
	 * @return string
	 */
	public static function what_happens_heading() {
		return __( 'What happens when you apply', 'mantar-beacon-answer-readiness' );
	}

	/**
	 * What happens when you apply, in order.
	 *
	 * @param string $page Page title.
	 * @return string[]
	 */
	public static function what_happens( $page ) {
		return array(
			/* translators: %s: page title. */
			sprintf( __( 'The ticked fields change on the live %s page straight away. There’s no second review step.', 'mantar-beacon-answer-readiness' ), $page ),
			__( 'Beacon saves each field’s exact current text first. Undo puts it back, unless someone edits that field after this.', 'mantar-beacon-answer-readiness' ),
			/* translators: %s: page title. */
			sprintf( __( 'If %s changes before you apply, the draft goes out of date and Beacon writes nothing.', 'mantar-beacon-answer-readiness' ), $page ),
			__( 'Beacon never changes prices, stock, reviews, or any login, password or key.', 'mantar-beacon-answer-readiness' ),
		);
	}

	/**
	 * The shorter phone version of the same list.
	 *
	 * @return string[]
	 */
	public static function what_happens_phone() {
		return array(
			__( 'Changes go live straight away.', 'mantar-beacon-answer-readiness' ),
			__( 'Undo puts back the exact old text, unless someone edits that field after this.', 'mantar-beacon-answer-readiness' ),
			__( 'Beacon never changes prices, stock, reviews, or any login, password or key.', 'mantar-beacon-answer-readiness' ),
		);
	}

	/**
	 * Held back: the page already has FAQ markup.
	 *
	 * @param string $page Page title.
	 * @return string
	 */
	public static function held_faq_already_on_page( $page ) {
		/* translators: %s: page title. */
		return sprintf( __( '%s already has FAQ markup of its own, so Beacon adds none. Beacon never prints a second, competing FAQ.', 'mantar-beacon-answer-readiness' ), $page );
	}

	/**
	 * Held back: the SEO plugin owns the SEO title and description.
	 *
	 * @param string $plugin SEO plugin name.
	 * @return string
	 */
	public static function held_seo_plugin_owns_field( $plugin ) {
		/* translators: %1$s: SEO plugin name. */
		return sprintf( __( '%1$s controls this page’s SEO title and meta description, so Beacon doesn’t change them. Edit them in %1$s.', 'mantar-beacon-answer-readiness' ), $plugin );
	}

	/**
	 * What Undo can and can't do.
	 *
	 * @return array[] { title, body }
	 */
	public static function undo_rules() {
		return array(
			array(
				'title' => __( 'Puts back the exact old text', 'mantar-beacon-answer-readiness' ),
				'body'  => __( 'Beacon saves each field before it writes. Undo writes that text back, then reads the field to confirm it matches.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'title' => __( 'One field at a time', 'mantar-beacon-answer-readiness' ),
				'body'  => __( 'Each change has its own row and its own Undo button in the log.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'title' => __( 'Off once the field is edited again', 'mantar-beacon-answer-readiness' ),
				'body'  => __( 'If anyone changes that field after Beacon’s write, in WordPress, in Shopify or through another app, Undo would overwrite their edit, so it’s off. The old text stays in the log to copy.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'title' => __( 'Off for older changes it can’t check', 'mantar-beacon-answer-readiness' ),
				'body'  => __( 'A change saved by an older plugin version may not carry what Undo needs to check the field. Edit it in WordPress directly.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'title' => __( 'Doesn’t undo the public check', 'mantar-beacon-answer-readiness' ),
				'body'  => __( 'Undo restores the field. Beacon’s next check reads the public page again and records what it finds.', 'mantar-beacon-answer-readiness' ),
			),
		);
	}

	/**
	 * Who can do what.
	 *
	 * @return array[] { title, body }
	 */
	public static function wordpress_roles() {
		return array(
			array(
				'title' => __( 'Connect or disconnect', 'mantar-beacon-answer-readiness' ),
				'body'  => __( 'A WordPress Administrator.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'title' => __( 'Apply or undo on a page', 'mantar-beacon-answer-readiness' ),
				'body'  => __( 'Anyone WordPress lets edit that page. Editors can on any page; Authors only on their own posts.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'title' => __( 'Image alt text', 'mantar-beacon-answer-readiness' ),
				'body'  => __( 'Also needs permission to edit that image in the Media Library.', 'mantar-beacon-answer-readiness' ),
			),
			array(
				'title' => __( 'In Beacon', 'mantar-beacon-answer-readiness' ),
				'body'  => __( 'Only the Owner connects or removes a plugin. Editors request drafts. Viewers read drafts and the log.', 'mantar-beacon-answer-readiness' ),
			),
		);
	}

	/**
	 * The change log's status words.
	 *
	 * @return array
	 */
	public static function log_status_labels() {
		return array(
			'applied'      => __( 'Applied', 'mantar-beacon-answer-readiness' ),
			'edited_since' => __( 'Edited since', 'mantar-beacon-answer-readiness' ),
			'failed'       => __( 'Failed', 'mantar-beacon-answer-readiness' ),
			'undone'       => __( 'Undone', 'mantar-beacon-answer-readiness' ),
		);
	}

	/**
	 * Why Undo is off, by status.
	 *
	 * @return array
	 */
	public static function log_no_undo() {
		return array(
			'edited_since' => __( 'Off: copy the old text instead', 'mantar-beacon-answer-readiness' ),
			'failed'       => __( 'Nothing to undo', 'mantar-beacon-answer-readiness' ),
			'undone'       => __( 'Already undone', 'mantar-beacon-answer-readiness' ),
		);
	}

	/**
	 * The fixed strings of the eight states (the web-only ones included, so the copies match).
	 *
	 * @return array
	 */
	public static function states() {
		return array(
			'notConnected' => array(
				'message' => __( 'Connect your site to apply drafts.', 'mantar-beacon-answer-readiness' ),
				'action'  => __( 'Connect', 'mantar-beacon-answer-readiness' ),
			),
			'viewer'       => array(
				'message' => __( 'You can view these drafts. An owner or editor applies them.', 'mantar-beacon-answer-readiness' ),
			),
			'applying'     => array(
				'body' => __( 'If this takes more than a minute, reload and check the change log before you apply again. The save may already have gone through.', 'mantar-beacon-answer-readiness' ),
			),
			'applied'      => array( 'action' => __( 'View change log', 'mantar-beacon-answer-readiness' ) ),
			'failedField'  => array( 'action' => __( 'Try again', 'mantar-beacon-answer-readiness' ) ),
			'pageEdited'   => array(
				'title'  => __( 'This draft is out of date.', 'mantar-beacon-answer-readiness' ),
				'action' => __( 'Ask for a new draft', 'mantar-beacon-answer-readiness' ),
			),
			'fieldEdited'  => array( 'action' => __( 'Copy old text', 'mantar-beacon-answer-readiness' ) ),
		);
	}

	/**
	 * Applying, with progress.
	 *
	 * @param int    $count Changes.
	 * @param string $page  Page title.
	 * @param int    $saved Saved so far.
	 * @return string
	 */
	public static function applying_title( $count, $page, $saved ) {
		/* translators: 1: number of changes, 2: page title, 3: saved so far. */
		return sprintf( _n( 'Applying %1$d change to %2$s · %3$d saved', 'Applying %1$d changes to %2$s · %3$d saved', (int) $count, 'mantar-beacon-answer-readiness' ), (int) $count, $page, (int) $saved );
	}

	/**
	 * Applied.
	 *
	 * @param int    $count Changes.
	 * @param string $page  Page title.
	 * @return string
	 */
	public static function applied_title( $count, $page ) {
		/* translators: 1: number of changes, 2: page title. */
		return sprintf( _n( '%1$d change is live on %2$s.', '%1$d changes are live on %2$s.', (int) $count, 'mantar-beacon-answer-readiness' ), (int) $count, $page );
	}

	/**
	 * Applied, who and when.
	 *
	 * @param string $when     Date and time.
	 * @param string $who      Display name.
	 * @param string $platform WordPress or Shopify.
	 * @return string
	 */
	public static function applied_body( $when, $who, $platform ) {
		/* translators: 1: date and time, 2: person, 3: WordPress or Shopify. */
		return sprintf( __( 'Applied %1$s by %2$s. %3$s has the new values. Beacon checks the public page on its next check.', 'mantar-beacon-answer-readiness' ), $when, $who, $platform );
	}

	/**
	 * Failed: one field.
	 *
	 * @param string $field Field label.
	 * @return string
	 */
	public static function failed_title( $field ) {
		/* translators: %s: field label, lower case. */
		return sprintf( __( 'The %s didn’t save.', 'mantar-beacon-answer-readiness' ), strtolower( $field ) );
	}

	/**
	 * Failed: the reason.
	 *
	 * @param string $reason Reason in plain words.
	 * @return string
	 */
	public static function failed_body( $reason ) {
		/* translators: %s: the reason WordPress gave. */
		return sprintf( __( '%s Nothing else on the page changed.', 'mantar-beacon-answer-readiness' ), $reason );
	}

	/**
	 * Undone.
	 *
	 * @param string $field Field label.
	 * @return string
	 */
	public static function undone_title( $field ) {
		/* translators: %s: field label, lower case. */
		return sprintf( __( 'The %s is back to its old text.', 'mantar-beacon-answer-readiness' ), strtolower( $field ) );
	}

	/**
	 * Undone, who and when.
	 *
	 * @param string $when Date and time.
	 * @param string $who  Display name.
	 * @return string
	 */
	public static function undone_body( $when, $who ) {
		/* translators: 1: date and time, 2: person. */
		return sprintf( __( 'Undone %1$s by %2$s. Beacon read the field back and it matches the text saved before the change.', 'mantar-beacon-answer-readiness' ), $when, $who );
	}

	/**
	 * Page edited since Beacon read it.
	 *
	 * @param string $page    Page title.
	 * @param string $read_on Date Beacon read it.
	 * @return string
	 */
	public static function page_edited_body( $page, $read_on ) {
		/* translators: 1: page title, 2: date. */
		return sprintf( __( '%1$s changed after Beacon read it on %2$s. Your edits win, so Apply is off. Ask for a new draft.', 'mantar-beacon-answer-readiness' ), $page, $read_on );
	}

	/**
	 * Field edited since Apply.
	 *
	 * @param string $field Field label.
	 * @return string
	 */
	public static function field_edited_title( $field ) {
		/* translators: %s: field label, lower case. */
		return sprintf( __( 'Undo is off for the %s.', 'mantar-beacon-answer-readiness' ), strtolower( $field ) );
	}

	/**
	 * Field edited since Apply: why.
	 *
	 * @param string $platform WordPress or Shopify.
	 * @param string $when     Date.
	 * @return string
	 */
	public static function field_edited_body( $platform, $when ) {
		/* translators: 1: WordPress or Shopify, 2: date. */
		return sprintf( __( 'Someone edited this field in %1$s on %2$s, after Beacon’s change. Undo would overwrite that edit. To go back, copy the old text and paste it in.', 'mantar-beacon-answer-readiness' ), $platform, $when );
	}

	/**
	 * Field edited since Apply, when the platform records no date for the edit.
	 *
	 * @param string $platform WordPress or Shopify.
	 * @return string
	 */
	public static function field_edited_body_undated( $platform ) {
		/* translators: %s: WordPress or Shopify. */
		return sprintf( __( 'Someone edited this field in %s after Beacon’s change. Undo would overwrite that edit. To go back, copy the old text and paste it in.', 'mantar-beacon-answer-readiness' ), $platform );
	}
}
