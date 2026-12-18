=== SEDS Conversion Bridge ===
Contributors: sedsofficial
Tags: woocommerce, meta-pixel, conversions-api, datalayer, gtm
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 2.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

All-in-one WordPress & WooCommerce GA4 dataLayer, Google Tag Manager, Meta Pixel, and direct server-side Meta Conversions API bridge.

== Description ==

**SEDS Conversion Bridge** unifies browser tracking (`dataLayer`, optional Google Tag Manager, Meta Pixel) and direct WordPress server-side tracking (Meta Conversions API / CAPI) inside one lightweight plugin — with no separate sGTM, Stape, or external tagging server required.

Works out of the box on both **WooCommerce stores** (Classic & Cart/Checkout Blocks) and **standard WordPress sites** (blogs, landing pages, lead forms).

= Key Features =

* **Pixel + Server-Side in One Place:** Sends browser Meta Pixel events and direct WordPress-to-Meta CAPI server events using the exact same `event_id` for deduplication.
* **Full GA4 Ecommerce `dataLayer`:** Clears `{ ecommerce: null }` before every ecommerce event (`view_item_list`, `view_item`, `add_to_cart`, `remove_from_cart`, `view_cart`, `begin_checkout`, `add_payment_info`, `purchase`, `search`, `generate_lead`, `wpcb_page_view`).
* **Optional GTM Container Injection:** Load your `GTM-XXXXXXX` container alongside `dataLayer` without duplicating Meta Pixel tags.
* **WooCommerce Classic & Blocks:** Supports variable products, classic AJAX and non-AJAX add-to-cart, plus WooCommerce Cart & Checkout Blocks (Store API).
* **Enhanced Event Match Quality (EMQ):** Captures `?fbclid=` into a first-party `_fbc` cookie, initializes first-party `_fbp` and visitor ID (`external_id`), detects proxy-aware client IPs, and hashes normalized customer details (`em`, `ph`, `fn`, `ln`, `ct`, `st`, `zp`, `country`, `external_id`) server-side only.
* **Multi-Pixel & Configurable Orders:** Supports multiple Meta Pixel IDs, configurable Purchase trigger order statuses (`processing`, `completed`, `on-hold`), Thank-You page browser Purchase reload deduplication, and `Immediate` or `Background Queue` delivery modes.
* **Built-in Lead & Signup Tracking:** Auto-tracks Contact Form 7, WPForms, Elementor Forms, Fluent Forms, Gravity Forms, Ninja Forms, custom CSS selectors, and WordPress user registration (`CompleteRegistration`).

== Installation ==

1. Upload the `seds-conversion-bridge` folder to `/wp-content/plugins/` or install via **Plugins > Add New**.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Navigate to **Settings > Conversion Bridge** (or **WooCommerce > Conversion Bridge**).
4. Enable **Conversion Bridge**, configure your Meta Pixel ID, CAPI Access Token (or define `WPCB_META_ACCESS_TOKEN` in `wp-config.php`), and optional GTM Container ID.
5. Enter a **Meta Test Events Code** during staging QA and verify events under **Health, Test & Logs** before clearing the test code for production.

== External services ==

This plugin connects to external third-party services only when explicitly configured and enabled by the site administrator:

1. **Meta Pixel (`connect.facebook.net`)**
   * Loaded on the frontend when **Enable Meta Browser Pixel** is turned on and a Pixel ID is entered.
   * Sends browser interaction events (`PageView`, `ViewContent`, `AddToCart`, `InitiateCheckout`, `Purchase`, `Lead`, `Search`) along with page URL and browser cookies (`_fbp`, `_fbc`).
   * Terms & Privacy: https://www.facebook.com/legal/terms and https://www.facebook.com/privacy/policy/

2. **Meta Conversions API (`graph.facebook.com`)**
   * Called server-side from WordPress when **Enable Meta Server-Side CAPI** is turned on with a valid Pixel ID and access token.
   * Sends event metadata, `event_id`, `event_source_url`, IP address, User Agent, `_fbp`/`_fbc`, and SHA-256 hashed customer identifiers (`em`, `ph`, `fn`, `ln`, `ct`, `st`, `zp`, `country`, `external_id`) when available.
   * Terms & Privacy: https://www.facebook.com/legal/terms and https://www.facebook.com/privacy/policy/

3. **Google Tag Manager (`www.googletagmanager.com`)**
   * Loaded only when an optional **GTM Container ID** (`GTM-XXXXXXX`) is entered by the site administrator.
   * Terms & Privacy: https://marketingplatform.google.com/about/analytics/tag-manager/use-policy/ and https://policies.google.com/privacy

== Frequently Asked Questions ==

= Do I need a separate server-side GTM (sGTM) or Stape server? =

No. WordPress acts as your first-party server-side endpoint (`/wp-json/wpcb/v1/event`) and dispatches events directly to Meta Conversions API (`graph.facebook.com`) with matching `event_id` deduplication.

= Does this work without WooCommerce? =

Yes. On standard WordPress sites without WooCommerce, it tracks `PageView`, `Search`, `ViewContent` on posts/pages, `Lead` on forms and custom CTA selectors, `CompleteRegistration` on signups, and pushes `dataLayer` events.

= How do I protect my Meta CAPI Access Token? =

You can store it in `wp-config.php` using `define( 'WPCB_META_ACCESS_TOKEN', 'your_token_here' );` instead of saving it in the database.

= Does this plugin include a cookie consent banner? =

No, it does not render a consent banner. However, it provides an optional **WP Consent API** gate and the `wpcb_allow_tracking` filter so you can integrate your preferred consent manager.

== Screenshots ==

1. Organized tabbed settings dashboard with live status pills and single-save workflow.
2. Meta Browser Pixel, direct server-side CAPI, multi-pixel, and delivery mode configuration.
3. System health checks, connectivity tester, and PII-free server delivery diagnostics log.

== Changelog ==

= 2.1.0 =
* Moved `AddToCart`, `InitiateCheckout`, `AddPaymentInfo`, and form `Lead` CAPI dispatches exclusively to server-side WordPress/WooCommerce/form hooks with shared `event_id` deduplication.
* Restricted `/wpcb/v1/event` solely to anonymous `PageView`, `ViewContent`, and `Search` beacons on cached pages (removing `AddToCart`, `InitiateCheckout`, `AddPaymentInfo`, `Lead`, and `user_fields` from the public REST endpoint).
* Hardened rate limiting to strictly use `REMOTE_ADDR` (`peer_ip()`) plus a global per-minute cap, ignoring untrusted proxy headers by default (`wpcb_trust_proxy_headers` filter).

= 2.0.9 =
* Refreshed `_fbc` whenever a newer `?fbclid=` arrives and added `localStorage` fallback restoration for `_fbc` and `_wpcb_vid`.
* Added consent-gated, HMAC-signed SHA-256 returning customer hash cookie (`_wpcb_uh`) so repeat visitors carry hashed match signals into `PageView`, `ViewContent`, `AddToCart`, and `InitiateCheckout`.
* Added WooCommerce shipping address fallback in `from_order()` and live checkout billing field enrichment for WooCommerce Blocks `AddPaymentInfo`.

= 2.0.8 =
* Expanded the in-admin **Setup & DataLayer Guide** tab into a complete English User Manual covering quick setup, Meta CAPI token generation, event deduplication matrix, COD order triggers, caching, GTM/GA4 configuration, and developer hooks.

= 2.0.7 =
* Captured tracking consent and attribution cookies (`_fbp`, `_fbc`, `_wpcb_vid`) on `woocommerce_checkout_create_order`, `woocommerce_store_api_checkout_update_order_from_request`, and `woocommerce_new_order` before `process_payment()` runs, preventing missing `fbp`/`fbc`/`external_id` on immediate CAPI `Purchase` events.
* Added live request cookie fallback and full-name splitting (`fn`/`ln` when `billing_last_name` is blank) in `from_order()`.

= 2.0.6 =
* Enforced consent gate (`wp_has_consent( 'marketing' )` & `wpcb_allow_tracking`) across tracking cookie creation, registration events, and WooCommerce order Purchase CAPI delivery, and enabled the consent gate option by default.
* Replaced REST `__return_true` permission callback with `rest_event_permission()` enforcing consent checks, mandatory same-host origin/referer validation, `Sec-Fetch-Site` check, and signed rotating HMAC request token verification.

= 2.0.5 =
* Updated `Tested up to` header to WordPress `7.1`.

= 2.0.4 =
* Renamed plugin to SEDS Conversion Bridge (`seds-conversion-bridge` text domain and slug) to comply with WordPress.org Plugin Directory naming guidelines.

= 2.0.3 =
* Updated WordPress.org plugin contributor metadata (`sedsofficial`).

= 2.0.2 =
* Improved Event Match Quality (EMQ): generate first-party `_fbp` and persistent visitor ID (`_wpcb_vid` for `external_id`) on initial load before async `fbevents.js` executes.
* Enriched CAPI `user_data` from WooCommerce customer session, GeoIP/Cloudflare country detection, and checkout form billing fields on `AddPaymentInfo`.
* Added hashed Browser Pixel Advanced Matching (`fbq('init', id, hashedUserData)`).

= 2.0.1 =
* Use standard `fbq('track', ...)` when a single Meta Pixel ID is configured (keeping `trackSingle` for multi-pixel setups).
* Added `window.WPConversionBridge.debug()` browser diagnostic helper and clearer Setup & DataLayer / Test Events guidance in admin.

= 2.0.0 =
* Rebuilt as a universal WordPress & WooCommerce plugin.
* Removed all site-specific and hardcoded country/currency assumptions.
* Added organized tabbed admin UI, live status bar, and Plugins page Settings action link.
* Added first-party `fbclid` to `_fbc` cookie capture and full SHA-256 EMQ customer fields (`fn`, `ln`, `ct`, `st`, `zp`, `country`, `external_id`).
* Added WooCommerce Cart & Checkout Blocks (Store API) tracking alongside classic hooks.
* Added multi-pixel support, configurable Purchase trigger statuses, Immediate vs Queue delivery mode, admin exclusion, and Lead / CompleteRegistration tracking.
* Added automatic legacy `nbcb_options` migration.

== Upgrade Notice ==

= 2.0.4 =
Renamed to SEDS Conversion Bridge for WordPress.org directory compliance while preserving existing `wpcb_options` settings.
