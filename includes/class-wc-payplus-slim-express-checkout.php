<?php
defined('ABSPATH') || exit;

/**
 * PayPlus Slim Express Checkout — Google Pay OCC one-click.
 *
 * Placement follows WooCommerce (classic top-of-checkout / Blocks express slot).
 * Charge encoding matches the full PayPlus plugin:
 * payload_encrypted (raw Google token) + build_payload minus page fields
 * → Transactions/GooglePayProcess.
 */
class WC_PayPlus_Slim_Express_Checkout
{
    private const NONCE_ACTION = 'payplus_slim_express';

    public static function init(): void
    {
        $instance = new self();
        $instance->register();
    }

    private function register(): void
    {
        add_action('woocommerce_before_checkout_form', [$this, 'render_classic_express'], 20);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_classic_assets']);

        add_action('wp_ajax_payplus_slim_express_cart_total', [$this, 'ajax_cart_total']);
        add_action('wp_ajax_nopriv_payplus_slim_express_cart_total', [$this, 'ajax_cart_total']);
        add_action('wp_ajax_payplus_slim_express_vat', [$this, 'ajax_check_vat']);
        add_action('wp_ajax_nopriv_payplus_slim_express_vat', [$this, 'ajax_check_vat']);
        add_action('wp_ajax_payplus_slim_express_charge', [$this, 'ajax_charge']);
        add_action('wp_ajax_nopriv_payplus_slim_express_charge', [$this, 'ajax_charge']);
        add_action('wp_ajax_payplus_slim_express_initialized', [$this, 'ajax_initialized']);
    }

    public static function is_enabled(): bool
    {
        $settings = get_option('woocommerce_payplus-slim_settings', []);
        if (($settings['enabled'] ?? 'no') !== 'yes') {
            return false;
        }

        return ($settings['express_enable_google_pay'] ?? 'no') === 'yes';
    }

    public static function get_occ_iframe_url(): string
    {
        $gateway = self::get_gateway();
        $base    = ($gateway && $gateway->is_sandbox_mode())
            ? 'https://paymentsdev.payplus.co.il/occ/google-pay'
            : 'https://payments.payplus.co.il/occ/google-pay';

        // Match the full plugin exactly: raw base64 in `wb`.
        // add_query_arg() percent-encodes `=` / `+`, and the OCC app atob()s
        // the query value in a way that breaks on that encoding.
        return $base . '?var=' . time() . '&wb=' . base64_encode(site_url());
    }

    public static function get_script_data(): array
    {
        return [
            'ajaxUrl'     => admin_url('admin-ajax.php'),
            'nonce'       => wp_create_nonce(self::NONCE_ACTION),
            'iframeUrl'   => self::get_occ_iframe_url(),
            'currency'    => get_woocommerce_currency(),
            'enabled'     => self::is_enabled(),
            'isLocalhost' => in_array(wp_parse_url(home_url(), PHP_URL_HOST), ['localhost', '127.0.0.1'], true),
        ];
    }

    private static function get_gateway(): ?WC_PayPlus_Slim_Gateway
    {
        if (!function_exists('WC') || !WC()->payment_gateways()) {
            return null;
        }

        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway  = $gateways['payplus-slim'] ?? null;

        return $gateway instanceof WC_PayPlus_Slim_Gateway ? $gateway : null;
    }

    public function enqueue_classic_assets(): void
    {
        if (!self::is_enabled() || !is_checkout() || is_order_received_page()) {
            return;
        }

        $gateway = self::get_gateway();
        if ($gateway && $gateway->is_blocks_checkout_page()) {
            return;
        }

        wp_enqueue_style(
            'payplus-slim-express',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/express-checkout.css',
            [],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/css/express-checkout.css')
        );

        wp_register_script(
            'payplus-slim-express-protocol',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/express-protocol.min.js',
            [],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/js/express-protocol.min.js'),
            true
        );

        $gpay_avail = WC_PayPlus_Slim_Google_Pay::enqueue_availability_script();

        wp_enqueue_script(
            'payplus-slim-express',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/express-checkout.min.js',
            ['payplus-slim-express-protocol', $gpay_avail],
            (string) filemtime(PAYPLUS_SLIM_PLUGIN_DIR . 'assets/js/express-checkout.min.js'),
            true
        );

        wp_localize_script('payplus-slim-express', 'payplusSlimExpress', self::get_script_data());
    }

    public function render_classic_express(): void
    {
        if (!self::is_enabled()) {
            return;
        }

        $gateway = self::get_gateway();
        if ($gateway && $gateway->is_blocks_checkout_page()) {
            return;
        }

        if (!WC()->cart || WC()->cart->is_empty()) {
            return;
        }

        $iframe_url = self::get_occ_iframe_url();
        ?>
        <div id="payplus-slim-express-checkout" class="payplus-slim-express">
            <div class="payplus-slim-express__header">
                <span class="payplus-slim-express__title">
                    <?php esc_html_e('Express checkout', 'payplus-payment-gateway-slim'); ?>
                </span>
            </div>
            <div class="payplus-slim-express__buttons">
                <iframe
                    id="googlePayButton"
                    class="payplus-slim-express__google-iframe"
                    allow="payment *"
                    sandbox="allow-forms allow-scripts allow-same-origin allow-popups"
                    allowpaymentrequest
                    src="<?php echo esc_attr($iframe_url); ?>"
                    title="<?php esc_attr_e('Google Pay', 'payplus-payment-gateway-slim'); ?>"
                    frameborder="0"
                ></iframe>
            </div>
            <div id="error-api-payplus" class="payplus-slim-express__error" role="alert"></div>
            <div class="payplus-slim-express__divider">
                <span><?php esc_html_e('Or', 'payplus-payment-gateway-slim'); ?></span>
            </div>
        </div>
        <?php
    }

    public function ajax_cart_total(): void
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        if (!WC()->cart) {
            wp_send_json_error(['message' => 'No cart'], 400);
        }

        WC()->cart->calculate_totals();

        $products = [];
        foreach (WC()->cart->get_cart() as $cart_item) {
            $product = $cart_item['data'];
            if (!$product) {
                continue;
            }

            $products[] = [
                'title'                  => $product->get_name(),
                'priceProductWithTax'    => round((float) wc_get_price_including_tax($product), 2),
                'priceProductWithoutTax' => round((float) wc_get_price_excluding_tax($product), 2),
                'quantity'               => (int) $cart_item['quantity'],
            ];
        }

        $totals = WC()->cart->get_totals();
        $tax_global = round(
            (float) WC()->cart->get_total_tax() - (float) WC()->cart->get_shipping_tax(),
            2
        );

        wp_send_json_success([
            'error'             => ((float) ($totals['total'] ?? 0)) <= 0,
            'total'             => (float) ($totals['total'] ?? 0),
            'total_without_tax' => (float) WC()->cart->get_subtotal(),
            'discountPrice'     => round((float) WC()->cart->get_discount_total(), 2),
            'taxGlobal'         => $tax_global,
            'products'          => $products,
            'currency'          => get_woocommerce_currency(),
            'shipping'          => $this->build_shipping_payload_for_occ(),
        ]);
    }

    public function ajax_check_vat(): void
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $obj = isset($_POST['obj']) ? wp_unslash($_POST['obj']) : [];
        if (!is_array($obj)) {
            $obj = [];
        }

        $location = [
            'country'  => sanitize_text_field($obj['country_iso'] ?? $obj['countryCode'] ?? ''),
            'state'    => '',
            'city'     => sanitize_text_field($obj['city'] ?? $obj['locality'] ?? ''),
            'postcode' => sanitize_text_field($obj['postal_code'] ?? $obj['postalCode'] ?? ''),
        ];

        $paying_vat = false;
        foreach (array_keys(wc_get_product_tax_class_options()) as $tax_class) {
            $tax_rates = WC_Tax::find_rates(array_merge($location, ['tax_class' => $tax_class]));
            if (!empty($tax_rates)) {
                $rate_data = reset($tax_rates);
                if (!empty($rate_data['rate'])) {
                    $paying_vat = true;
                    break;
                }
            }
        }

        wp_send_json_success(['paying_vat' => $paying_vat]);
    }

    public function ajax_initialized(): void
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json(['status' => false, 'response_initialized' => ['results' => [
                'description' => __('Permission denied.', 'payplus-payment-gateway-slim'),
                'code'        => '-1',
            ]]]);
        }

        $gateway = self::get_gateway();
        if (!$gateway) {
            wp_send_json(['status' => false, 'response_initialized' => ['results' => [
                'description' => __('PayPlus gateway unavailable.', 'payplus-payment-gateway-slim'),
                'code'        => '-1',
            ]]]);
        }

        $method = isset($_POST['method']) ? sanitize_text_field(wp_unslash($_POST['method'])) : 'google-pay';
        $payload = [
            'payment_page_uid' => $gateway->get_payment_page_uid_value(),
            'method'           => $method,
            'domain'           => site_url(),
        ];

        $response = $gateway->send_api_request(
            'Transactions/ExpressCheckoutInitialized',
            $payload,
            'payplus-slim-express'
        );

        if (is_wp_error($response)) {
            wp_send_json(['status' => false, 'response_initialized' => ['results' => [
                'description' => $response->get_error_message(),
                'code'        => '-1',
            ]]]);
        }

        $res = json_decode(wp_remote_retrieve_body($response));
        if (isset($res->results->status) && $res->results->status === 'success') {
            $settings = get_option('woocommerce_payplus-slim_settings', []);
            $settings['express_enable_google_pay'] = 'yes';
            update_option('woocommerce_payplus-slim_settings', $settings);
            wp_send_json(['status' => true, 'response_initialized' => $res]);
        }

        wp_send_json(['status' => false, 'response_initialized' => $res ?: ['results' => [
            'description' => __('Express Checkout initialization failed.', 'payplus-payment-gateway-slim'),
            'code'        => '-1',
        ]]]);
    }

    public function ajax_charge(): void
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        $gateway = self::get_gateway();
        if (!$gateway || !self::is_enabled()) {
            wp_send_json(['status' => false, 'payment_response' => ['results' => [
                'description' => __('Express Google Pay is not available.', 'payplus-payment-gateway-slim'),
                'code'        => '-1',
            ]]]);
        }

        if (!WC()->cart || WC()->cart->is_empty()) {
            wp_send_json(['status' => false, 'payment_response' => ['results' => [
                'description' => __('Cart is empty.', 'payplus-payment-gateway-slim'),
                'code'        => '-1',
            ]]]);
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $raw = isset($_POST['obj']) ? wp_unslash($_POST['obj']) : [];
        if (!is_array($raw)) {
            wp_send_json(['status' => false, 'payment_response' => ['results' => [
                'description' => __('Invalid payment data.', 'payplus-payment-gateway-slim'),
                'code'        => '-1',
            ]]]);
        }

        $token = isset($raw['token']) ? $raw['token'] : '';
        if ($token === '' || $token === null) {
            wp_send_json(['status' => false, 'payment_response' => ['results' => [
                'description' => __('Missing Google Pay token.', 'payplus-payment-gateway-slim'),
                'code'        => '-1',
            ]]]);
        }

        $contact = is_array($raw['contact'] ?? null) ? $raw['contact'] : [];
        $shipping_option = isset($raw['shipping']) ? (string) $raw['shipping'] : 'shipping--1';
        $paying_vat_raw  = $raw['paying_vat'] ?? false;

        try {
            $order = $this->create_order_from_cart($contact, $shipping_option);
        } catch (Exception $e) {
            wp_send_json(['status' => false, 'payment_response' => ['results' => [
                'description' => $e->getMessage(),
                'code'        => '-1',
            ]]]);
        }

        $order->set_payment_method('payplus-slim');
        $order->set_payment_method_title(__('Google Pay (Express)', 'payplus-payment-gateway-slim'));
        $order->calculate_totals();
        $order->save();

        $payload = $gateway->build_payload_for_order($order);
        foreach (
            [
                'expiry_datetime',
                'hide_other_charge_methods',
                'refURL_success',
                'refURL_failure',
                'refURL_callback',
                'charge_default',
            ] as $key
        ) {
            unset($payload[$key]);
        }

        // Old plugin encoding: raw Google token in payload_encrypted, then merge page payload.
        $arr_json                     = ['payload_encrypted' => $token];
        $arr_json                     = array_merge($arr_json, $payload);
        $arr_json['paying_vat']       = isset($paying_vat_raw) ? $paying_vat_raw : ($arr_json['paying_vat'] ?? false);
        $arr_json['paying_vat']       = ($arr_json['paying_vat'] === 'true' || $arr_json['paying_vat'] === true);
        $arr_json['create_token']     = true;

        $order->update_meta_data(
            '_payplus_slim_payload',
            wp_json_encode($arr_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $order->save();

        $response = $gateway->send_api_request(
            'Transactions/GooglePayProcess',
            $arr_json,
            'payplus-slim-express'
        );

        if (is_wp_error($response)) {
            $order->update_status('failed', $response->get_error_message());
            wp_send_json(['status' => false, 'payment_response' => ['results' => [
                'description' => $response->get_error_message(),
                'code'        => '-1',
            ]]]);
        }

        $res = json_decode(wp_remote_retrieve_body($response));
        if (
            !isset($res->results->status, $res->data->transaction->status_code)
            || $res->results->status !== 'success'
            || (string) $res->data->transaction->status_code !== '000'
        ) {
            $message = $res->results->description
                ?? ($res->data->transaction->status_description ?? __('Payment failed.', 'payplus-payment-gateway-slim'));
            $order->update_status('failed', is_string($message) ? $message : wp_json_encode($message));
            wp_send_json(['status' => false, 'payment_response' => $res ?: ['results' => [
                'description' => $message,
                'code'        => '-1',
            ]]]);
        }

        $txn  = $res->data->transaction;
        $card = $res->data->data->card_information ?? null;

        $flat = (object) [
            'transaction_uid' => $txn->uid ?? $txn->transaction_uid ?? '',
            'number'          => $txn->number ?? '',
            'type'            => $txn->type ?? 'Charge',
            'four_digits'     => $card->four_digits ?? '',
            'brand_name'      => $card->brand_id ?? '',
            'expiry_month'    => $card->expiry_month ?? '',
            'expiry_year'     => $card->expiry_year ?? '',
            'amount'          => (float) $order->get_total(),
            'method'          => 'google-pay',
            'status_code'     => '000',
            'page_request_uid'=> $txn->page_request_uid ?? '',
        ];

        $order->update_meta_data(
            '_payplus_slim_response',
            wp_json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $gateway->finalize_express_order($order, $flat, 'express');

        if (WC()->cart) {
            WC()->cart->empty_cart();
        }

        wp_send_json([
            'status' => true,
            'link'   => $gateway->get_return_url($order),
        ]);
    }

    /**
     * @param array<string, mixed> $contact
     */
    private function create_order_from_cart(array $contact, string $shipping_option): WC_Order
    {
        $order = wc_create_order();

        $name    = sanitize_text_field($contact['customer_name'] ?? '');
        $email   = sanitize_email($contact['email'] ?? '');
        $phone   = sanitize_text_field($contact['phone'] ?? '');
        $address = sanitize_text_field($contact['address'] ?? '');
        $city    = sanitize_text_field($contact['city'] ?? '');
        $country = sanitize_text_field($contact['country_ISO'] ?? $contact['country_iso'] ?? '');

        $address_data = [
            'first_name' => $name !== '' ? $name : 'Guest',
            'last_name'  => '',
            'email'      => $email,
            'phone'      => $phone,
            'address_1'  => $address,
            'city'       => $city,
            'country'    => $country,
        ];
        $order->set_address($address_data, 'billing');
        $order->set_address($address_data, 'shipping');

        $user_id = get_current_user_id();
        if ($user_id) {
            $order->set_customer_id($user_id);
        }

        foreach (WC()->cart->get_cart() as $cart_item) {
            $product_id   = (int) $cart_item['product_id'];
            $variation_id = (int) ($cart_item['variation_id'] ?? 0);
            $quantity     = (int) $cart_item['quantity'];

            if ($variation_id) {
                $order->add_product(
                    wc_get_product($variation_id),
                    $quantity,
                    ['variation' => $cart_item['variation'] ?? []]
                );
            } else {
                $order->add_product(wc_get_product($product_id), $quantity);
            }
        }

        $this->apply_shipping_to_order($order, $shipping_option);

        $discount = (float) WC()->cart->get_cart_discount_total();
        if ($discount > 0) {
            $coupons = WC()->cart->get_applied_coupons();
            $fee     = new WC_Order_Item_Fee();
            $fee->set_name($coupons ? 'Coupons: ' . implode(', ', $coupons) : __('Discount', 'payplus-payment-gateway-slim'));
            $fee->set_amount(-1 * $discount);
            $fee->set_total(-1 * $discount);
            $fee->set_tax_status(wc_tax_enabled() ? 'taxable' : 'none');
            $order->add_item($fee);
        }

        return $order;
    }

    private function apply_shipping_to_order(WC_Order $order, string $shipping_option): void
    {
        if (
            $shipping_option === ''
            || $shipping_option === 'shipping--1'
            || $shipping_option === '-1'
        ) {
            return;
        }

        $id = 0;
        if (preg_match('/shipping-(-?\d+)/', $shipping_option, $matches)) {
            $id = (int) $matches[1];
        } else {
            $id = (int) $shipping_option;
        }

        if ($id <= 0) {
            return;
        }

        // Prefer matching a live cart rate (authoritative cost).
        foreach ($this->get_available_shipping_rates() as $rate) {
            if ((int) $rate['id'] === $id) {
                $item = new WC_Order_Item_Shipping();
                $item->set_method_title($rate['title']);
                $item->set_method_id($rate['rate_id']);
                $item->set_total((float) $rate['cost_without_tax']);
                $order->add_item($item);
                return;
            }
        }

        $method = WC_Shipping_Zones::get_shipping_method($id);
        if (!$method) {
            return;
        }

        $item = new WC_Order_Item_Shipping();
        $item->set_method_title($method->get_title());
        $item->set_method_id($method->id . ':' . $id);
        $settings = $method->instance_settings ?? [];
        $item->set_total(isset($settings['cost']) ? (float) $settings['cost'] : 0);
        $country = $order->get_billing_country();
        if ($country) {
            $item->calculate_taxes(['country' => $country]);
        }
        $order->add_item($item);
    }

    /**
     * Shipping object posted into the OCC iframe (same shape as the full plugin).
     *
     * - `all`: fallback list (numeric ids, string costs)
     * - `{COUNTRY}`: per-country lists so onPaymentDataChanged can resolve cost_with_tax
     *
     * @return array<string, list<array{id:int,title:string,cost_without_tax:string,cost_with_tax:string}>>
     */
    private function build_shipping_payload_for_occ(): array
    {
        $by_country = $this->get_zone_shipping_by_country();
        $cart_rates = $this->format_rates_for_occ($this->get_available_shipping_rates());

        if ($cart_rates) {
            $by_country['all'] = $cart_rates;

            $customer_country = WC()->customer
                ? (string) WC()->customer->get_shipping_country()
                : '';
            if ($customer_country === '') {
                $customer_country = substr((string) get_option('woocommerce_default_country'), 0, 2);
            }
            if ($customer_country !== '' && empty($by_country[$customer_country])) {
                $by_country[$customer_country] = $cart_rates;
            }
        }

        if (empty($by_country['all'])) {
            $by_country['all'] = [
                [
                    'id'               => -1,
                    'title'            => __('Shipping Delivery', 'payplus-payment-gateway-slim'),
                    'cost_without_tax' => '0',
                    'cost_with_tax'    => '0',
                ],
            ];
        }

        return $by_country;
    }

    /**
     * @return array<string, list<array{id:int,title:string,cost_without_tax:string,cost_with_tax:string}>>
     */
    private function get_zone_shipping_by_country(): array
    {
        $result = [];
        if (!class_exists('WC_Shipping_Zones')) {
            return $result;
        }

        $zones = WC_Shipping_Zones::get_zones();
        foreach ($zones as $zone_data) {
            $zone = new WC_Shipping_Zone($zone_data['zone_id']);
            $methods = $zone->get_shipping_methods(true);
            if (!$methods) {
                continue;
            }

            $options = [];
            foreach ($methods as $method) {
                if (!is_object($method) || !isset($method->enabled) || $method->enabled !== 'yes') {
                    continue;
                }

                $instance_id = (int) ($method->instance_id ?? 0);
                $settings    = is_array($method->instance_settings ?? null) ? $method->instance_settings : [];
                $cost        = isset($settings['cost']) ? (float) $settings['cost'] : 0.0;
                $with_tax    = $cost;

                if (wc_tax_enabled()) {
                    $tax_rates = WC_Tax::get_shipping_tax_rates();
                    $taxes     = WC_Tax::calc_tax($cost, $tax_rates);
                    $with_tax  = $cost + array_sum($taxes);
                }

                $options[] = [
                    'id'               => $instance_id,
                    'title'            => (string) $method->get_title(),
                    'cost_without_tax' => (string) round($cost, 2),
                    'cost_with_tax'    => (string) round($with_tax, 2),
                ];
            }

            if (!$options) {
                continue;
            }

            $locations = $zone->get_zone_locations();
            $has_country = false;
            foreach ($locations as $location) {
                if ($location->type === 'country' && $location->code) {
                    $result[(string) $location->code] = $options;
                    $has_country = true;
                }
            }

            // "Everywhere" / empty locations → fallback bucket used by OCC.
            if (!$has_country) {
                $result['all'] = $options;
            }
        }

        return $result;
    }

    /**
     * @param list<array{id:int,title:string,cost_without_tax:float,cost_with_tax:float,rate_id:string}> $rates
     * @return list<array{id:int,title:string,cost_without_tax:string,cost_with_tax:string}>
     */
    private function format_rates_for_occ(array $rates): array
    {
        $out = [];
        foreach ($rates as $rate) {
            $out[] = [
                'id'               => (int) $rate['id'],
                'title'            => (string) $rate['title'],
                'cost_without_tax' => (string) $rate['cost_without_tax'],
                'cost_with_tax'    => (string) $rate['cost_with_tax'],
            ];
        }

        return $out;
    }

    /**
     * @return list<array{id:int,title:string,cost_without_tax:float,cost_with_tax:float,rate_id:string}>
     */
    private function get_available_shipping_rates(): array
    {
        if (!WC()->cart || !WC()->shipping()) {
            return [];
        }

        WC()->cart->calculate_shipping();
        $packages = WC()->shipping()->get_packages();
        $rates    = [];

        foreach ($packages as $package) {
            if (empty($package['rates']) || !is_array($package['rates'])) {
                continue;
            }
            foreach ($package['rates'] as $rate_id => $rate) {
                /** @var WC_Shipping_Rate $rate */
                $cost     = (float) $rate->get_cost();
                $taxes    = array_sum((array) $rate->get_taxes());
                $instance = (int) $rate->get_instance_id();
                $rates[]  = [
                    'id'               => $instance > 0 ? $instance : abs(crc32((string) $rate_id)) % 100000,
                    'title'            => $rate->get_label(),
                    'cost_without_tax' => round($cost, 2),
                    'cost_with_tax'    => round($cost + $taxes, 2),
                    'rate_id'          => (string) $rate_id,
                ];
            }
        }

        return $rates;
    }
}
