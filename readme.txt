=== GHAROON (قارون) ===
Contributors: alirezabgl
Tags: gold price, silver price, currency ticker, iran gold, price ticker
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Display live 18K gold, coin, silver, USD, and Bitcoin prices in Toman or Rial in a sticky top/bottom bar or via shortcode.

== Description ==

**GHAROON (قارون)** is a lightweight WordPress plugin for displaying live prices of 18K Gold, Gold Coin (Sekkeh), Silver, USD, and Bitcoin in Iranian Toman or Rial.

= Key Features =
* **Global Sticky Bar:** Display a customizable live price ticker at the top or bottom of every page.
* **Shortcode Support:** Embed prices anywhere using `[gharoon_prices]` or `[gharoon_prices layout="card"]`.
* **Multiple Data Sources:**
  * TGJU (Iranian market prices)
  * International spot prices (Gold-API + USD exchange rate)
  * Custom JSON API with configurable endpoint, header, and JSON key paths
  * Manual price entry mode
* **Performance & Caching:** Built-in WordPress Transient caching and WP-Cron background updates to keep your site fast, plus optional AJAX live refresh.
* **Customizable UI:** Supports Toman/Rial units, Persian or English digits, dark/light themes, price change indicators, and sparkline charts.

== External services ==

This plugin connects to external third-party APIs from your WordPress server (via WP-Cron and server-side HTTP GET requests) solely to retrieve public market price data. No user, visitor, or site tracking data is sent to any external service.

* **TGJU (Iranian Gold and Currency Information Network)**
  * Endpoints: `https://call.tgju.org/ajax.json`, `https://call1.tgju.org/ajax.json`
  * Purpose & Data: Used when the source mode is set to `tgju` (or as a USD rate fallback) to fetch public gold, coin, silver, and currency prices. Only an empty server-side HTTP GET request is sent; no user data is transmitted.
  * Terms & Policies: https://www.tgju.org/terms (TGJU does not publish a separate privacy policy URL; no personal data is sent by this plugin.)

* **Nobitex**
  * Endpoints: `https://api.nobitex.ir/v2/orderbook/USDTIRT`, `https://api.nobitex.ir/v2/orderbook/BTCIRT`
  * Purpose & Data: Used to fetch public USDT/IRT and BTC/IRT orderbook rates for currency conversion and Bitcoin pricing. Only a server-side HTTP GET request is sent; no user data is transmitted.
  * Terms & Policies: https://nobitex.ir/policies/terms/ | https://nobitex.ir/policies/

* **Gold-API**
  * Endpoint: `https://api.gold-api.com/price/`
  * Purpose & Data: Used when the source mode is set to `international` to fetch global gold and silver spot prices in USD. Only the metal symbol (`XAU` or `XAG`) is requested via server-side GET; no user data is transmitted.
  * Terms of Service: https://www.gold-api.com/terms
  * Privacy Policy: https://www.gold-api.com/privacy

* **Coinbase**
  * Endpoint: `https://api.coinbase.com/v2/prices/BTC-USD/spot`
  * Purpose & Data: Used as a fallback to fetch the public BTC/USD spot price. Only a server-side HTTP GET request is sent; no user data is transmitted.
  * Terms of Service: https://www.coinbase.com/legal/user_agreement
  * Privacy Policy: https://www.coinbase.com/legal/privacy

* **Custom API (Optional)**
  * If you choose the `custom_api` mode, the plugin sends requests only to the HTTPS endpoint you configure in the plugin settings.

== Installation ==

1. Upload the `gharoon` folder to the `/wp-content/plugins/` directory, or install the plugin ZIP file through the WordPress Plugins screen.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **GHAROON** settings in the WordPress admin sidebar to choose your price source, currency unit (Toman or Rial), and display position.

== Frequently Asked Questions ==

= Does this plugin slow down my website? =
No. Prices are cached using WordPress Transients and refreshed in the background via WP-Cron according to your configured cache interval.

= How do I display prices inside a post or page? =
Use the `[gharoon_prices]` shortcode for a compact bar, or `[gharoon_prices layout="card"]` for a card layout.

= Can I enter prices manually without using an external API? =
Yes. Select **Manual** as the price source in the plugin settings and enter your desired prices.

== Changelog ==

= 1.1.1 =
* Enqueued admin menu icon inline styles properly via `wp_add_inline_style()`.
* Removed external CDN font loading to comply with WordPress.org no-offloading guidelines.
* Updated `readme.txt` external service disclosures with verified Terms/Privacy links.

= 1.0.9 =
* Prepared plugin metadata and external service disclosures for WordPress.org repository submission.
* Disabled external Google Fonts loading by default (opt-in via `gharoon_load_google_fonts` filter) for better privacy compliance.
* Improved SSRF validation for custom API URLs and added unit tests.
