<?php
defined('ABSPATH') || exit;

/**
 * Apple Pay domain association + parent-page bridge helpers.
 */
class WC_PayPlus_Slim_Apple_Pay
{
    public const ASSOCIATION_FILE = 'apple-developer-merchantid-domain-association';

    public static function init(): void
    {
        add_action('init', [__CLASS__, 'maybe_deploy_domain_association'], 20);
        add_action('admin_notices', [__CLASS__, 'admin_notices']);
    }

    /**
     * Deploy Apple’s merchant domain association file to the site root.
     * Required for real-device Safari Apple Pay when ApplePaySession runs on the storefront.
     */
    public static function maybe_deploy_domain_association(): void
    {
        if (!self::should_support_apple_pay()) {
            return;
        }

        self::deploy_domain_association();
    }

    public static function should_support_apple_pay(): bool
    {
        $settings = get_option('woocommerce_payplus-slim_settings', []);
        if (!is_array($settings) || ($settings['enabled'] ?? 'no') !== 'yes') {
            return false;
        }

        if (($settings['enable_apple_pay_button'] ?? 'no') === 'yes') {
            return true;
        }

        if (($settings['embedded_enable_apple_pay'] ?? 'no') === 'yes') {
            return true;
        }

        $iframe_modes = ['popup_iframe', 'inline_iframe', 'iframe_page'];
        $display_mode = $settings['display_mode'] ?? 'redirect';
        $auto_load    = ($settings['auto_load_apple_pay_script'] ?? 'yes') === 'yes';

        return $auto_load && in_array($display_mode, $iframe_modes, true);
    }

    public static function deploy_domain_association(): bool
    {
        $source = PAYPLUS_SLIM_PLUGIN_DIR . self::ASSOCIATION_FILE;
        $dest_dir = trailingslashit(ABSPATH) . '.well-known';
        $dest     = $dest_dir . '/' . self::ASSOCIATION_FILE;

        if (file_exists($dest)) {
            return true;
        }

        if (!file_exists($source)) {
            return false;
        }

        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        if (!WP_Filesystem()) {
            // Fallback without WP_Filesystem (common on local/dev).
            if (!is_dir($dest_dir) && !wp_mkdir_p($dest_dir)) {
                return false;
            }
            return (bool) copy($source, $dest);
        }

        global $wp_filesystem;

        if (!$wp_filesystem->is_dir($dest_dir) && !$wp_filesystem->mkdir($dest_dir)) {
            return false;
        }

        return (bool) $wp_filesystem->copy($source, $dest, true);
    }

    public static function association_file_is_deployed(): bool
    {
        return file_exists(trailingslashit(ABSPATH) . '.well-known/' . self::ASSOCIATION_FILE);
    }

    public static function get_bridge_script_url(): string
    {
        return PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/applePayScriptV2.min.js?ver='
            . rawurlencode((string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/js/applePayScriptV2.min.js'));
    }

    public static function admin_notices(): void
    {
        if (!current_user_can('manage_woocommerce') || !self::should_support_apple_pay()) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';

        $on_payplus_settings = $page === 'wc-settings' && $tab === 'checkout'
            && in_array($section, ['payplus-slim', 'payplus-slim-apple-pay'], true);

        if (!$on_payplus_settings) {
            return;
        }

        if (!is_ssl()) {
            echo '<div class="notice notice-warning"><p>'
                . esc_html__('Apple Pay requires HTTPS. Real iPhones will not open the Apple Pay sheet over HTTP.', 'payplus-payment-gateway-slim')
                . '</p></div>';
        }

        if (!self::association_file_is_deployed() && !self::deploy_domain_association()) {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('Could not deploy the Apple Pay domain association file to /.well-known/. Real-device Apple Pay needs that file on this store’s HTTPS domain (and the domain registered with PayPlus).', 'payplus-payment-gateway-slim')
                . '</p></div>';
        }
    }
}
