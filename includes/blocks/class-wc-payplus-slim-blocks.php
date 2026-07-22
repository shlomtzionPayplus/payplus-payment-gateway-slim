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

        $display_mode = $this->get_display_mode();

        if (in_array($display_mode, ['popup_iframe', 'inline_iframe'], true)) {
            add_action(
                'woocommerce_rest_checkout_process_payment_with_context',
                [$this, 'inject_payment_page_data'],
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
        $asset_url = PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/blocks.min.js';
        $display_mode = $this->get_display_mode();

        $deps = ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-data', 'wp-i18n', 'wc-blocks-data-store'];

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

            if (($this->settings['embedded_enable_google_pay'] ?? 'no') === 'yes') {
                $deps[] = WC_PayPlus_Slim_Google_Pay::enqueue_availability_script();
            }
        }

        wp_register_script(
            $handle,
            $asset_url,
            $deps,
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/js/blocks.min.js'),
            true
        );
        wp_set_script_translations(
            $handle,
            'payplus-payment-gateway-slim',
            PAYPLUS_SLIM_PLUGIN_DIR . 'languages'
        );

        wp_register_style(
            'payplus-slim-blocks-style',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/checkout.css',
            [],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/css/checkout.css')
        );
        wp_enqueue_style('payplus-slim-blocks-style');

        return [$handle];
    }

    public function get_payment_method_data(): array
    {
        $display_mode = $this->get_display_mode();

        $data = [
            'title'        => $this->get_setting('title'),
            'description'  => $this->get_setting('description'),
            'supports'     => ['products'],
            'displayMode'  => $display_mode,
            'iframeHeight' => (int) ($this->settings['iframe_height'] ?? 600),
            'ajaxUrl'      => WC_PayPlus_Slim_Gateway::get_wc_ajax_url(),
            'pollNonce'    => wp_create_nonce('payplus_slim_poll'),
            'isConfigured' => $this->is_active(),
            'applePayScriptUrl' => WC_PayPlus_Slim_Apple_Pay::get_bridge_script_url(),
            'creditCardLabel' => __('Credit card', 'payplus-payment-gateway-slim'),
            'poweredByLabel'  => __('Powered by', 'payplus-payment-gateway-slim'),
            'payplusLogoUrl'  => PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/payplus-logo-new.png',
            'icon'            => PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/PayPlusLogo.svg',
        ];

        if ($display_mode === 'embedded') {
            $hosted_data = null;

            // Always generate against the correct target for THIS request — either
            // an existing order awaiting payment (resuming a previous attempt, e.g.
            // after switching between classic and Blocks checkout) or a fresh
            // cart-based page. Blindly reusing whatever the session last cached
            // (which may have been written by a different checkout entirely) is
            // what caused fields/amount to go out of sync when switching checkouts.
            $gateway = $this->get_gateway_instance();
            if ($gateway) {
                $is_blocks_page = $gateway->is_blocks_checkout_page();
                if ($is_blocks_page) {
                    $gateway->prepare_hosted_checkout_context('blocks');
                }

                // Payment method data can also be collected while rendering a
                // classic checkout. Never generate Blocks hosted data there:
                // doing so creates a second page and overwrites the UID used by
                // the classic SDK. Store API follow-up requests have no queried
                // page, so the session context identifies their Blocks owner.
                $is_rendered_classic_page = is_checkout()
                    && get_queried_object_id()
                    && !$is_blocks_page;

                if (
                    !$is_rendered_classic_page
                    && ($is_blocks_page || $gateway->get_hosted_checkout_context() === 'blocks')
                ) {
                    $order  = $gateway->get_pending_order_for_gateway();
                    $result = $gateway->generate_hosted_page($order);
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
                $data['enableGooglePay']  = ($this->settings['embedded_enable_google_pay'] ?? 'no') === 'yes';
                $data['enableApplePay']   = ($this->settings['embedded_enable_apple_pay'] ?? 'no') === 'yes';
                $data['showHostedAmount'] = ($this->settings['show_hosted_amount'] ?? 'yes') === 'yes';
                $data['currencySymbol']   = get_woocommerce_currency_symbol();
                $data['hostedAmount']     = WC()->cart ? WC()->cart->get_total('') : '';
            }
        }

        return $data;
    }

    /**
     * After process_payment runs in a same-page payment-page mode, inject the
     * iframe data into Store API payment_details.
     */
    public function inject_payment_page_data(PaymentContext $context, PaymentResult &$result): void
    {
        if ($context->payment_method !== $this->name) {
            return;
        }

        $order = $context->order;
        $gateway = $this->get_gateway_instance();
        if (!$gateway) {
            return;
        }

        $payment_link = $order->get_meta($gateway->get_payment_url_meta_key());

        if (!$payment_link) {
            $payment_link = $gateway->get_payment_link_for_order($order);

            if (is_wp_error($payment_link)) {
                /** @var array<string, mixed> $payment_details */
                $payment_details = (array) $result->payment_details;
                $payment_details['errorMessage'] = $payment_link->get_error_message();
                $result->set_payment_details($payment_details);
                $result->set_status('error');
                return;
            }
        }

        $display_mode = $this->get_display_mode();
        $is_popup     = $display_mode === 'popup_iframe';

        /** @var array<string, mixed> $payment_details */
        $payment_details = (array) $result->payment_details;
        $payment_details['payplus_slim_payment_iframe'] = true;
        $payment_details['payplus_slim_popup']          = $is_popup;
        $payment_details['payplus_slim_inline']         = !$is_popup;
        $payment_details['payplus_slim_payment_url']    = $payment_link;
        $payment_details['payplus_slim_order_id']       = $order->get_id();
        $payment_details['payplus_slim_order_key']      = $order->get_order_key();
        $payment_details['payplus_slim_received_url']   = $order->get_checkout_order_received_url();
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

        /** @var array<string, mixed> $payment_details */
        $payment_details = (array) $result->payment_details;
        $payment_details['payplus_slim_hosted_fields'] = true;
        $payment_details['payplus_slim_order_id']      = $order->get_id();
        $payment_details['payplus_slim_order_key']     = $order->get_order_key();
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

    protected function get_display_mode(): string
    {
        return $this->settings['display_mode'] ?? 'redirect';
    }
}

class WC_PayPlus_Slim_Google_Pay_Blocks extends WC_PayPlus_Slim_Blocks
{
    protected $name = 'payplus-slim-google-pay';

    public function initialize(): void
    {
        $this->settings = get_option('woocommerce_payplus-slim_settings', []);
        $display_mode = $this->get_display_mode();

        if (in_array($display_mode, ['popup_iframe', 'inline_iframe'], true)) {
            add_action(
                'woocommerce_rest_checkout_process_payment_with_context',
                [$this, 'inject_payment_page_data'],
                10,
                2
            );
        }
    }

    public function get_payment_method_script_handles(): array
    {
        $handle = 'payplus-slim-google-pay-blocks';
        $avail  = WC_PayPlus_Slim_Google_Pay::enqueue_availability_script();

        wp_register_script(
            $handle,
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/google-pay-blocks.min.js',
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-i18n', 'wp-data', 'wc-blocks-data-store', $avail],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/js/google-pay-blocks.min.js'),
            true
        );
        wp_set_script_translations(
            $handle,
            'payplus-payment-gateway-slim',
            PAYPLUS_SLIM_PLUGIN_DIR . 'languages'
        );

        wp_register_style(
            'payplus-slim-google-pay-style',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/checkout.css',
            [],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/css/checkout.css')
        );
        wp_enqueue_style('payplus-slim-google-pay-style');

        return [$handle];
    }

    public function get_payment_method_data(): array
    {
        return [
            'title'            => __('Pay with Google Pay', 'payplus-payment-gateway-slim'),
            'description'      => __('Continue to the secure PayPlus payment page to pay with Google Pay.', 'payplus-payment-gateway-slim'),
            'supports'         => ['products'],
            'displayMode'      => $this->get_display_mode(),
            'iframeHeight'     => (int) ($this->settings['iframe_height'] ?? 600),
            'ajaxUrl'          => WC_PayPlus_Slim_Gateway::get_wc_ajax_url(),
            'pollNonce'        => wp_create_nonce('payplus_slim_poll'),
            'isConfigured'     => $this->is_active(),
            'googlePayIconUrl' => PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/google-g.svg',
            'applePayScriptUrl' => WC_PayPlus_Slim_Apple_Pay::get_bridge_script_url(),
        ];
    }

    protected function get_display_mode(): string
    {
        $main_display_mode = $this->settings['display_mode'] ?? 'redirect';
        if ($main_display_mode !== 'embedded') {
            return $main_display_mode;
        }

        return 'popup_iframe';
    }
}

class WC_PayPlus_Slim_Apple_Pay_Blocks extends WC_PayPlus_Slim_Blocks
{
    protected $name = 'payplus-slim-apple-pay';

    public function initialize(): void
    {
        $this->settings = get_option('woocommerce_payplus-slim_settings', []);
        $display_mode = $this->get_display_mode();

        if (in_array($display_mode, ['popup_iframe', 'inline_iframe'], true)) {
            add_action(
                'woocommerce_rest_checkout_process_payment_with_context',
                [$this, 'inject_payment_page_data'],
                10,
                2
            );
        }
    }

    public function get_payment_method_script_handles(): array
    {
        $handle = 'payplus-slim-apple-pay-blocks';

        wp_register_script(
            $handle,
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/apple-pay-blocks.min.js',
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-i18n', 'wp-data', 'wc-blocks-data-store'],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/js/apple-pay-blocks.min.js'),
            true
        );
        wp_set_script_translations(
            $handle,
            'payplus-payment-gateway-slim',
            PAYPLUS_SLIM_PLUGIN_DIR . 'languages'
        );

        wp_register_style(
            'payplus-slim-apple-pay-style',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/checkout.css',
            [],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/css/checkout.css')
        );
        wp_enqueue_style('payplus-slim-apple-pay-style');

        return [$handle];
    }

    public function get_payment_method_data(): array
    {
        return [
            'title'           => __('Pay with Apple Pay', 'payplus-payment-gateway-slim'),
            'description'     => __('Continue to the secure PayPlus payment page to pay with Apple Pay.', 'payplus-payment-gateway-slim'),
            'supports'        => ['products'],
            'displayMode'     => $this->get_display_mode(),
            'iframeHeight'    => (int) ($this->settings['iframe_height'] ?? 600),
            'ajaxUrl'         => WC_PayPlus_Slim_Gateway::get_wc_ajax_url(),
            'pollNonce'         => wp_create_nonce('payplus_slim_poll'),
            'isConfigured'      => $this->is_active(),
            'applePayIconUrl'   => PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/apple-pay.svg',
            'applePayScriptUrl' => WC_PayPlus_Slim_Apple_Pay::get_bridge_script_url(),
        ];
    }

    protected function get_display_mode(): string
    {
        $main_display_mode = $this->settings['display_mode'] ?? 'redirect';
        if ($main_display_mode !== 'embedded') {
            return $main_display_mode;
        }

        return 'popup_iframe';
    }
}

/**
 * WooCommerce Blocks express payment method for PayPlus OCC Google Pay.
 * Uses registerExpressPaymentMethod (not registerPaymentMethod).
 */
class WC_PayPlus_Slim_Express_Google_Pay_Blocks extends AbstractPaymentMethodType
{
    protected $name = 'payplus-slim-express-google-pay';

    public function initialize(): void
    {
        $this->settings = get_option('woocommerce_payplus-slim_settings', []);
    }

    public function is_active(): bool
    {
        if (($this->settings['enabled'] ?? 'no') !== 'yes') {
            return false;
        }

        return ($this->settings['express_enable_google_pay'] ?? 'no') === 'yes';
    }

    public function get_payment_method_script_handles(): array
    {
        wp_register_script(
            'payplus-slim-express-protocol',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/express-protocol.min.js',
            [],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/js/express-protocol.min.js'),
            true
        );

        $handle = 'payplus-slim-express-google-pay-blocks';
        $avail  = WC_PayPlus_Slim_Google_Pay::enqueue_availability_script();
        wp_register_script(
            $handle,
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/express-google-pay-blocks.min.js',
            [
                'payplus-slim-express-protocol',
                'wc-blocks-registry',
                'wc-settings',
                'wp-element',
                'wp-i18n',
                $avail,
            ],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/js/express-google-pay-blocks.min.js'),
            true
        );
        wp_set_script_translations(
            $handle,
            'payplus-payment-gateway-slim',
            PAYPLUS_SLIM_PLUGIN_DIR . 'languages'
        );

        wp_register_style(
            'payplus-slim-express',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/express-checkout.css',
            [],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/css/express-checkout.css')
        );
        wp_enqueue_style('payplus-slim-express');

        return [$handle];
    }

    public function get_payment_method_data(): array
    {
        $data = WC_PayPlus_Slim_Express_Checkout::get_script_data();
        $data['title']       = __('Google Pay', 'payplus-payment-gateway-slim');
        $data['description'] = __('Pay quickly with Google Pay.', 'payplus-payment-gateway-slim');
        $data['supports']    = ['products'];
        $data['enabled']     = $this->is_active();

        return $data;
    }
}
