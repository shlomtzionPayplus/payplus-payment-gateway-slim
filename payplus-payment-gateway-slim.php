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
 * Text Domain: payplus-slim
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

    add_filter('woocommerce_payment_gateways', function (array $gateways): array {
        $gateways[] = 'WC_PayPlus_Slim_Gateway';
        return $gateways;
    });

    // Enqueue frontend scripts for popup mode
    add_action('wp_enqueue_scripts', function () {
        $gateways = WC()->payment_gateways();
        if (!$gateways) {
            return;
        }
        $available = $gateways->get_available_payment_gateways();
        if (isset($available['payplus-slim'])) {
            $available['payplus-slim']->enqueue_checkout_scripts();
        }
    });

    // AJAX: order status polling for popup mode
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

        $completed = in_array($order->get_status(), ['processing', 'completed'], true);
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

    // Hook order processed to update hosted page with real order data
    add_action('woocommerce_checkout_order_processed', function ($order_id, $posted_data, $order) {
        $gateways = WC()->payment_gateways()->get_available_payment_gateways();
        if (isset($gateways['payplus-slim'])) {
            $gateways['payplus-slim']->on_checkout_order_processed($order_id, $posted_data, $order);
        }
    }, 10, 3);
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
        }
    );
});
