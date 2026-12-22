=== Mantar Beacon Answer Readiness ===
Contributors: prompeteer
Tags: ai search, seo, structured data, woocommerce, schema
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See how ready your pages are for AI answers, and review Beacon's suggested improvements before anything changes on your site.

== Description ==

Beacon checks how well AI answer engines can read, understand and quote your site. This plugin connects your WordPress site to your Beacon workspace and brings the results into wp-admin.

* **Home screen and dashboard widget.** Your Beacon score and grade, the score for each area, the checks that need work with how to fix them, and what to do next. The plugin shows Beacon's numbers exactly as Beacon reports them. If Beacon has not scanned your site yet, it says so.
* **Score column.** A Beacon score for each post, page and product in the list screens.
* **Draft with Beacon.** Select posts, pages or products and ask Beacon to draft improvements for them.
* **Editor panel.** In the block editor, and in a meta box in the classic editor, see the page's score and failed checks once Beacon has checked it, site-wide checks from your homepage, AI mentions and citations when Beacon has them, and Beacon's pending changes.
* **Nothing changes until someone approves it.** Beacon's drafts arrive as pending changes, like a revision waiting for review. Each one shows the current value and Beacon's proposal side by side. You can apply it, edit it first or reject it. Choosing Apply first opens a confirm sheet with each field's current and new text, and Apply writes nothing until you confirm. You can undo an applied change, and undo restores the previous value exactly.
* **Your edits win.** If a page changed after Beacon read it, its drafts are marked as out of date and cannot be applied.
* **Structured data only after approval.** Beacon can add business details to a static homepage when the site confirms its name, website address and any optional facts. Yoast SEO and Rank Math keep their existing graph and add verified details there. Without an SEO plugin, Beacon prints the approved business or FAQ markup in the page head. When another SEO plugin owns that markup, Beacon leaves it in place. Product details join WooCommerce's existing Product markup.
* **Who can apply.** A WordPress Administrator connects or disconnects. Anyone WordPress lets edit a page can apply or undo on it; image alt text also needs permission to edit that image.
* **What Beacon never changes.** Prices, stock, reviews and ratings, logins, passwords and keys, orders, customers and payments, and page addresses and publish status.

WooCommerce is optional. When it is active, products are included and product changes are written through WooCommerce.

== External services ==

This plugin connects to Beacon, a service run by Prompeteer at https://prompeteer.ai. It contacts no service at all until an administrator pastes a Beacon connection key on Settings → Beacon, ticks the consent box and clicks Connect.

What is sent, and when:

* **When you connect:** the site's domain and address, the REST API address where the site receives drafts, and the plugin, WordPress and WooCommerce versions. No page content is sent.
* **When you rotate the key or disconnect:** the connection key only.
* **After you connect, and whenever a published post, page or product is saved:** that item's address, title, content, excerpt, SEO title and description (from Yoast SEO, Rank Math, SEOPress or The SEO Framework when active), image addresses and alt text, FAQ blocks and existing structured data. For products it also sends the SKU, categories, bounded public product options and variation IDs, attributes, GTIN or MPN, brand, image-alt coverage and description length.

Beacon does not read or send prices, stock, reviews or ratings. Only published, public items without a password are sent, and items that have not changed since the last send are skipped. The plugin excludes private and scheduled posts, user accounts, orders, customers and payments from page imports.
* **When you choose Draft with Beacon:** the same information for the selected items, and a request to draft improvements.
* **When you apply or undo a change:** which field changed, its previous value, its new value, the time it went live and the display name of the person who applied or undid it, so Beacon can track the result and show it in its change log.
* **When you reject a draft:** its page and draft IDs, so Beacon stops offering it. Failed reports are retried.
* **When an imported page is unpublished, password protected or deleted:** its post ID only, so Beacon can remove it from the board. Failed reports are retried.
* **When you open a Beacon screen, a list screen or the editor panel:** a request for the site's and the pages' scores. Results are kept for up to 12 hours.
* **Every hour:** a retry of any change report that failed, and, if Beacon has no way to deliver drafts to the site, a request for new drafts.

Why: Beacon uses this information to score each page for AI search readiness and to draft improvements that you review in WordPress.

Public product options and variation facts help keep relevant drafts grounded in the options shoppers can choose. Product context is limited to 20 attributes, 50 options per attribute, 30 variations and 24,000 serialized bytes; omitted or unsupported context is marked incomplete. With custom variation data stores or unavailable store configuration, Beacon omits variation attributes and marks variations incomplete rather than reading fallback facts or calling a custom store's read method. Public parent options can still be included. Beacon does not read or write orders, customers, payments, inventory, prices, stock, reviews or ratings.

Beacon delivers drafts and score updates to the site's REST API. Each delivery is signed with a secret that only Beacon and your site hold. The site rejects any delivery whose signature does not match or whose timestamp is more than five minutes off.

You can withdraw consent at any time on Settings → Beacon, and the site stops sending page content. Disconnecting removes the key from the site. Disconnecting or deleting the plugin also attempts to revoke the connection in Beacon. If Beacon cannot be reached, revoke the connection in your Beacon workspace. Deleting the plugin removes its settings and stored data; changes you applied stay in your content.

Beacon's terms of service: https://prompeteer.ai/terms
Beacon's privacy policy: https://prompeteer.ai/privacy

== Installation ==

1. Install and activate the plugin.
2. In Beacon, open your workspace and choose Connections → Set up WordPress. Confirm your website, choose Create connection key and choose Copy key.
3. In WordPress, go to Settings → Beacon, paste the key, read the consent note, tick the box and click Connect.
4. Open the Beacon menu to see your score. Published pages are sent to Beacon in the background.

The key must belong to the same domain as this site. A key for another website is refused.

== Frequently Asked Questions ==

= Does Beacon change my pages on its own? =

No. Open the post, page or product in WordPress and review the draft in the Beacon panel. Choose Apply and confirm to save it. To restore the previous value, choose Undo in the same panel. Both actions require permission to edit the item. Beacon cannot apply or undo changes remotely.

When you send a new article from Beacon, WordPress saves it as an unpublished draft. Review and publish it in the WordPress editor.

= What happens if I edit a page after Beacon drafted a change? =

The draft is marked as out of date and cannot be applied. Ask Beacon to draft again from the editor panel or with Draft with Beacon.

= Can I undo a change? =

Yes. Every applied change keeps the exact previous value. Undo restores it only when the current content still matches Beacon's confirmed write; it will not overwrite a later edit. An unresolved operation blocks another change to the same field until recovery is complete.

= Does it work without WooCommerce, Yoast SEO or Rank Math? =

Yes. Posts and pages work on their own. With WooCommerce, products are included. With Yoast SEO or Rank Math, SEO titles, descriptions and structured data go through that plugin. With SEOPress or The SEO Framework, SEO titles and descriptions go into that plugin's fields. All in One SEO and Slim SEO keep their SEO titles and descriptions to themselves, so Beacon leaves them alone. Without an SEO plugin, Beacon stores its own SEO title and description and prints them itself.

= Does it work on multisite? =

Yes. Each site connects to Beacon separately with its own key.

= Which PHP version should I use? =

Use a currently supported PHP release and keep WordPress, WooCommerce and your SEO plugin updated. The plugin's PHP 7.4 minimum is legacy compatibility, not a recommendation to run an end-of-life PHP version. Integration requirements may be higher than Beacon's own minimum.

== Screenshots ==

1. The Beacon home screen: score, grade, areas, checks that need work and what to do next.
2. The editor panel with a pending change: current and proposed values side by side.
3. Settings → Beacon: connection status, consent, Replace connection key and Disconnect.

== Changelog ==

= 1.2.2 =
* When the Beacon workspace has no active plan, connecting keeps the key, sends nothing, and says to renew in Beacon or talk to us about Beacon for Business or Beacon for Agencies.
* An import stopped by a lapsed plan starts again on its own within an hour of the plan becoming active.
* AI crawler counts are sent in batches that fit Beacon's size limit, each with its own id, so a repeat visit is never dropped and nothing is counted twice.
* Large page imports are sent in uploads of up to 8 MB, so a site that raised its batch size no longer stops its import on a size error.
* Pages with non-Latin addresses are counted under their own address.
* If this copy and a copy downloaded from Beacon are both installed, the second one pauses instead of stopping the site with an error, and Beacon offers to remove the old copy without disconnecting the site or losing its Undo history.

= 1.2.1 =
* Review and apply drafts in WordPress. Remote publishing and remote Undo are no longer available.
* Filter edited page and product descriptions and use native structured data hooks.

== Upgrade Notice ==

= 1.2.2 =
Handles a lapsed Beacon plan clearly, fixes AI crawler counts, and removes an old Beacon copy safely.

= 1.2.1 =
Apply and undo changes in the WordPress editor. This version removes automatic publishing and hosted Markdown copies.
