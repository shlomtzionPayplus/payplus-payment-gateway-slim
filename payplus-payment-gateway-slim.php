<?php
/**
 * Plugin Name: PayPlus Payment Gateway - Slim
 * Description: Slim PayPlus payment gateway - redirect to PayPlus payment page only.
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

define('PAYPLUS_SLIM_API_URL_PRODUCTION', 'https://restapi.payplus.co.il/api/v1.0/');
define('PAYPLUS_SLIM_API_URL_DEV', 'https://restapidev.payplus.co.il/api/v1.0/');

add_action('plugins_loaded', 'payplus_slim_init', 20);

function payplus_slim_init()
{
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    require_once PAYPLUS_SLIM_PLUGIN_DIR . 'includes/class-wc-payplus-slim-gateway.php';

    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'WC_PayPlus_Slim_Gateway';
        return $gateways;
    });
}
