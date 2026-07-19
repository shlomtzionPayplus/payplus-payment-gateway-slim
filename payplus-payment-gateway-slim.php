<?php
/**
 * Plugin Name: PayPlus Payment Gateway - Slim
 * Description: Slim PayPlus payment gateway - redirect to PayPlus payment page.
 * Plugin URI: https://www.payplus.co.il/wordpress
 * Version: 1.0.0
 * Requires Plugins: woocommerce
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: PayPlus LTD
 * Author URI: https://www.payplus.co.il/
 * License: GPLv2 or later
 * Text Domain: payplus-payment-gateway-slim
 * Domain Path: /languages
 */

defined('ABSPATH') || exit;

define('PAYPLUS_SLIM_VERSION', '1.0.0');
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
    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-express-checkout.php';
    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-admin-menus.php';
    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-admin-order.php';

    add_filter('woocommerce_payment_gateways', function (array $gateways): array {
        $gateways[] = 'WC_PayPlus_Slim_Gateway';
        $gateways[] = 'WC_PayPlus_Slim_Google_Pay_Gateway';
        $gateways[] = 'WC_PayPlus_Slim_Apple_Pay_Gateway';
        return $gateways;
    });

    WC_PayPlus_Slim_Admin_Menus::init();
    WC_PayPlus_Slim_Admin_Order::init();
    WC_PayPlus_Slim_Apple_Pay::init();
    WC_PayPlus_Slim_Express_Checkout::init();

    add_action('admin_enqueue_scripts', function (string $hook): void {
        if ($hook !== 'woocommerce_page_wc-settings') {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';
        if (!in_array($section, ['payplus-slim', 'payplus-slim-google-pay', 'payplus-slim-apple-pay'], true)) {
            return;
        }

        wp_enqueue_style(
            'payplus-slim-admin-settings',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/admin-settings.css',
            [],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/css/admin-settings.css')
        );

        if ($section === 'payplus-slim') {
            wp_enqueue_script(
                'payplus-slim-admin-settings',
                PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/admin-settings.min.js',
                ['jquery'],
                (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/js/admin-settings.min.js'),
                true
            );
            wp_localize_script(
                'payplus-slim-admin-settings',
                'payplusSlimAdmin',
                [
                    'ajaxUrl'    => admin_url('admin-ajax.php'),
                    'nonce'      => wp_create_nonce('payplus_slim_express'),
                    'adminNonce' => wp_create_nonce('payplus_slim_admin'),
                    'i18n'       => [
                        'noPassVatWarning' => __('Do not pass: no VAT will be sent to PayPlus.', 'payplus-payment-gateway-slim'),
                        'credentialsTesting' => __('Testing credentials…', 'payplus-payment-gateway-slim'),
                        'credentialsNeedKeys' => __('Enter API Key, Secret Key, and Payment Page UID first.', 'payplus-payment-gateway-slim'),
                        'credentialsFailed' => __('Credentials test failed.', 'payplus-payment-gateway-slim'),
                    ],
                ]
            );
        }
    });

    // Enqueue checkout assets for configured iframe/hosted-fields modes.
    add_action('wp_enqueue_scripts', function () {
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

    // AJAX: order status polling for payment-page iframe modes.
    $poll_handler = function () {
        check_ajax_referer('payplus_slim_poll', 'nonce');

        $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        if (!$order_id) {
            wp_send_json_error(null, 400);
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            wp_send_json_error(null, 404);
        }

        $completed = in_array($order->get_status(), ['processing', 'completed', 'on-hold'], true);
        wp_send_json_success(['completed' => $completed]);
    };

    add_action('wp_ajax_payplus_slim_check_order', $poll_handler);
    add_action('wp_ajax_nopriv_payplus_slim_check_order', $poll_handler);

    // AJAX: confirm hosted fields payment
    $hosted_confirm_handler = function () {
        $gateways = WC()->payment_gateways()->get_available_payment_gateways();
        if (isset($gateways['payplus-slim'])) {
            $gateways['payplus-slim']->confirm_hosted_payment();
        } else {
            wp_send_json_error(['message' => 'Gateway not available'], 500);
        }
    };

    add_action('wp_ajax_payplus_slim_confirm_hosted', $hosted_confirm_handler);
    add_action('wp_ajax_nopriv_payplus_slim_confirm_hosted', $hosted_confirm_handler);

    // AJAX: update hosted page amount (cart changed)
    $hosted_update_handler = function () {
        $gateways = WC()->payment_gateways()->get_available_payment_gateways();
        if (isset($gateways['payplus-slim'])) {
            $gateways['payplus-slim']->ajax_update_hosted_amount();
        } else {
            wp_send_json_error(['message' => 'Gateway not available'], 500);
        }
    };

    add_action('wp_ajax_payplus_slim_update_hosted', $hosted_update_handler);
    add_action('wp_ajax_nopriv_payplus_slim_update_hosted', $hosted_update_handler);

    // AJAX: regenerate hosted page (after double-transaction block or page expiry)
    $hosted_regenerate_handler = function () {
        $gateways = WC()->payment_gateways()->get_available_payment_gateways();
        if (isset($gateways['payplus-slim'])) {
            $gateways['payplus-slim']->ajax_regenerate_hosted();
        } else {
            wp_send_json_error(['message' => 'Gateway not available'], 500);
        }
    };

    add_action('wp_ajax_payplus_slim_regenerate_hosted', $hosted_regenerate_handler);
    add_action('wp_ajax_nopriv_payplus_slim_regenerate_hosted', $hosted_regenerate_handler);

    // AJAX: verify API credentials from gateway settings (always load gateways,
    // including when the method is disabled — do not use get_available_*).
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
            $registry->register(new WC_PayPlus_Slim_Express_Google_Pay_Blocks());
        }
    );
});
