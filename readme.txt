=== Copilt Recommendations for WooCommerce ===
Contributors: aicommercecopilot
Tags: woocommerce, recommendations, cross-sell, bundles, merchandising
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.14
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Product recommendations for WooCommerce, learned from your orders. Needs the Copilt hosted service (account by request).

== Description ==

Copilt Recommendations for WooCommerce shows shoppers which products are bought together in your store, with a setup guide, dashboard and rules.

**This plugin is a free, open source (GPLv2 or later) connector to the Copilt hosted service.** Recommendations, analytics and dashboard figures are computed on the service's servers, not in the plugin. The service needs a Copilt account; access is currently by request (https://www.copilt.org/get-started/).

**Without a plan the plugin still works locally:** setup guide, readiness and store checks, widget settings, the diagnostics download and the local answers of "Ask Reco". Anything computed from your data (recommendations, dashboard, insights, rules, analytics, sync) needs a connected plan. Nothing is sent to Copilt until you click Connect and confirm the data categories; until then nothing appears on your storefront.

= What it does =

* Connects a store to your Copilt account: the guide opens the Copilt site in a new tab, you sign in there and the store is paired with your plan. Copilt never asks for your WordPress password.
* Sends catalog and order facts to the service (see "External services") once connected, and shows a "Frequently Bought Together" widget on product and cart pages. Your server asks the service; shoppers' browsers talk only to your site. If it is unavailable, WooCommerce's own related products show.
* Dashboard, rule-based insights, preview, rules (pin, exclude, prefer), "Ask Reco" (a rule-based guide, not a chatbot; shoppers never see it) and an optional past-order import.

Needs WooCommerce 7.0+; HPOS compatible. WooCommerce and WordPress are trademarks of their owners; Copilt is independent.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Open **Copilt > Setup guide**.
3. With access to the service, choose **Connect this store**, sign in on the Copilt site and confirm the data categories; the catalog then syncs in the background.

To stop: disconnect the store in your Copilt account, then deactivate.

== Frequently Asked Questions ==

= What runs in the service, and what in the plugin? =
The service learns from orders, ranks recommendations, computes analytics and the preview, and stores your rules. The plugin connects the store, sends the data below, draws the widget and runs the local checks.

= What happens when the plan expires or the store is disconnected? =
No widget, tracking script or cookie, and no new catalog or order data (WooCommerce's own recommendations show). The registration check (site address, title, versions) keeps running until you disconnect. Settings and local checks stay.

= What does deleting the plugin remove? =
Its `aicc_*` options (credential, license state, settings), transients, scheduled events, jobs, cache table and the order-meta IDs `_aicc_visitor_id` and `_aicc_session_id`; with another copy of the plugin installed, nothing is removed. Other order and product data stay. Data at the service is not deleted: see https://www.copilt.org/privacy/ .

= Is there a "Powered by" credit? =
Only if you tick it in Settings.

== External services ==

The plugin connects your site to two services of AI Commerce: the account site (https://www.copilt.org) and the recommendation API (https://api.copilt.org). Terms: https://www.copilt.org/terms/ Privacy: https://www.copilt.org/privacy/ Data handling: https://www.copilt.org/data-and-trust/ Your server makes the requests, over HTTPS. **Until you click Connect and confirm the data categories (or enter a recovery key) the plugin sends no store, order or shopper data;** nothing at all is requested from either service before that (not even `/health`).

= Account site (copilt.org) =
* Connect: your browser opens `/my-account/connect-aicc/` with your site address, title and a one-time token; the plugin then calls `/wp-json/aicc-license/v1/connect/poll` (token in the query), `/connect/ack` (token, activation reference) and `/connect/abandon` to bind your plan to your site.
* Recovery key (optional): `/wp-json/aicc-license/v1/activate`, key and site address, once; the key is not stored.
* Lapsed or disconnected store, admin screen: `/wp-json/aicc-license/v1/store-options`, activation reference and site address. `/plans` is not called in this build.

= Recommendation API (api.copilt.org), once connected and confirmed =
* `POST /v1/stores/register`: on connect, about every 15 minutes by WP-Cron while connected, and daily on the Copilt screen: site address, title, platform, plugin/WordPress/WooCommerce versions, store credential.
* Catalog (`POST /v1/catalog/products/sync`, `/bulk-sync`, `DELETE /v1/catalog/products/{id}`): store ID, product ID, name, slug, prices, SKU, stock status, stock management, backorders, publish status, catalog visibility, purchasable/visible flags, product page URL and image URL (web addresses; image files are not uploaded), categories, cross-sell and upsell IDs, translation group ID (WPML or Polylang only).
* Orders (`POST /v1/orders/sync`, queued; `/v1/orders/backfill-batch`, `/backfill-finalize` only if you choose the import): order ID, status, dates, currency, total net of refunds, refunded amount, items (IDs, names, quantities, subtotals); visitor and session IDs only for a shopper who allowed statistics. No customer ID, email (hashed or not) or billing country.
* Recommendation requests: `GET /v2/recommendations/<id>`, and if it returns nothing usable the older `GET /v1/recommendations/frequently-bought-together/<id>`: viewed product ID, cart product IDs, limit, placement, your store credential. No visitor or session ID; the network hash below is added only for a shopper who allowed statistics.
* Shopper events (`POST /v1/events`, `/v1/recommendations/impression`, `/v1/recommendations/click`): **off by default.** Sent only if you turn on shopper statistics AND the shopper explicitly allowed "statistics" in a cookie-consent plugin that supports the WP Consent API (no choice, or a default that allows, counts as no). Contents: product/category views, search terms, cart actions, checkout start, purchases (order ID, total, currency, items), impressions, clicks, the referring page (scheme and host only), device and browser class, pseudonymous visitor and session IDs.
* **Network hash, only with the same two permissions:** header `X-AICC-Client-Bucket`, 16 characters of a keyed hash (secret of your site) of the shopper's coarse network (IPv4 /24, IPv6 /48), for abuse limiting. Pseudonymous, not anonymous; IP addresses are never sent.
* **Request headers** (authenticated calls): bearer `Authorization`, `X-AICC-Protocol-Version`, `X-AICC-Site-Origin` (scheme and host of your site), `X-Source` (plugin identifier and version); shopper and purchase events add `X-Site-URL` (your site address).
* Rules and settings (`/v2/overrides`, `/v2/store-scoring-config`); recalculation buttons (`POST /v1/attribution/recalculate`, `/v1/recommendations/recalculate-pairs`; store ID only); admin reads (`GET /v1/dashboard/summary`, `/v1/insights`, `/v2/catalog-quality/summary`, `/v2/momentum/summary`, `/v2/analytics/export/products.csv`, `/v1/stores/me/onboarding`).
* `GET /health` (no store data) for the diagnostics file or setup check, once you have confirmed the data categories.

Never sent: payment details, customer names, street addresses, shopper IP addresses. Common forms of e-mail addresses and phone numbers are removed from search terms first (other free text can still hold personal details). Switched-off developer features make no request. Nothing is loaded from other hosts; the only other requests go to your own site (setup-guide checks).

== Privacy ==

Shopper statistics are off by default. Only after you turn them on, and only for a shopper who explicitly allowed "statistics" in a WP Consent API cookie-consent plugin, does the plugin set its first-party visitor and session cookies and add the order meta `_aicc_visitor_id` and `_aicc_session_id`. Order facts (no customer ID, email or country) go to the service whatever a shopper chose. The plugin adds suggested policy text (Settings > Privacy > Policy Guide) and a personal-data exporter and eraser for those two IDs (local data only). Once a store is connected and confirmed, every product or cart page view asks the service for recommendations (product ID, cart product IDs, no visitor or session ID; the network hash only with the two permissions above), whatever the shopper chose. A shopper who withdraws consent is not tracked any more; the cookies go on the next storefront visit. IDs already saved on an order stay on it, but order syncs sent in the background (queued jobs, retries, refunds, import) are sent without them: an ID leaves only if the sending request itself shows the shopper's current consent. You can withdraw your confirmation on the plugin's page at any time. Short-lived local rate-limit counters (about an hour, keyed by a hash of the coarse network) sit in your options table. The settings page has a **Data & privacy** section (same wording): what the service needs, what is optional, what stays on your site. The plugin deletes nothing at the service; retention and deletion: https://www.copilt.org/privacy/ .

== Changelog ==

= 1.1.14 =
* Declares WooCommerce as a required plugin.

= 1.1.13 =
* Tracking events never send the WP user ID.

= 1.1.12 =
* Purchase and bundle events carry IDs only with consent.

= 1.1.11 =
* Background order syncs never send visitor/session IDs.
* Recommendation answers are never cached by shared caches.

= 1.1.10 =
* Recommendations check visibility and password.

= 1.1.9 =
* First directory release.

== Upgrade Notice ==

= 1.1.14 =
WooCommerce is now a declared requirement.

= 1.1.13 =
Privacy fix: tracking events send no WP user ID.
