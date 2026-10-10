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
        add_action('parse_request', [__CLASS__, 'maybe_serve_domain_association'], 0);
        add_action('admin_notices', [__CLASS__, 'admin_notices']);
    }

    /**
     * Serve Apple’s merchant domain association file from the plugin
     * at /.well-known/… without writing outside the plugin directory.
     *
     * @param WP $wp WordPress request object.
     */
    public static function maybe_serve_domain_association($wp): void
    {
        if (!self::request_is_association_file()) {
            return;
        }

        $content = self::association_content();
        if ($content === '') {
            return;
        }

        status_header(200);
        header('Content-Type: text/plain; charset=us-ascii');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=3600');

        echo esc_html($content);
        exit;
    }

    /**
     * Apple's association file is a hex string; anything else is not served.
     */
    private static function association_content(): string
    {
        $path = PAYPLUS_SLIM_PLUGIN_DIR . 'includes/apple-pay-domain-association.php';
        if (!is_readable($path)) {
            return '';
        }

        $content = include $path;

        return (is_string($content) && $content !== '' && ctype_xdigit($content)) ? $content : '';
    }

    private static function request_is_association_file(): bool
    {
        $request_uri = isset($_SERVER['REQUEST_URI'])
            ? esc_url_raw(wp_unslash((string) $_SERVER['REQUEST_URI']))
            : '';
        $request_path = (string) wp_parse_url($request_uri, PHP_URL_PATH);
        $expected     = (string) wp_parse_url(
            home_url('/.well-known/' . self::ASSOCIATION_FILE),
            PHP_URL_PATH
        );

        return untrailingslashit($request_path) === untrailingslashit($expected);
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

        $iframe_modes = ['popup_iframe', 'inline_iframe', 'iframe_page'];
        $display_mode = $settings['display_mode'] ?? 'redirect';
        $auto_load    = ($settings['auto_load_apple_pay_script'] ?? 'yes') === 'yes';

        return $auto_load && in_array($display_mode, $iframe_modes, true);
    }

    public static function association_file_is_available(): bool
    {
        return self::association_content() !== '';
    }

    public static function get_bridge_script_url(): string
    {
        return PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/applePayScriptV2.min.js?ver='
            . rawurlencode(PAYPLUS_SLIM_VERSION);
    }

    public static function admin_notices(): void
    {
        global $current_tab, $current_section;

        if (!current_user_can('manage_woocommerce') || !self::should_support_apple_pay()) {
            return;
        }

        // $current_tab / $current_section are set by WooCommerce on its settings screen.
        $screen              = function_exists('get_current_screen') ? get_current_screen() : null;
        $on_payplus_settings = $screen && $screen->id === 'woocommerce_page_wc-settings'
            && $current_tab === 'checkout'
            && in_array($current_section, ['payplus-slim', 'payplus-slim-apple-pay'], true);

        if (!$on_payplus_settings) {
            return;
        }

        if (!is_ssl()) {
            echo '<div class="notice notice-warning"><p>'
                . esc_html__('Apple Pay requires HTTPS. Real iPhones will not open the Apple Pay sheet over HTTP.', 'payplus-payment-gateway-slim')
                . '</p></div>';
        }

        if (!self::association_file_is_available()) {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('The Apple Pay domain association file is missing from the plugin. Real-device Apple Pay needs that file served at /.well-known/ on this store’s HTTPS domain (and the domain registered with PayPlus).', 'payplus-payment-gateway-slim')
                . '</p></div>';
        }
    }
}
