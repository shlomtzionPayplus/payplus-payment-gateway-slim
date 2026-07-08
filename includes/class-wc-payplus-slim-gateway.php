<?php
defined('ABSPATH') || exit;

class WC_PayPlus_Slim_Gateway extends WC_Payment_Gateway
{
    private bool $is_sandbox;
    private string $api_key;
    private string $secret_key;
    private string $payment_page_uid;
    private int $charge_method;
    private string $api_url;
    private string $successful_status;
    private bool $logging_enabled;

    public function __construct()
    {
        $this->id                 = 'payplus-slim';
        $this->has_fields         = false;
        $this->method_title       = __('PayPlus Slim', 'payplus-slim');
        $this->method_description = __('Slim PayPlus gateway — redirect to payment page.', 'payplus-slim');
        $this->supports           = ['products', 'refunds'];

        $this->init_form_fields();
        $this->init_settings();

        $this->title            = $this->get_option('title');
        $this->description      = $this->get_option('description');
        $this->is_sandbox       = $this->get_option('api_test_mode') === 'yes';
        $this->api_key          = $this->is_sandbox ? $this->get_option('dev_api_key') : $this->get_option('api_key');
        $this->secret_key       = $this->is_sandbox ? $this->get_option('dev_secret_key') : $this->get_option('secret_key');
        $this->payment_page_uid = $this->is_sandbox ? $this->get_option('dev_payment_page_id') : $this->get_option('payment_page_id');
        $this->charge_method    = (int) $this->get_option('transaction_type', '1');
        $this->successful_status = $this->get_option('successful_order_status', 'processing');
        $this->logging_enabled  = $this->get_option('logging') === 'yes';

        $this->api_url = $this->is_sandbox ? PAYPLUS_SLIM_API_URL_DEV : PAYPLUS_SLIM_API_URL_PRODUCTION;

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_receipt_' . $this->id, [$this, 'receipt_page']);
        add_action('woocommerce_api_payplus_slim_gateway', [$this, 'handle_return']);
        add_action('woocommerce_api_payplus_slim_callback', [$this, 'handle_callback']);
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => [
                'title'   => __('Enable/Disable', 'payplus-slim'),
                'type'    => 'checkbox',
                'label'   => __('Enable PayPlus Slim Gateway', 'payplus-slim'),
                'default' => 'no',
            ],
            'title' => [
                'title'       => __('Title', 'payplus-slim'),
                'type'        => 'text',
                'description' => __('Title shown at checkout.', 'payplus-slim'),
                'default'     => __('Pay with Credit Card (PayPlus)', 'payplus-slim'),
                'desc_tip'    => true,
            ],
            'description' => [
                'title'   => __('Description', 'payplus-slim'),
                'type'    => 'textarea',
                'default' => __('Pay securely via PayPlus.', 'payplus-slim'),
            ],
            'api_test_mode' => [
                'title'   => __('Environment', 'payplus-slim'),
                'type'    => 'select',
                'options' => [
                    'no'  => __('Production', 'payplus-slim'),
                    'yes' => __('Sandbox / Development', 'payplus-slim'),
                ],
                'default'     => 'no',
                'description' => __('Use sandbox credentials for testing.', 'payplus-slim'),
                'desc_tip'    => true,
            ],
            'api_key' => [
                'title'       => __('API Key', 'payplus-slim'),
                'type'        => 'text',
                'description' => __('Production API Key from your PayPlus account.', 'payplus-slim'),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'secret_key' => [
                'title'       => __('Secret Key', 'payplus-slim'),
                'type'        => 'password',
                'description' => __('Production Secret Key from your PayPlus account.', 'payplus-slim'),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'payment_page_id' => [
                'title'       => __('Payment Page UID', 'payplus-slim'),
                'type'        => 'text',
                'description' => __('Payment Page UID from your PayPlus account.', 'payplus-slim'),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'dev_api_key' => [
                'title'       => __('Dev API Key', 'payplus-slim'),
                'type'        => 'text',
                'description' => __('Sandbox API Key from your PayPlus account.', 'payplus-slim'),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'dev_secret_key' => [
                'title'       => __('Dev Secret Key', 'payplus-slim'),
                'type'        => 'password',
                'description' => __('Sandbox Secret Key from your PayPlus account.', 'payplus-slim'),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'dev_payment_page_id' => [
                'title'       => __('Dev Payment Page UID', 'payplus-slim'),
                'type'        => 'text',
                'description' => __('Sandbox Payment Page UID from your PayPlus account.', 'payplus-slim'),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'transaction_type' => [
                'title'   => __('Transaction Type', 'payplus-slim'),
                'type'    => 'select',
                'options' => [
                    '1' => __('Charge', 'payplus-slim'),
                    '2' => __('Authorization', 'payplus-slim'),
                ],
                'default' => '1',
            ],
            'successful_order_status' => [
                'title'   => __('Successful Order Status', 'payplus-slim'),
                'type'    => 'select',
                'options' => [
                    'processing' => __('Processing', 'payplus-slim'),
                    'completed'  => __('Completed', 'payplus-slim'),
                    'on-hold'    => __('On Hold', 'payplus-slim'),
                ],
                'default' => 'processing',
            ],
            'logging' => [
                'title'   => __('Enable Logging', 'payplus-slim'),
                'type'    => 'checkbox',
                'label'   => __('Log PayPlus API communication', 'payplus-slim'),
                'default' => 'yes',
            ],
        ];
    }

    /**
     * Redirect to the receipt page where we'll generate the payment link.
     */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);

        return [
            'result'   => 'success',
            'redirect' => $order->get_checkout_payment_url(true),
        ];
    }

    /**
     * Called on the receipt/pay page — builds payload, calls PayPlus API, and redirects.
     */
    public function receipt_page(int $order_id): void
    {
        $order = wc_get_order($order_id);

        if (!$order) {
            wc_add_notice(__('Order not found.', 'payplus-slim'), 'error');
            wp_safe_redirect(wc_get_checkout_url());
            exit;
        }

        $payload  = $this->build_payload($order);
        $response = $this->api_request('PaymentPages/generateLink', $payload);

        if (is_wp_error($response)) {
            $this->log('GenerateLink failed for order #' . $order_id . ': ' . $response->get_error_message(), 'error');
            wc_add_notice(__('Could not connect to payment provider. Please try again.', 'payplus-slim'), 'error');
            wp_safe_redirect(wc_get_checkout_url());
            exit;
        }

        $body = json_decode(wp_remote_retrieve_body($response), false);

        if (!isset($body->data->payment_page_link)) {
            $error_desc = $body->results->description ?? 'Unknown error from PayPlus API';
            $this->log('GenerateLink rejected for order #' . $order_id . ': ' . $error_desc, 'error');
            wc_add_notice(__('Payment setup failed: ', 'payplus-slim') . esc_html($error_desc), 'error');
            wp_safe_redirect(wc_get_checkout_url());
            exit;
        }

        $order->update_meta_data('_payplus_slim_page_request_uid', $body->data->page_request_uid ?? '');
        $order->save();

        $this->log('Redirecting order #' . $order_id . ' → ' . $body->data->payment_page_link);

        // Use wp_redirect (not wp_safe_redirect) since PayPlus is an external domain.
        wp_redirect($body->data->payment_page_link); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        exit;
    }

    /**
     * Customer return URL — validates payment and redirects to thank-you page.
     */
    public function handle_return(): void
    {
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';

        if (!wp_verify_nonce($nonce, 'payplus_slim_return')) {
            // Nonce expired or tampered — fall back to more_info order ID with IPN verification.
            $order_id = $this->get_order_id_from_request();
            if ($order_id) {
                $order = wc_get_order($order_id);
                if ($order && !$this->order_is_finalized($order)) {
                    $this->run_ipn_verification($order);
                }
                $this->finalize_session();
                wp_safe_redirect($order->get_checkout_order_received_url());
                exit;
            }
            wp_die(esc_html__('Invalid or expired request.', 'payplus-slim'), 403);
        }

        $order_id = $this->get_order_id_from_request();
        if (!$order_id) {
            wp_die(esc_html__('Missing order information.', 'payplus-slim'), 400);
        }

        $order       = wc_get_order($order_id);
        $status_code = isset($_GET['status_code']) ? sanitize_text_field(wp_unslash($_GET['status_code'])) : '';

        if (!$order) {
            wp_die(esc_html__('Order not found.', 'payplus-slim'), 404);
        }

        if ($status_code === '000' && !$this->order_is_finalized($order)) {
            $this->process_successful_return($order);
        } elseif ($status_code !== '000') {
            $this->log('Customer returned with failed status_code: ' . $status_code . ' for order #' . $order_id, 'warning');
            wc_add_notice(__('Payment was not successful. Please try again.', 'payplus-slim'), 'error');
            wp_safe_redirect(wc_get_checkout_url());
            exit;
        }

        $this->finalize_session();
        wp_safe_redirect($order->get_checkout_order_received_url());
        exit;
    }

    /**
     * Server-to-server callback from PayPlus.
     */
    public function handle_callback(): void
    {
        $order_id = $this->get_order_id_from_request();

        if (!$order_id) {
            status_header(400);
            exit('Missing order ID');
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            status_header(404);
            exit('Order not found');
        }

        $status_code     = isset($_REQUEST['status_code']) ? sanitize_text_field(wp_unslash($_REQUEST['status_code'])) : '';
        $transaction_uid = isset($_REQUEST['transaction_uid']) ? sanitize_text_field(wp_unslash($_REQUEST['transaction_uid'])) : '';
        $type            = isset($_REQUEST['type']) ? sanitize_text_field(wp_unslash($_REQUEST['type'])) : '';

        $this->log("Callback: order #{$order_id} | status_code={$status_code} | type={$type} | txn={$transaction_uid}");

        if ($status_code === '000' && !$this->order_is_finalized($order)) {
            $this->save_transaction_data_from_request($order);
            $this->run_ipn_verification($order);
        }

        status_header(200);
        exit('OK');
    }

    /**
     * Refund via PayPlus API.
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order           = wc_get_order($order_id);
        $transaction_uid = $order->get_meta('_payplus_slim_transaction_uid');

        if (empty($transaction_uid)) {
            return new WP_Error('missing_txn', __('No PayPlus transaction found for this order.', 'payplus-slim'));
        }

        $payload = [
            'transaction_uid' => $transaction_uid,
            'amount'          => round((float) $amount, 2),
        ];

        if ($reason) {
            $payload['more_info'] = $reason;
        }

        $response = $this->api_request('Transactions/RefundByTransactionUID', $payload);

        if (is_wp_error($response)) {
            $this->log("Refund failed for order #{$order_id}: " . $response->get_error_message(), 'error');
            return new WP_Error('refund_error', $response->get_error_message());
        }

        $body = json_decode(wp_remote_retrieve_body($response), false);

        if (isset($body->results->status) && $body->results->status === 'success') {
            $refund_txn = $body->data->transaction_uid ?? '';
            $this->log("Refund OK for order #{$order_id}, amount={$amount}, refund_txn={$refund_txn}");
            /* translators: 1: refund amount 2: refund transaction UID */
            $order->add_order_note(sprintf(__('PayPlus refund of %1$s processed. Txn: %2$s', 'payplus-slim'), $amount, $refund_txn));
            return true;
        }

        $error = $body->results->description ?? __('Refund rejected by PayPlus.', 'payplus-slim');
        $this->log("Refund rejected for order #{$order_id}: {$error}", 'error');
        return new WP_Error('refund_rejected', $error);
    }

    // ─── Private Helpers ─────────────────────────────────────────────────────────

    private function build_payload(WC_Order $order): array
    {
        $lang    = explode('_', get_locale());
        $nonce   = wp_create_nonce('payplus_slim_return');
        $success = add_query_arg([
            'wc-api'   => 'payplus_slim_gateway',
            '_wpnonce' => $nonce,
        ], home_url('/'));

        $callback = add_query_arg('wc-api', 'payplus_slim_callback', home_url('/'));

        return [
            'payment_page_uid'          => $this->payment_page_uid,
            'charge_method'             => $this->charge_method,
            'expiry_datetime'           => '30',
            'language_code'             => strtolower($lang[0] ?? 'he'),
            'refURL_success'            => $success,
            'refURL_failure'            => wc_get_checkout_url(),
            'refURL_callback'           => $callback,
            'currency_code'             => $order->get_currency(),
            'amount'                    => round((float) $order->get_total(), 2),
            'more_info'                 => (string) $order->get_id(),
            'more_info_4'               => 'payplus-slim-' . PAYPLUS_SLIM_VERSION,
            'customer'                  => $this->extract_customer($order),
            'items'                     => $this->extract_items($order),
            'sendEmailApproval'         => false,
            'sendEmailFailure'          => false,
            'create_token'              => false,
            'hide_other_charge_methods' => true,
            'charge_default'            => 'credit-card',
        ];
    }

    private function extract_customer(WC_Order $order): array
    {
        $customer = [];
        $name     = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());

        if ($name) {
            $customer['customer_name'] = $name;
        }
        if ($email = $order->get_billing_email()) {
            $customer['email'] = $email;
        }
        if ($phone = $order->get_billing_phone()) {
            $customer['phone'] = $phone;
        }
        if ($address = trim($order->get_billing_address_1() . ' ' . $order->get_billing_address_2())) {
            $customer['address'] = $address;
        }
        if ($city = $order->get_billing_city()) {
            $customer['city'] = $city;
        }
        if ($zip = $order->get_billing_postcode()) {
            $customer['postal_code'] = $zip;
        }
        if ($country = $order->get_billing_country()) {
            $customer['country_iso'] = $country;
        }
        if ($uid = $order->get_customer_id()) {
            $customer['customer_external_number'] = $uid;
        }

        return $customer;
    }

    private function extract_items(WC_Order $order): array
    {
        $items      = [];
        $tax_active = wc_tax_enabled();
        $items_total = 0.0;

        foreach ($order->get_items(['line_item', 'fee']) as $item) {
            $name     = wp_strip_all_tags($item->get_name());
            $quantity = max(1, $item->get_quantity());

            if ($item->get_type() === 'fee') {
                $price = round((float) $item->get_total() + (float) $item->get_total_tax(), 2);
            } else {
                $price = round((float) $order->get_item_subtotal($item, $tax_active), 2);
            }

            $items_total += $price * $quantity;

            $items[] = [
                'name'     => $name,
                'quantity' => $quantity,
                'price'    => $price,
                'vat_type' => 0,
            ];
        }

        $shipping = round((float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), 2);
        if ($shipping > 0) {
            $items_total += $shipping;
            $items[] = [
                'name'     => $order->get_shipping_method() ?: __('Shipping', 'payplus-slim'),
                'quantity' => 1,
                'price'    => $shipping,
                'vat_type' => 0,
            ];
        }

        // Reconcile rounding / coupon differences
        $order_total = round((float) $order->get_total(), 2);
        $diff        = round($items_total - $order_total, 2);

        if ($diff > 0.01) {
            $items[] = [
                'name'           => __('Discount', 'payplus-slim'),
                'quantity'       => 1,
                'price'          => $diff,
                'discount_type'  => 'amount',
                'discount_value' => $diff,
                'vat_type'       => 0,
            ];
        } elseif ($diff < -0.01) {
            $items[] = [
                'name'     => __('Adjustment', 'payplus-slim'),
                'quantity' => 1,
                'price'    => abs($diff),
                'vat_type' => 0,
            ];
        }

        return $items;
    }

    private function process_successful_return(WC_Order $order): void
    {
        $this->save_transaction_data_from_request($order);
        $this->run_ipn_verification($order);
    }

    private function save_transaction_data_from_request(WC_Order $order): void
    {
        $fields = ['transaction_uid', 'page_request_uid', 'number', 'type', 'four_digits', 'brand_name'];

        foreach ($fields as $field) {
            if (isset($_REQUEST[$field])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                $value = sanitize_text_field(wp_unslash($_REQUEST[$field])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                $order->update_meta_data('_payplus_slim_' . $field, $value);
            }
        }

        $txn_uid = isset($_REQUEST['transaction_uid']) ? sanitize_text_field(wp_unslash($_REQUEST['transaction_uid'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($txn_uid) {
            $order->set_transaction_id($txn_uid);
        }

        $order->save();
    }

    private function run_ipn_verification(WC_Order $order): void
    {
        $order_id         = $order->get_id();
        $transaction_uid  = $order->get_meta('_payplus_slim_transaction_uid');
        $page_request_uid = $order->get_meta('_payplus_slim_page_request_uid');

        $ipn_payload = ['related_transaction' => true];

        if (!empty($page_request_uid)) {
            $ipn_payload['payment_request_uid'] = $page_request_uid;
        } elseif (!empty($transaction_uid)) {
            $ipn_payload['transaction_uid'] = $transaction_uid;
        } else {
            $ipn_payload['more_info'] = (string) $order_id;
        }

        $response = $this->api_request('PaymentPages/ipn', $ipn_payload);

        if (is_wp_error($response)) {
            $this->log("IPN verify failed for order #{$order_id}: " . $response->get_error_message(), 'error');
            $order->add_order_note(__('PayPlus IPN verification failed — manual review needed.', 'payplus-slim'));
            $order->update_status('on-hold');
            $order->save();
            return;
        }

        $body = json_decode(wp_remote_retrieve_body($response), false);

        if (
            isset($body->results->status, $body->data->status_code)
            && $body->results->status === 'success'
            && $body->data->status_code === '000'
        ) {
            $this->log("IPN verified for order #{$order_id}");
            $this->save_ipn_meta($order, $body->data);
            $this->complete_order($order, $body->data);
            return;
        }

        $error = $body->results->description ?? 'Unknown';
        $this->log("IPN rejected for order #{$order_id}: {$error}", 'error');
        $order->add_order_note(__('PayPlus IPN rejected: ', 'payplus-slim') . $error);
        $order->save();
    }

    private function save_ipn_meta(WC_Order $order, object $data): void
    {
        $fields = ['transaction_uid', 'number', 'type', 'four_digits', 'brand_name', 'expiry_month', 'expiry_year', 'amount'];

        foreach ($fields as $field) {
            if (isset($data->$field)) {
                $order->update_meta_data('_payplus_slim_' . $field, $data->$field);
            }
        }

        if (isset($data->transaction_uid)) {
            $order->set_transaction_id($data->transaction_uid);
        }
    }

    private function complete_order(WC_Order $order, object $data): void
    {
        $type   = $data->type ?? '';
        $number = $data->number ?? '';

        if ($type === 'Approval') {
            $order->update_status('on-hold', __('PayPlus authorization. Voucher: ', 'payplus-slim') . $number);
        } elseif ($this->successful_status === 'processing') {
            $order->payment_complete($data->transaction_uid ?? '');
        } else {
            $order->update_status($this->successful_status, __('PayPlus payment confirmed. Voucher: ', 'payplus-slim') . $number);
        }

        $order->save();
    }

    private function order_is_finalized(WC_Order $order): bool
    {
        return in_array($order->get_status(), ['processing', 'completed'], true);
    }

    private function get_order_id_from_request(): int
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_REQUEST['more_info'])) {
            return absint($_REQUEST['more_info']);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_REQUEST['success_order_id'])) {
            return absint($_REQUEST['success_order_id']);
        }
        return 0;
    }

    private function finalize_session(): void
    {
        if (WC()->cart) {
            WC()->cart->empty_cart();
        }
        if (WC()->session) {
            WC()->session->__unset('order_awaiting_payment');
        }
    }

    // ─── API / Logging ───────────────────────────────────────────────────────────

    /**
     * @param array|string $payload
     */
    /**
     * @return array|WP_Error
     */
    private function api_request(string $endpoint, $payload)
    {
        $url  = $this->api_url . $endpoint;
        $body = is_array($payload) ? wp_json_encode($payload, JSON_UNESCAPED_UNICODE) : $payload;

        $args = [
            'body'        => $body,
            'timeout'     => 60,
            'httpversion' => '1.1',
            'blocking'    => true,
            'headers'     => [
                'Content-Type'     => 'application/json',
                'Authorization'    => wp_json_encode([
                    'api_key'    => $this->api_key,
                    'secret_key' => $this->secret_key,
                ]),
                'domain'           => home_url(),
                'X-creationsource' => 'WordPress PayPlus Slim',
                'X-versionpayplus' => PAYPLUS_SLIM_VERSION,
            ],
        ];

        $this->log("→ POST {$endpoint}");
        $this->log("  Payload: {$body}");

        $response = wp_remote_post($url, $args);

        if (!is_wp_error($response)) {
            $this->log("  Response [{$endpoint}]: " . wp_remote_retrieve_body($response));
        }

        return $response;
    }

    private function log(string $message, string $level = 'info'): void
    {
        if (!$this->logging_enabled) {
            return;
        }
        wc_get_logger()->log($level, $message, ['source' => 'payplus-slim']);
    }
}
