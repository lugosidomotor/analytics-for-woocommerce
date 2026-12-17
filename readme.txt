=== Analytics for WooCommerce ===
Contributors: lugosidomotor
Tags: woocommerce, ga4, google ads, meta pixel, conversions api
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
WC requires at least: 8.5
WC tested up to: 11.3
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

GA4, Google Ads and Meta tracking with separate analytics and marketing consent, variation IDs and a WooCommerce delivery log.

== Description ==

Built for my own store. Test on a staging site first. For custom integrations see https://lugosidomotor.hu.
Includes a Hungarian admin screen, CookieYes integration, Google and Meta XML checks, optional GA4 Measurement Protocol purchases and refunds, and Meta Conversions API for purchases and five optional storefront events.
The default purchase value is discounted net merchandise. Shipping, tax and fees are separate. Direct Google Ads purchases require the browser.

== Installation ==

1. Activate WooCommerce and install the release ZIP.
2. Open WooCommerce > Google és Meta. Configure measurement IDs and consent in test mode.
3. For server events configure AFW_GA_SECRET and AFW_META_TOKEN in wp-config.php. Check Action Scheduler and WP-Cron.
4. Verify test purchases, disable competing tags, switch to live mode and purge page caches. See README.md for details.

== External services ==

Live analytics uses Google Analytics after analytics consent. Advertising uses Google Ads and Meta Pixel after marketing consent.
Browser and server events may include product IDs, transaction IDs, values, campaign and session information, shipping and payment method IDs and whether the buyer is a new customer. Optional matching uses hashed contact data. With a separate opt-in, Google Ads also receives hashed names and phone, plus the unhashed postal code and country. Meta server events can include the IP address and user agent.
The optional storefront relay uses an hour-long afw_meta_sid cookie after marketing consent. Pending live event data is encrypted and expires after an hour. WP-Cron handles cleanup.
An administrator can send a synthetic event to the Google validation endpoint in live mode.
Google terms and privacy https://marketingplatform.google.com/about/analytics/terms/us/ and https://policies.google.com/privacy
Meta terms and privacy https://www.facebook.com/legal/technology_terms and https://www.facebook.com/privacy/policy/

== Changelog ==

= 1.1.0 =
* Optional consent-gated Meta CAPI for PageView, ViewContent, AddToCart, InitiateCheckout and AddPaymentInfo, with shared Pixel event IDs and asynchronous batches.
* Ads and Meta value can be gross merchandise without shipping, keeping continuity with gross tracking.
* Frontend setting changes purge WP Rocket and, through the official Cloudflare plugin, the CDN. Server-only changes no longer purge.
* Feed check reads a single query and mirrors the exporter rules, stock settings and build time.
* Site search terms, srsltid and Google Ads gad parameters reach GA. Auto-tagged sessions keep their click attribution.
* Delivery restarts after fatal errors and timeouts. Receipts work without database lock support.
* Google Ads conversions with cart data (items before discount, discount, feed country and language, optional Merchant Center ID) and new customer flag. GA4 gets customer_type and the feed target.
* Optional extended Google Ads matching is disabled by default, including on upgrade.
* GA4 item categories and brand follow the feed's primary category path and brand. Purchases add shipping_tier and payment_type.
* GA4 keeps net revenue and item prices. Optional separate gross metrics cover purchases, refunds and cancellations.
* Calling codes with area codes, '(00..)' prefixes, on-hold history, whole-forint cart prices, duplicate meta rows, image-only attachments, Merchant Center feed labels and an exact Cloudflare purge notice.

= 1.0.1 =
* Campaign attribution, delayed payments, variable product lists, proportional refunds, on-demand delivery and expanded feed diagnostics.
* Test mode alongside PixelYourSite, cache compatibility, optional matching and configurable Ads and Meta totals.

= 1.0.0 =
* Initial release.
