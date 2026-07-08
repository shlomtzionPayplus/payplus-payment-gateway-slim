<?php
defined('ABSPATH') || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

class WC_PayPlus_Slim_Blocks extends AbstractPaymentMethodType
{
    protected $name = 'payplus-slim';

    public function initialize(): void
    {
        $this->settings = get_option("woocommerce_{$this->name}_settings", []);
    }

    public function is_active(): bool
    {
        $gateways = WC()->payment_gateways->payment_gateways();
        return isset($gateways[$this->name]) && $gateways[$this->name]->is_available();
    }

    public function get_payment_method_script_handles(): array
    {
        $handle    = 'payplus-slim-blocks';
        $asset_url = PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/blocks.js';

        wp_register_script(
            $handle,
            $asset_url,
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n'],
            PAYPLUS_SLIM_VERSION,
            true
        );

        return [$handle];
    }

    public function get_payment_method_data(): array
    {
        return [
            'title'       => $this->get_setting('title'),
            'description' => $this->get_setting('description'),
            'supports'    => ['products'],
        ];
    }
}
