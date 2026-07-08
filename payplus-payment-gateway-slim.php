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
