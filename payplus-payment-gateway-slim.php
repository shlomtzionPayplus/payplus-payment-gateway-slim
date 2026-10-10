<?php
/**
 * Plugin Name: PayPlus Payment Gateway - Slim
 * Description: Accept WooCommerce payments through PayPlus: redirect, iframe, or popup payment pages, PayPlus Embedded card fields, and optional Google Pay or Apple Pay.
 * Plugin URI: https://www.payplus.co.il/wordpress
 * Version: 1.2.1
 * Requires Plugins: woocommerce
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * WC requires at least: 8.2
 * WC tested up to: 10.8
 * Author: PayPlus LTD
 * Author URI: https://www.payplus.co.il/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: payplus-payment-gateway-slim
 * Domain Path: /languages
 */

defined('ABSPATH') || exit;

define('PAYPLUS_SLIM_VERSION', '1.2.1');
define('PAYPLUS_SLIM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('PAYPLUS_SLIM_PLUGIN_URL', plugin_dir_url(__FILE__));
define('PAYPLUS_SLIM_PLUGIN_BASENAME', plugin_basename(__FILE__));

define('PAYPLUS_SLIM_API_URL_PRODUCTION', 'https://restapi.payplus.co.il/api/v1.0/');
define('PAYPLUS_SLIM_API_URL_DEV', 'https://restapidev.payplus.co.il/api/v1.0/');

add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-gateway.php';
    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-google-pay-gateway.php';
    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-google-pay.php';
    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-apple-pay-gateway.php';
    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-apple-pay.php';
    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-admin-menus.php';
    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-admin-order.php';
    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-invoice.php';

    add_filter('woocommerce_payment_gateways', function (array $gateways): array {
        $gateways[] = 'WC_PayPlus_Slim_Gateway';
        $gateways[] = 'WC_PayPlus_Slim_Google_Pay_Gateway';
        $gateways[] = 'WC_PayPlus_Slim_Apple_Pay_Gateway';
        return $gateways;
    });

    WC_PayPlus_Slim_Admin_Menus::init();
    WC_PayPlus_Slim_Admin_Order::init();
    WC_PayPlus_Slim_Invoice::init();
    WC_PayPlus_Slim_Apple_Pay::init();

    add_action('admin_enqueue_scripts', function (string $hook): void {
        global $current_section;

        if ($hook !== 'woocommerce_page_wc-settings') {
            return;
        }

        // Set by WooCommerce on its settings screen (load-{page}).
        $section = is_string($current_section) ? $current_section : '';
        if (!in_array($section, ['payplus-slim', 'payplus-slim-google-pay', 'payplus-slim-apple-pay'], true)) {
            return;
        }

        wp_enqueue_style(
            'payplus-slim-admin-settings',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/admin-settings.css',
            [],
            PAYPLUS_SLIM_VERSION
        );

        if ($section === 'payplus-slim') {
            wp_enqueue_script(
                'payplus-slim-admin-settings',
                PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/admin-settings.min.js',
                ['jquery'],
                PAYPLUS_SLIM_VERSION,
                true
            );
            wp_localize_script(
                'payplus-slim-admin-settings',
                'payplusSlimAdmin',
                [
                    'ajaxUrl'    => admin_url('admin-ajax.php'),
                    'adminNonce' => wp_create_nonce('payplus_slim_admin'),
                    'i18n'       => [
                        'noPassVatWarning' => __('Do not pass: no VAT will be sent to PayPlus.', 'payplus-payment-gateway-slim'),
                        'credentialsTesting' => __('Testing credentials…', 'payplus-payment-gateway-slim'),
                        'credentialsNeedKeys' => __('Enter API Key, Secret Key, and Payment Page UID first.', 'payplus-payment-gateway-slim'),
                        'credentialsFailed' => __('Credentials test failed.', 'payplus-payment-gateway-slim'),
                        'saveChanges' => __('Save changes', 'payplus-payment-gateway-slim'),
                        'coreSettings' => __('Core settings', 'payplus-payment-gateway-slim'),
                        'coreSettingsHintOn' => __('On: General, Display Mode, and API Credentials only.', 'payplus-payment-gateway-slim'),
                        'coreSettingsHintOff' => __('Off: General, Display Mode, API Credentials, PayPlus Embedded, Google Pay & Apple Pay, Orders & Transactions, and Logging.', 'payplus-payment-gateway-slim'),
                    ],
                ]
            );
        }
    });

    // Enqueue checkout assets for configured iframe/hosted-fields modes.
    add_action('wp_enqueue_scripts', function () {
        // Loading available gateways boots every installed gateway; only checkout needs it.
        if (!is_checkout()) {
            return;
        }
        $gateways = WC()->payment_gateways();
        if (!$gateways) {
            return;
        }
        $available = $gateways->get_available_payment_gateways();
        if (isset($available['payplus-slim'])) {
            $available['payplus-slim']->enqueue_checkout_scripts(
                isset($available['payplus-slim-google-pay']),
                isset($available['payplus-slim-apple-pay'])
            );
        }
    });

    $get_primary_gateway = static function (): ?WC_PayPlus_Slim_Gateway {
        if (!function_exists('WC') || !WC()->payment_gateways()) {
            return null;
        }
        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway  = $gateways['payplus-slim'] ?? null;

        return $gateway instanceof WC_PayPlus_Slim_Gateway ? $gateway : null;
    };

    // Storefront endpoints use wc-ajax (Stripe-style). Admin-only stays on admin-ajax.
    add_action('wc_ajax_payplus_slim_check_order', static function () use ($get_primary_gateway): void {
        $gateway = $get_primary_gateway();
        if (!$gateway) {
            wp_send_json_error(null, 500);
        }
        $gateway->ajax_check_order();
    });

    add_action('wc_ajax_payplus_slim_confirm_hosted', static function () use ($get_primary_gateway): void {
        $gateway = $get_primary_gateway();
        if (!$gateway) {
            wp_send_json_error(['message' => 'Gateway not available'], 500);
        }
        $gateway->confirm_hosted_payment();
    });

    add_action('wc_ajax_payplus_slim_update_hosted', static function () use ($get_primary_gateway): void {
        $gateway = $get_primary_gateway();
        if (!$gateway) {
            wp_send_json_error(['message' => 'Gateway not available'], 500);
        }
        $gateway->ajax_update_hosted_amount();
    });

    add_action('wc_ajax_payplus_slim_regenerate_hosted', static function () use ($get_primary_gateway): void {
        $gateway = $get_primary_gateway();
        if (!$gateway) {
            wp_send_json_error(['message' => 'Gateway not available'], 500);
        }
        $gateway->ajax_regenerate_hosted();
    });

    add_action('wc_ajax_payplus_slim_hosted_ready', static function () use ($get_primary_gateway): void {
        $gateway = $get_primary_gateway();
        if (!$gateway) {
            wp_send_json_error(['message' => 'Gateway not available'], 500);
        }
        $gateway->ajax_hosted_ready();
    });

    add_action('wc_ajax_payplus_slim_get_payment_link', static function () use ($get_primary_gateway): void {
        $gateway = $get_primary_gateway();
        if (!$gateway) {
            wp_send_json_error(['message' => 'Gateway not available'], 500);
        }
        $gateway->ajax_get_payment_link();
    });

    // AJAX: verify API credentials from gateway settings (admin-ajax is correct here).
    add_action('wp_ajax_payplus_slim_test_credentials', function () {
        if (!function_exists('WC') || !WC()->payment_gateways()) {
            wp_send_json_error(['message' => 'WooCommerce is not available'], 500);
        }

        $gateways = WC()->payment_gateways()->payment_gateways();
        if (isset($gateways['payplus-slim']) && is_callable([$gateways['payplus-slim'], 'ajax_test_credentials'])) {
            $gateways['payplus-slim']->ajax_test_credentials();
            return;
        }

        wp_send_json_error(['message' => 'PayPlus Slim gateway not available'], 500);
    });

    // AJAX: admin charges (captures) a J5 authorization from the order screen.
    add_action('wp_ajax_payplus_slim_capture_authorization', static function () use ($get_primary_gateway): void {
        $gateway = $get_primary_gateway();
        if (!$gateway) {
            wp_send_json_error(['message' => 'PayPlus Slim gateway not available'], 500);
        }
        $gateway->ajax_capture_authorization();
    });

}, 20);

add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
        return;
    }

    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/blocks/class-wc-payplus-slim-blocks.php';

    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function (Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry) {
            $registry->register(new WC_PayPlus_Slim_Blocks());
            $registry->register(new WC_PayPlus_Slim_Google_Pay_Blocks());
            $registry->register(new WC_PayPlus_Slim_Apple_Pay_Blocks());
        }
    );
});
