<?php
defined('ABSPATH') || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Automattic\WooCommerce\StoreApi\Payments\PaymentResult;
use Automattic\WooCommerce\StoreApi\Payments\PaymentContext;

class WC_PayPlus_Slim_Blocks extends AbstractPaymentMethodType
{
    protected $name = 'payplus-slim';

    public function initialize(): void
    {
        $this->settings = get_option("woocommerce_{$this->name}_settings", []);

        // In popup mode, pass the payment URL via payment_details so the blocks JS can open the popup.
        $display_mode = $this->settings['display_mode'] ?? 'redirect';
        if ($display_mode === 'popup_iframe') {
            add_action(
                'woocommerce_rest_checkout_process_payment_with_context',
                [$this, 'inject_popup_data'],
                10,
                2
            );
        }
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
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-data', 'wc-blocks-data-store'],
            PAYPLUS_SLIM_VERSION,
            true
        );

        $display_mode = $this->settings['display_mode'] ?? 'redirect';
        if ($display_mode === 'popup_iframe') {
            wp_register_style(
                'payplus-slim-blocks-style',
                PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/checkout.css',
                [],
                PAYPLUS_SLIM_VERSION
            );
            wp_enqueue_style('payplus-slim-blocks-style');
        }

        return [$handle];
    }

    public function get_payment_method_data(): array
    {
        $display_mode = $this->settings['display_mode'] ?? 'redirect';

        return [
            'title'        => $this->get_setting('title'),
            'description'  => $this->get_setting('description'),
            'supports'     => ['products'],
            'displayMode'  => $display_mode,
            'iframeHeight' => (int) ($this->settings['iframe_height'] ?? 600),
            'ajaxUrl'      => admin_url('admin-ajax.php'),
            'pollNonce'    => wp_create_nonce('payplus_slim_poll'),
        ];
    }

    /**
     * After process_payment runs in blocks context, inject the popup payment URL
     * into payment_details so the frontend JS can open the iframe.
     */
    public function inject_popup_data(PaymentContext $context, PaymentResult &$result): void
    {
        if ($context->payment_method !== $this->name) {
            return;
        }

        $order = $context->order;

        // process_payment already generated the link and stored in meta
        $payment_link = $order->get_meta('_payplus_slim_payment_url');

        if (!$payment_link) {
            // Fallback: generate fresh if meta is missing
            $gateway = WC()->payment_gateways->payment_gateways()[$this->name] ?? null;
            if (!$gateway) {
                return;
            }
            $payment_link = $gateway->get_payment_link_for_order($order);

            if (is_wp_error($payment_link)) {
                $payment_details = $result->payment_details;
                $payment_details['errorMessage'] = $payment_link->get_error_message();
                $result->set_payment_details($payment_details);
                $result->set_status('error');
                return;
            }
        }

        $payment_details = $result->payment_details;
        $payment_details['payplus_slim_popup']        = true;
        $payment_details['payplus_slim_payment_url']  = $payment_link;
        $payment_details['payplus_slim_order_id']     = $order->get_id();
        $payment_details['payplus_slim_received_url'] = $order->get_checkout_order_received_url();
        $result->set_payment_details($payment_details);

        // Clear redirect URL so WC Blocks JS doesn't navigate away
        $result->set_redirect_url('');
        $result->set_status('success');
    }
}
