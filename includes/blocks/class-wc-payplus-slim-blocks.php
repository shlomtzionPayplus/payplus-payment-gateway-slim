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

        $display_mode = $this->settings['display_mode'] ?? 'redirect';

        if ($display_mode === 'popup_iframe') {
            add_action(
                'woocommerce_rest_checkout_process_payment_with_context',
                [$this, 'inject_popup_data'],
                10,
                2
            );
        }

        if ($display_mode === 'embedded') {
            add_action(
                'woocommerce_rest_checkout_process_payment_with_context',
                [$this, 'inject_hosted_data'],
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
        $display_mode = $this->settings['display_mode'] ?? 'redirect';

        $deps = ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-data', 'wc-blocks-data-store'];

        if ($display_mode === 'embedded') {
            wp_register_script(
                'payplus-slim-sdk',
                PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/payplus-hosted-fields.min.js',
                [],
                PAYPLUS_SLIM_VERSION,
                true
            );
            $deps[] = 'payplus-slim-sdk';

            wp_enqueue_style(
                'payplus-slim-hosted-fields',
                PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/hosted-fields.css',
                [],
                PAYPLUS_SLIM_VERSION
            );
        }

        wp_register_script($handle, $asset_url, $deps, PAYPLUS_SLIM_VERSION, true);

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

        $data = [
            'title'        => $this->get_setting('title'),
            'description'  => $this->get_setting('description'),
            'supports'     => ['products'],
            'displayMode'  => $display_mode,
            'iframeHeight' => (int) ($this->settings['iframe_height'] ?? 600),
            'ajaxUrl'      => admin_url('admin-ajax.php'),
            'pollNonce'    => wp_create_nonce('payplus_slim_poll'),
        ];

        if ($display_mode === 'embedded') {
            $hosted_data = null;

            // Try session first (populated by enqueue_hosted_scripts in the same page render)
            $session = WC()->session;
            if ($session) {
                $cached = $session->get('payplus_slim_hosted_full');
                if (is_array($cached) && !empty($cached['page_request_uid']) && !empty($cached['hosted_fields_uuid'])) {
                    $hosted_data = $cached;
                }
            }

            // Fallback: generate fresh (blocks-only checkout where classic enqueue didn't run)
            if (!$hosted_data) {
                $gateway = $this->get_gateway_instance();
                if ($gateway) {
                    $result = $gateway->generate_hosted_page();
                    if (!is_wp_error($result)) {
                        $hosted_data = $result;
                    }
                }
            }

            if ($hosted_data) {
                $data['hostedData']       = $hosted_data;
                $data['confirmNonce']     = wp_create_nonce('payplus_slim_hosted_confirm');
                $data['maxInstallments']  = (int) ($this->settings['max_installments'] ?? 1);
                $data['isRtl']            = is_rtl();
            }
        }

        return $data;
    }

    /**
     * After process_payment runs in blocks context for popup mode,
     * inject the payment URL into payment_details.
     */
    public function inject_popup_data(PaymentContext $context, PaymentResult &$result): void
    {
        if ($context->payment_method !== $this->name) {
            return;
        }

        $order = $context->order;
        $payment_link = $order->get_meta('_payplus_slim_payment_url');

        if (!$payment_link) {
            $gateway = $this->get_gateway_instance();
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

        $result->set_redirect_url('');
        $result->set_status('success');
    }

    /**
     * After process_payment runs in blocks context for embedded (hosted fields) mode,
     * inject the order data into payment_details so the frontend can trigger SubmitPayment.
     */
    public function inject_hosted_data(PaymentContext $context, PaymentResult &$result): void
    {
        if ($context->payment_method !== $this->name) {
            return;
        }

        $order = $context->order;

        $payment_details = $result->payment_details;
        $payment_details['payplus_slim_hosted_fields'] = true;
        $payment_details['payplus_slim_order_id']      = $order->get_id();
        $payment_details['payplus_slim_received_url']  = $order->get_checkout_order_received_url();
        $result->set_payment_details($payment_details);

        // Clear redirect — frontend handles navigation after SDK charge
        $result->set_redirect_url('');
        $result->set_status('success');
    }

    private function get_gateway_instance()
    {
        $gateways = WC()->payment_gateways->payment_gateways();
        return $gateways[$this->name] ?? null;
    }
}
