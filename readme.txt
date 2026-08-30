=== PayPlus Payment Gateway - Slim ===
Contributors: payplus
Tags: woocommerce, payments, credit-card, apple-pay, google-pay
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept WooCommerce payments through PayPlus: payment pages, Embedded card fields, and optional Google Pay or Apple Pay.

== Description ==

PayPlus Payment Gateway - Slim connects your WooCommerce store to the [PayPlus](https://www.payplus.co.il/) payment service. After you add API credentials from your PayPlus account, customers can pay with credit cards and other methods enabled on your PayPlus payment page.

Checkout modes:

* Redirect to a PayPlus-hosted payment page
* Payment page in an iframe (same page, next page, or popup)
* PayPlus Embedded (hosted card fields on your checkout)

Optional wallets (Google Pay, Apple Pay) use PayPlus and the official wallet APIs when you enable them in settings.

This plugin is an interface to a third-party service. A PayPlus merchant account is required. PayPlus may charge fees for processing; those fees are part of the service, not locked features inside this plugin.

= Service terms and privacy =

* PayPlus site: https://www.payplus.co.il/
* WordPress integration: https://www.payplus.co.il/wordpress
* PayPlus API documentation: https://docs.payplus.co.il/
* PayPlus terms and privacy: review the current legal pages on https://www.payplus.co.il/ and in your PayPlus merchant account before going live.

When a customer pays, this plugin sends order and customer details you already collect at checkout (name, email, phone, amount, currency, line items) to PayPlus so the transaction can be created and confirmed. PayPlus returns payment status to your store via callbacks.

Google Pay on the storefront may load Google’s Payments script (`https://pay.google.com/gp/p/js/pay.js`) only when Google Pay is enabled. See [Google Pay APIs](https://developers.google.com/pay/api).

Installing the plugin does not send store data to PayPlus until you save credentials and enable the gateway.

= Source code =

Unminified JavaScript for this plugin lives next to each `.min.js` file (for example `assets/js/admin-settings.js`, `assets/js/hosted-fields.js`, `assets/js/applePayScriptV2.js`).

`assets/js/payplus-hosted-fields.min.js` is the official PayPlus Hosted Fields browser SDK (`PayPlusHostedFieldsDom`). PayPlus distributes that SDK as a compiled bundle; it talks to PayPlus-hosted iframes. See https://docs.payplus.co.il/ and the plugin GitHub repository for how Slim wires that SDK.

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

= Where are logs? =

Enable logging in the gateway settings. Logs appear under WooCommerce → Status → Logs (`payplus-slim-payment`, `payplus-slim-callback`).

== Changelog ==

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

= 1.2.0 =
WordPress 7.1 compatibility header, Apple Pay association serving without writing to ABSPATH, and WordPress.org guideline packaging.
