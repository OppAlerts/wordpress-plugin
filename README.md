# OppAlerts Link Building Tools (WordPress Plugin)

OppAlerts is link building tools for AI search visibility and SEO. Monitor PageRank history, new backlinks, unlinked brand mentions, link prospects, and competitor link gaps right in WordPress.

## Features

- **PageRank History (works without an account):** Track monthly Domain and Host PageRank (0–100, from the Common Crawl web graph) for your site and custom domains using the Free PageRank API.
- **New Backlinks:** See newly discovered pages linking to your site across the News Index and Prospect Index.
- **Unlinked Brand Mentions:** Spot pages that mention your brand without linking to your site.
- **Link Prospects:** Surface fresh backlink opportunities from your campaign's saved opportunities.
- **Competitor Link Gaps:** Identify domains linking to your competitors that do not link to your site yet.
- **Two Dashboard Widgets:** Configurable **PageRank History** and tabbed **Link Prospects & Mentions** widgets on your WordPress Admin Dashboard.
- **Lightweight Storage:** Stores all settings, encrypted OAuth tokens, and a rolling 7-day cache in one dedicated table (`wp_oppalerts`), leaving `wp_options` clean and dropping everything on uninstall.

## Requirements

- WordPress 6.2 or later
- PHP 7.4 or later (tested through PHP 8.5)

## Installation

### From WordPress.org (Recommended)
1. In WordPress Admin, go to **Plugins → Add New Plugin**.
2. Search for **OppAlerts Link Building Tools**, click **Install Now**, then **Activate**.

### From GitHub
1. Download the `oppalerts-link-building-tools` folder (or the latest release zip).
2. Upload the `oppalerts-link-building-tools` folder to `/wp-content/plugins/` (or upload the zip under **Plugins → Add New Plugin → Upload Plugin**).
3. Activate **OppAlerts Link Building Tools** in **Plugins**.
4. Open **OppAlerts → Settings** to track PageRank domains or sign in with your free OppAlerts account.

## Links

- Website: https://oppalerts.com
- Documentation: https://oppalerts.com/docs
- Support: https://oppalerts.com/contact
- Privacy Policy: https://oppalerts.com/privacy-policy
- Terms of Service: https://oppalerts.com/terms-of-service

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
