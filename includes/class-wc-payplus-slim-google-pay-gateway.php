<?php
defined('ABSPATH') || exit;

class WC_PayPlus_Slim_Google_Pay_Gateway extends WC_PayPlus_Slim_Gateway
{
    public function init_settings(): void
    {
        $this->settings = get_option('woocommerce_payplus-slim_settings', []);
    }

    protected function configure_gateway_identity(): void
    {
        $this->id                 = 'payplus-slim-google-pay';
        $this->icon               = PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/google-g.svg';
        $this->method_title       = __('PayPlus Slim — Google Pay', 'payplus-payment-gateway-slim');
        $this->method_description = __('Google Pay through the configured PayPlus payment page.', 'payplus-payment-gateway-slim');
    }

    protected function is_primary_gateway(): bool
    {
        return false;
    }

    protected function get_gateway_enabled(): string
    {
        $main_enabled   = $this->get_option('enabled', 'no') === 'yes';
        $button_enabled = $this->get_option('enable_google_pay_button', 'no') === 'yes';

        return $main_enabled && $button_enabled ? 'yes' : 'no';
    }

    protected function get_configured_display_mode(): string
    {
        $main_display_mode = $this->get_option('display_mode', 'redirect');
        if ($main_display_mode !== 'embedded') {
            return $main_display_mode;
        }

        return 'popup_iframe';
    }

    protected function get_checkout_title(): string
    {
        return __('Pay with Google Pay', 'payplus-payment-gateway-slim');
    }

    protected function get_checkout_description(): string
    {
        return __('Continue to the secure PayPlus payment page to pay with Google Pay.', 'payplus-payment-gateway-slim');
    }

    protected function get_default_charge_method(): string
    {
        return 'google-pay';
    }

    protected function should_hide_other_charge_methods(): bool
    {
        return true;
    }

    public function get_payment_url_meta_key(): string
    {
        return '_payplus_slim_google_pay_payment_url';
    }

    public function admin_options(): void
    {
        $settings_url = admin_url('admin.php?page=wc-settings&tab=checkout&section=payplus-slim');
        $logo_url     = PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/google-g.svg';
        ?>
        <div class="payplus-slim-settings-redirect">
            <header class="payplus-slim-settings-hero">
                <h2 class="payplus-slim-settings-title">
                    <img
                        class="payplus-slim-settings-logo payplus-slim-settings-logo--google"
                        src="<?php echo esc_url($logo_url); ?>"
                        alt="<?php echo esc_attr__('Google Pay', 'payplus-payment-gateway-slim'); ?>"
                    />
                    <span class="payplus-slim-settings-title-text">
                        <?php esc_html_e('PayPlus Slim — Google Pay', 'payplus-payment-gateway-slim'); ?>
                    </span>
                </h2>
                <div class="payplus-slim-settings-hero__desc">
                    <p>
                        <?php esc_html_e('This payment option uses the main PayPlus Slim credentials and payment-page settings.', 'payplus-payment-gateway-slim'); ?>
                    </p>
                    <p class="payplus-slim-settings-hero__link">
                        <a href="<?php echo esc_url($settings_url); ?>">
                            <?php esc_html_e('Configure it in the PayPlus Slim settings.', 'payplus-payment-gateway-slim'); ?>
                        </a>
                    </p>
                </div>
            </header>
        </div>
        <?php
    }
}
