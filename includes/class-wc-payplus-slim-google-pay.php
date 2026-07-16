<?php
defined('ABSPATH') || exit;

/**
 * Google Pay helpers for PayPlus Slim.
 */
class WC_PayPlus_Slim_Google_Pay
{
    public const AVAILABILITY_HANDLE = 'payplus-slim-google-pay-availability';

    /**
     * Register + enqueue the Google Pay availability helper.
     * Safe to call multiple times (idempotent localize/enqueue).
     */
    public static function enqueue_availability_script(): string
    {
        $handle = self::AVAILABILITY_HANDLE;
        $src    = PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/google-pay-availability.min.js';
        $path   = PAYPLUS_SLIM_PLUGIN_DIR . 'assets/js/google-pay-availability.min.js';

        if (!wp_script_is($handle, 'registered')) {
            wp_register_script(
                $handle,
                $src,
                [],
                (string) filemtime($path),
                true
            );
        }

        $settings = get_option('woocommerce_payplus-slim_settings', []);
        $sandbox  = is_array($settings) && ($settings['api_test_mode'] ?? 'no') === 'yes';

        wp_localize_script(
            $handle,
            'payplusSlimGooglePayAvailability',
            [
                'environment' => $sandbox ? 'TEST' : 'PRODUCTION',
                'currency'    => get_woocommerce_currency(),
            ]
        );

        wp_enqueue_script($handle);

        return $handle;
    }
}
