=== OppAlerts Link Building Tools ===
Contributors: oppalerts
Tags: link building, seo, backlinks, pagerank, brand mentions
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

OppAlerts is link building tools for AI search visibility and SEO. Monitor PageRank history, backlinks, brand mentions, prospects, and link gaps.

== Description ==

**OppAlerts Link Building Tools** brings high-level link building and brand monitoring directly into your WordPress admin dashboard without bloating your database.

**Works out of the box (no account required):**
* **PageRank History:** Track monthly Domain and Host PageRank (0–100, from the Common Crawl web graph) for your site and custom domains using the Free PageRank API.

**Connect a free OppAlerts account to unlock:**
* **New Backlinks:** See newly discovered pages linking to your site across the News Index and Prospect Index.
* **Unlinked Brand Mentions:** Spot pages that mention your brand without linking to you.
* **Link Prospects:** Bring in fresh backlink opportunities from your campaign's saved opportunities.
* **Competitor Link Gaps:** Identify domains linking to your competitors that do not link to your site yet.
* **Two Configurable Dashboard Widgets:** Keep PageRank History and a tabbed Link Prospects & Mentions feed right on your WordPress Dashboard.

**Built to stay lightweight:**
* Stores all settings, encrypted tokens, and cached data in a single dedicated table (`wp_oppalerts`), leaving `wp_options` clean.
* Keeps a rolling 7-day cache for backlinks, mentions, and prospects and replaces dashboard snapshots in place.
* Removes its database table and scheduled cron hooks cleanly on uninstall.

== External Services ==

This plugin connects to OppAlerts APIs to retrieve PageRank history and campaign link building data:

* **Free PageRank API** (`https://pagerank-api.oppalerts.com/api`): Sends only the domain host names you choose to track in order to fetch monthly PageRank scores.
* **OppAlerts API** (`https://api.oppalerts.com/v1`) and **OppAlerts OAuth** (`https://auth.oppalerts.com`): Used only when you choose to connect your OppAlerts account (read-only `api:read` scope) to sync campaign metrics, backlinks, mentions, prospects, and link gaps.

Privacy Policy: https://oppalerts.com/privacy-policy
Terms of Service: https://oppalerts.com/terms-of-service

== Installation ==

1. Upload the `oppalerts-link-building-tools` folder to `/wp-content/plugins/` or install via the WordPress Plugins screen.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Open **OppAlerts → Settings** to configure your PageRank domains or sign in with your OppAlerts account.

== Changelog ==

= 0.1.0 =
* Initial release: PageRank History, New Backlinks, Unlinked Brand Mentions, Link Prospects, Competitor Link Gaps, OAuth 2.0 (PKCE) authentication, encrypted token storage, and two WordPress Dashboard widgets.

