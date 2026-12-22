=== PayPlus Payment Gateway - Slim ===
Contributors: payplus
Tags: woocommerce, payments, credit-card, apple-pay, google-pay
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept WooCommerce payments through PayPlus: redirect, iframe, or popup payment pages, Embedded card fields, and optional Google Pay or Apple Pay.

== Description ==

PayPlus Payment Gateway - Slim connects your WooCommerce store to the [PayPlus](https://www.payplus.co.il/) payment service. After you add API credentials from your PayPlus account, customers can pay with credit cards and other methods enabled on your PayPlus payment page.

Checkout modes:

* Redirect to a PayPlus-hosted payment page
* Payment page in an iframe (same page, next page, or popup)
* PayPlus Embedded (hosted card fields on your checkout)

Optional wallets (Google Pay, Apple Pay) use PayPlus and the official wallet APIs when you enable them in settings.

This plugin is an interface to a third-party service. A PayPlus merchant account is required. PayPlus may charge fees for processing; those fees are part of the service, not locked features inside this plugin.

Installing the plugin does not send any data anywhere. Nothing is sent to PayPlus until you save API credentials and enable the gateway. See "External services" below for exactly what is sent and when.

= Source code =

Unminified JavaScript for this plugin lives next to each `.min.js` file (for example `assets/js/admin-settings.js`, `assets/js/hosted-fields.js`, `assets/js/blocks.js`, `assets/js/order-pay.js`, `assets/js/applePayScriptV2.js`). Minified files are built with Terser, for example:

`npx terser assets/js/hosted-fields.js -c -m -o assets/js/hosted-fields.min.js`

`assets/js/payplus-hosted-fields.min.js` is the PayPlus Hosted Fields browser SDK (`PayPlusHostedFieldsDom`) v1.4.4, maintained by PayPlus. It is the unmodified `dist/payplus-hosted-fields.min.js` from the npm package:

* npm: https://www.npmjs.com/package/payplus-hosted-fields
* Source: https://github.com/PayPlus-Gateway/PayPlusHostedFields
* Build instructions and usage sample: https://github.com/PayPlus-Gateway/hosted-fields-sample

== External services ==

This plugin connects to the services below. Each one is needed for the payment feature it supports; none of them is used for tracking or analytics.

= PayPlus payment API =

PayPlus (PayPlus LTD, Israel) is the payment processor this gateway is built for. The plugin calls the PayPlus REST API at `https://restapi.payplus.co.il` (or `https://restapidev.payplus.co.il` in sandbox mode).

* When a customer places an order with PayPlus (or opens checkout in Embedded mode): the plugin sends the order number, amount, currency, line items, shipping and fees, the customer's billing name, email, phone, and address, and the WooCommerce customer ID if the customer is logged in, to create a payment page or Embedded card-fields session.
* After payment: the plugin requests the transaction status from PayPlus to confirm the order, and PayPlus sends a signed callback to your store with the transaction result (status, transaction and approval numbers, last four card digits, card brand, expiry).
* When an administrator refunds an order: the transaction UID and refund amount.
* When an administrator clicks "Verify credentials": the API key, secret key, payment page UID, and the site admin email, to open a sample payment page. No order is created.
* When Invoice+ document links are enabled: the transaction UID, to look up the invoice and receipt documents PayPlus created for the order.

= PayPlus payment pages and Embedded card fields =

Depending on the display mode, the customer is redirected to a PayPlus payment page, or a PayPlus page or PayPlus-hosted card fields (iframes) are loaded on your checkout. Card number, expiry, and CVV are entered directly into PayPlus and never pass through your store. When 3D Secure is required, the card issuer's verification page is also shown inside a PayPlus-provided frame.

PayPlus terms of service and privacy policy:

* Hebrew: https://www.payplus.co.il/privacy
* English: https://www.payplus.co.il/en/privacy
* 3D Secure terms: https://www.payplus.co.il/3ds-terms

= Google Pay =

Only when a Google Pay option is enabled in the settings, the storefront loads Google's Payments script from `https://pay.google.com/gp/p/js/pay.js` to check whether the shopper's browser can pay with Google Pay and to show the button. Google receives the standard browser request data (such as IP address and user agent) when the script loads. The payment itself is processed by PayPlus.

* Google Pay API terms of service: https://payments.developers.google.com/terms/sellertos
* Google privacy policy: https://policies.google.com/privacy

= Apple Pay =

Only when an Apple Pay option is enabled, the plugin uses the Apple Pay feature built into Safari (`ApplePaySession`); no Apple script is loaded. The plugin serves the PayPlus Apple Pay domain association file at `/.well-known/apple-developer-merchantid-domain-association` so Apple can verify your domain. The payment itself is processed by PayPlus.

* Apple Pay acceptable use guidelines for websites: https://developer.apple.com/apple-pay/acceptable-use-guidelines-for-websites/
* Apple privacy policy: https://www.apple.com/legal/privacy/

== Installation ==

1. Install and activate WooCommerce.
2. Upload this plugin to `/wp-content/plugins/payplus-payment-gateway-slim/` or install the zip from Plugins → Add New.
3. Activate **PayPlus Payment Gateway - Slim**.
4. Go to WooCommerce → Settings → Payments → PayPlus Slim.
5. Enter production or sandbox API Key, Secret Key, and Payment Page UID from your PayPlus account.
6. Use **Verify credentials** to open a sample payment page (no WooCommerce order is created).
7. Choose a display mode and save.

== Frequently Asked Questions ==

= Do I need a PayPlus account? =

Yes. Create one at https://www.payplus.co.il/ and copy API credentials from the PayPlus dashboard.

= Does this plugin lock features behind a paid upgrade? =

No. All plugin code is included. PayPlus processes payments as a paid service under their own pricing.

= Why is there a “Powered by PayPlus” option? =

WordPress.org requires checkout credits added by the plugin to be optional and off by default. PayPlus-hosted payment pages may still show PayPlus branding on their own domain.

= How is the plugin translated? =

Translations are managed on translate.wordpress.org and installed automatically by WordPress. A translation template is included at `languages/payplus-payment-gateway-slim.pot`.

= Where are logs? =

Enable logging in the gateway settings. Logs appear under WooCommerce → Status → Logs (`payplus-slim-payment`, `payplus-slim-callback`).

== Changelog ==

= 1.2.2 =
* Security: the return URL sends customers to the order-received page with the order key only when the request belongs to that order (order key, checkout session, logged-in customer, or a payment page created for the order). Other requests are asked to verify the order email before order details are shown. (Reported by Mike Reavey)
* Payment completion re-reads the order as saved after taking the payment lock (including WooCommerce HPOS Data Caching), so a return and a callback arriving together cannot complete the same order twice.
* The WooCommerce → PayPlus Slim side menu is on by default. The admin-bar link is now a separate setting, off by default.
* Tested up to WordPress 7.2; the settings screen works with jQuery 4.

= 1.2.1 =
* Security: a PayPlus payment can only confirm the order it was made for. Return URLs and hosted-fields confirmations can no longer point an order at another order's payment page, and a payment check is rejected unless its order number, amount, and currency match.
* Security: callback data is read only from the signed request body.
* Support PayPlus payment pages set to return by POST.
* Order status settings: new "Payment Completed" option (on by default) that runs payment_complete() on every successful charge regardless of status; Successful Order Status accepts Default Woo or any WooCommerce status; new Failure Order Status. Authorization orders are always On Hold.
* Invoice+: the document is looked up from the transaction stored on the order and is shown only when PayPlus reports that same transaction, the same order number, and the same amount. A payment-page id is checked only when the answer includes one. Card or payment-method details are not used, so another store sharing these credentials cannot attach its document.
* Charge J5 authorizations from the order screen (full or lower amount); the order then follows the Payment Completed and Successful Order Status settings, never stays On Hold or Pending once charged, and shows the charge as PayPlus reports it. Uncharged authorizations show "Approved, not paid".
* The order's payment method follows the method actually used on the PayPlus page.
* Checkout scripts no longer load payment gateways on non-checkout pages.
* Document external services and the PayPlus Hosted Fields SDK source.
* Load order-pay scripts through wp_enqueue_script.
* Store and log only sanitized PayPlus callback data.
* Apple Pay domain association data ships inside a PHP file.
* Translations are delivered by translate.wordpress.org.

= 1.2.0 =
* Optional Invoice+ document links on WooCommerce orders (looked up by transaction UUID, cached on the order).
* Document compatibility as tested up to WordPress 7.1.
* Serve the Apple Pay domain association file from the plugin at /.well-known/ without writing into the WordPress root.
* Make the Embedded “Powered by PayPlus” checkout credit optional and off by default.
* Verify credentials now follows Hide Other Payment Methods and opens the credit-card page instead of Bit.
* Dedicated WooCommerce / admin-bar shortcuts default off.
* Add WordPress.org readme, GPLv2 license file, and readable Apple Pay bridge source.

= 1.0.0 =
* Initial Slim gateway: payment pages, Embedded fields, Google Pay, Apple Pay, and credential verification.

== Upgrade Notice ==

= 1.2.2 =
Security update for the return URL, safer payment completion when a return and a callback arrive together, and WordPress 7.2 compatibility.

= 1.2.1 =
WordPress.org review updates: external services documentation, enqueued scripts, and sanitized callback storage.

= 1.2.0 =
WordPress 7.1 compatibility header, Apple Pay association serving without writing to ABSPATH, and WordPress.org guideline packaging.
