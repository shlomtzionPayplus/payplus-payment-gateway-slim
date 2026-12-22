<?php
defined('ABSPATH') || exit;

/**
 * Dedicated PayPlus Slim admin menu + toolbar shortcuts.
 */
class WC_PayPlus_Slim_Admin_Menus
{
    private const SETTINGS_OPTION = 'woocommerce_payplus-slim_settings';

    public static function init(): void
    {
        add_action('admin_menu', [__CLASS__, 'register_woocommerce_submenu'], 99);
        add_action('admin_bar_menu', [__CLASS__, 'register_admin_bar_menu'], 100);
    }

    public static function is_enabled(): bool
    {
        return self::setting_is_on('enable_dedicated_admin_menus', 'yes');
    }

    public static function admin_bar_is_enabled(): bool
    {
        return self::setting_is_on('enable_admin_bar_link', 'no');
    }

    private static function setting_is_on(string $key, string $default): bool
    {
        $settings = get_option(self::SETTINGS_OPTION, []);
        if (!is_array($settings)) {
            $settings = [];
        }

        return ($settings[$key] ?? $default) === 'yes';
    }

    public static function get_settings_url(): string
    {
        return admin_url('admin.php?page=wc-settings&tab=checkout&section=payplus-slim');
    }

    public static function register_woocommerce_submenu(): void
    {
        if (!self::is_enabled() || !current_user_can('manage_woocommerce')) {
            return;
        }

        // Direct WC settings deep-link (same pattern as the classic PayPlus menus).
        add_submenu_page(
            'woocommerce',
            __('PayPlus Slim', 'payplus-payment-gateway-slim'),
            __('PayPlus Slim', 'payplus-payment-gateway-slim'),
            'manage_woocommerce',
            'admin.php?page=wc-settings&tab=checkout&section=payplus-slim'
        );
    }

    /**
     * @param WP_Admin_Bar $admin_bar
     */
    public static function register_admin_bar_menu($admin_bar): void
    {
        if (!self::admin_bar_is_enabled() || !is_admin_bar_showing() || !current_user_can('manage_woocommerce')) {
            return;
        }

        $admin_bar->add_menu([
            'id'    => 'payplus-slim-toolbar',
            'title' => __('PayPlus Slim', 'payplus-payment-gateway-slim'),
            'href'  => self::get_settings_url(),
            'meta'  => [
                'title' => __('PayPlus Slim settings', 'payplus-payment-gateway-slim'),
            ],
        ]);
    }
}
