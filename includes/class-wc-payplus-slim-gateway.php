<?php
defined('ABSPATH') || exit;

class WC_PayPlus_Slim_Gateway extends WC_Payment_Gateway
{
    private $api_test_mode;
    private $api_key;
    private $secret_key;
    private $payment_page_id;
    private $transaction_type;
    private $api_url;
    private $payment_url;
    private $ipn_url;

    public function __construct()
    {
        $this->id                 = 'payplus-slim';
        $this->has_fields         = false;
        $this->method_title       = __('PayPlus Slim', 'payplus-slim');
        $this->method_description = __('Slim PayPlus gateway - redirect to payment page.', 'payplus-slim');
        $this->supports           = ['products', 'refunds'];

        $this->init_form_fields();
        $this->init_settings();

        $this->title           = $this->get_option('title');
        $this->description     = $this->get_option('description');
        $this->api_test_mode   = $this->get_option('api_test_mode') === 'yes';
        $this->api_key         = $this->api_test_mode ? $this->get_option('dev_api_key') : $this->get_option('api_key');
        $this->secret_key      = $this->api_test_mode ? $this->get_option('dev_secret_key') : $this->get_option('secret_key');
        $this->payment_page_id = $this->api_test_mode ? $this->get_option('dev_payment_page_id') : $this->get_option('payment_page_id');
        $this->transaction_type = $this->get_option('transaction_type', '1');

        $this->api_url     = $this->api_test_mode ? PAYPLUS_SLIM_API_URL_DEV : PAYPLUS_SLIM_API_URL_PRODUCTION;
        $this->payment_url = $this->api_url . 'PaymentPages/generateLink';
        $this->ipn_url     = $this->api_url . 'PaymentPages/ipn';

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_api_payplus_slim_gateway', [$this, 'handle_ipn_response']);
        add_action('woocommerce_api_payplus_slim_callback', [$this, 'handle_callback']);
    }

    public function init_form_fields()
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
                'title'       => __('Environment', 'payplus-slim'),
                'type'        => 'select',
                'options'     => [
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

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);

        $redirect_to = $order->get_checkout_payment_url(true);

        return [
            'result'   => 'success',
            'redirect' => $redirect_to,
        ];
    }

    /**
     * Receipt page - called when user lands on the pay page.
     * Generates the PayPlus link and redirects.
     */
    public function receipt_page($order_id)
    {
        $payload  = $this->build_payload($order_id);
        $response = $this->api_request($this->payment_url, $payload);

        if (is_wp_error($response)) {
            $this->log('Payment page request failed: ' . $response->get_error_message(), 'error');
            wc_add_notice(__('Payment error: could not connect to payment provider.', 'payplus-slim'), 'error');
            return;
        }

        $body = json_decode(wp_remote_retrieve_body($response));

        if (isset($body->data->payment_page_link)) {
            $order = wc_get_order($order_id);
            $order->update_meta_data('_payplus_slim_page_request_uid', $body->data->page_request_uid ?? '');
            $order->save();

            $this->log('Redirecting order #' . $order_id . ' to: ' . $body->data->payment_page_link);

            wp_redirect($body->data->payment_page_link);
            exit;
        }

        $error_desc = $body->results->description ?? 'Unknown error';
        $this->log('Payment page generation failed for order #' . $order_id . ': ' . $error_desc, 'error');
        wc_add_notice(__('Payment error: ', 'payplus-slim') . esc_html($error_desc), 'error');
    }

    /**
     * Build the API payload from order data.
     */
    private function build_payload($order_id)
    {
        $order    = wc_get_order($order_id);
        $langCode = explode('_', get_locale());

        $success_url = add_query_arg('wc-api', 'payplus_slim_gateway', home_url('/'));
        $callback_url = add_query_arg([
            'wc-api'   => 'payplus_slim_callback',
            '_wpnonce' => wp_create_nonce('payplus_slim_callback'),
        ], home_url('/'));

        $error_page = wc_get_checkout_url();

        $customer = $this->get_customer_data($order);
        $items    = $this->get_items_data($order);

        $payload = [
            'payment_page_uid'         => $this->payment_page_id,
            'charge_method'            => intval($this->transaction_type),
            'expiry_datetime'          => '30',
            'language_code'            => strtolower($langCode[0] ?? 'he'),
            'refURL_success'           => $success_url . '&success_order_id=' . $order_id . '&_wpnonce=' . wp_create_nonce('payplus_slim_return'),
            'refURL_failure'           => $error_page,
            'refURL_callback'          => $callback_url,
            'currency_code'            => $order->get_currency(),
            'amount'                   => round(floatval($order->get_total()), 2),
            'more_info'                => (string) $order_id,
            'more_info_4'              => 'payplus-slim-' . PAYPLUS_SLIM_VERSION,
            'customer'                 => $customer,
            'items'                    => $items,
            'sendEmailApproval'        => false,
            'sendEmailFailure'         => false,
            'create_token'             => false,
            'hide_other_charge_methods' => true,
            'charge_default'           => 'credit-card',
        ];

        return $payload;
    }

    /**
     * Extract customer info from WC order.
     */
    private function get_customer_data($order)
    {
        $customer = [];

        $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        if ($name) {
            $customer['customer_name'] = $name;
        }
        if ($order->get_billing_email()) {
            $customer['email'] = $order->get_billing_email();
        }
        if ($order->get_billing_phone()) {
            $customer['phone'] = $order->get_billing_phone();
        }

        $address = trim($order->get_billing_address_1() . ' ' . $order->get_billing_address_2());
        if ($address) {
            $customer['address'] = $address;
        }
        if ($order->get_billing_city()) {
            $customer['city'] = $order->get_billing_city();
        }
        if ($order->get_billing_postcode()) {
            $customer['postal_code'] = $order->get_billing_postcode();
        }
        if ($order->get_billing_country()) {
            $customer['country_iso'] = $order->get_billing_country();
        }

        return $customer;
    }

    /**
     * Build items array from order line items.
     */
    private function get_items_data($order)
    {
        $items        = [];
        $wc_tax       = wc_tax_enabled();
        $total_amount = 0;

        foreach ($order->get_items(['line_item', 'fee']) as $item) {
            $name     = wp_strip_all_tags($item->get_name());
            $quantity = $item->get_quantity() ?: 1;

            if ($item->get_type() === 'fee') {
                $price = round(floatval($item->get_total()) + floatval($item->get_total_tax()), 2);
            } else {
                $price = round($order->get_item_subtotal($item, $wc_tax), 2);
            }

            $total_amount += $price * $quantity;

            $items[] = [
                'name'     => $name,
                'quantity' => $quantity,
                'price'    => $price,
                'vat_type' => 0,
            ];
        }

        // Shipping
        $shipping = round(floatval($order->get_shipping_total()) + floatval($order->get_shipping_tax()), 2);
        if ($shipping > 0) {
            $total_amount += $shipping;
            $items[] = [
                'name'     => $order->get_shipping_method() ?: __('Shipping', 'payplus-slim'),
                'quantity' => 1,
                'price'    => $shipping,
                'vat_type' => 0,
            ];
        }

        // Discount handling - if there's a difference between items total and order total,
        // add a discount line to reconcile
        $order_total = round(floatval($order->get_total()), 2);
        $diff = round($total_amount - $order_total, 2);
        if ($diff > 0.01) {
            $items[] = [
                'name'           => __('Discount', 'payplus-slim'),
                'quantity'       => 1,
                'price'          => $diff,
                'discount_type'  => 'amount',
                'discount_value' => $diff,
                'vat_type'       => 0,
            ];
        }

        return $items;
    }

    /**
     * IPN response handler - when customer returns from payment page.
     */
    public function handle_ipn_response()
    {
        $order_id = isset($_REQUEST['more_info']) ? absint($_REQUEST['more_info']) : 0;
        if (!$order_id) {
            $order_id = isset($_REQUEST['success_order_id']) ? absint($_REQUEST['success_order_id']) : 0;
        }

        if (!$order_id) {
            wp_die('Invalid request - no order ID');
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            wp_die('Order not found');
        }

        $status_code = isset($_REQUEST['status_code']) ? sanitize_text_field(wp_unslash($_REQUEST['status_code'])) : '';

        if ($status_code === '000') {
            $transaction_uid = isset($_REQUEST['transaction_uid']) ? sanitize_text_field(wp_unslash($_REQUEST['transaction_uid'])) : '';
            $page_request_uid = isset($_REQUEST['page_request_uid']) ? sanitize_text_field(wp_unslash($_REQUEST['page_request_uid'])) : '';
            $type = isset($_REQUEST['type']) ? sanitize_text_field(wp_unslash($_REQUEST['type'])) : '';
            $number = isset($_REQUEST['number']) ? sanitize_text_field(wp_unslash($_REQUEST['number'])) : '';

            $order->update_meta_data('_payplus_slim_transaction_uid', $transaction_uid);
            $order->update_meta_data('_payplus_slim_page_request_uid', $page_request_uid);
            $order->set_transaction_id($transaction_uid);

            if ($type === 'Approval') {
                $order->update_status('on-hold', __('PayPlus authorization received. Transaction: ', 'payplus-slim') . $number);
            } else {
                $this->verify_and_complete_order($order, $transaction_uid, $page_request_uid, $number);
            }

            $order->save();

            if (WC()->cart) {
                WC()->cart->empty_cart();
            }

            wp_redirect($order->get_checkout_order_received_url());
            exit;
        }

        // Payment failed
        $this->log('Payment failed for order #' . $order_id . ' status_code: ' . $status_code, 'error');
        wc_add_notice(__('Payment was not successful. Please try again.', 'payplus-slim'), 'error');
        wp_redirect(wc_get_checkout_url());
        exit;
    }

    /**
     * Callback handler - server-to-server notification from PayPlus.
     */
    public function handle_callback()
    {
        $order_id = isset($_REQUEST['more_info']) ? absint($_REQUEST['more_info']) : 0;
        if (!$order_id) {
            status_header(400);
            exit('No order ID');
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            status_header(404);
            exit('Order not found');
        }

        $status_code = isset($_REQUEST['status_code']) ? sanitize_text_field(wp_unslash($_REQUEST['status_code'])) : '';
        $transaction_uid = isset($_REQUEST['transaction_uid']) ? sanitize_text_field(wp_unslash($_REQUEST['transaction_uid'])) : '';
        $page_request_uid = isset($_REQUEST['page_request_uid']) ? sanitize_text_field(wp_unslash($_REQUEST['page_request_uid'])) : '';
        $type = isset($_REQUEST['type']) ? sanitize_text_field(wp_unslash($_REQUEST['type'])) : '';
        $number = isset($_REQUEST['number']) ? sanitize_text_field(wp_unslash($_REQUEST['number'])) : '';

        $this->log('Callback received for order #' . $order_id . ' | status_code: ' . $status_code . ' | type: ' . $type);

        if ($status_code === '000') {
            $order->update_meta_data('_payplus_slim_transaction_uid', $transaction_uid);
            $order->update_meta_data('_payplus_slim_page_request_uid', $page_request_uid);
            $order->set_transaction_id($transaction_uid);

            if ($type === 'Approval') {
                if (!in_array($order->get_status(), ['processing', 'completed'])) {
                    $order->update_status('on-hold', __('PayPlus authorization (callback). Transaction: ', 'payplus-slim') . $number);
                }
            } else {
                $this->verify_and_complete_order($order, $transaction_uid, $page_request_uid, $number);
            }

            $order->save();
        }

        status_header(200);
        exit('OK');
    }

    /**
     * Verify IPN with PayPlus server and complete the order.
     */
    private function verify_and_complete_order($order, $transaction_uid, $page_request_uid, $number)
    {
        $order_id = $order->get_id();

        // Don't process if already in a final state
        if (in_array($order->get_status(), ['processing', 'completed'])) {
            return;
        }

        // Verify with PayPlus IPN endpoint
        $ipn_payload = [];
        if (!empty($page_request_uid)) {
            $ipn_payload['payment_request_uid'] = $page_request_uid;
        } elseif (!empty($transaction_uid)) {
            $ipn_payload['transaction_uid'] = $transaction_uid;
        } else {
            $ipn_payload['more_info'] = (string) $order_id;
        }
        $ipn_payload['related_transaction'] = true;

        $response = $this->api_request($this->ipn_url, $ipn_payload);

        if (is_wp_error($response)) {
            $this->log('IPN verification failed for order #' . $order_id . ': ' . $response->get_error_message(), 'error');
            $order->add_order_note(__('PayPlus IPN verification failed - manual review needed.', 'payplus-slim'));
            $order->update_status('on-hold');
            return;
        }

        $body = json_decode(wp_remote_retrieve_body($response));

        if (isset($body->results->status) && $body->results->status === 'success' && isset($body->data->status_code) && $body->data->status_code === '000') {
            $this->log('IPN verified for order #' . $order_id);

            $this->save_transaction_meta($order, $body->data);

            $target_status = $this->get_option('successful_order_status', 'processing');

            if ($target_status === 'processing') {
                $order->payment_complete($transaction_uid);
            } else {
                $order->update_status($target_status, __('PayPlus payment confirmed. Transaction: ', 'payplus-slim') . $number);
            }
        } else {
            $error = $body->results->description ?? 'Unknown';
            $this->log('IPN verification rejected for order #' . $order_id . ': ' . $error, 'error');
            $order->add_order_note(__('PayPlus IPN rejected: ', 'payplus-slim') . $error);
        }
    }

    /**
     * Save transaction metadata from IPN response.
     */
    private function save_transaction_meta($order, $data)
    {
        $fields = [
            'transaction_uid', 'number', 'type', 'four_digits',
            'brand_name', 'expiry_month', 'expiry_year', 'amount',
        ];

        foreach ($fields as $field) {
            if (isset($data->$field)) {
                $order->update_meta_data('_payplus_slim_' . $field, $data->$field);
            }
        }
    }

    /**
     * Process refund via PayPlus API.
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);
        $transaction_uid = $order->get_meta('_payplus_slim_transaction_uid');

        if (empty($transaction_uid)) {
            return new WP_Error('missing_transaction', __('No PayPlus transaction UID found for this order.', 'payplus-slim'));
        }

        $payload = [
            'transaction_uid' => $transaction_uid,
            'amount'          => round(floatval($amount), 2),
        ];

        if ($reason) {
            $payload['more_info'] = $reason;
        }

        $refund_url = $this->api_url . 'Transactions/RefundByTransactionUID';
        $response   = $this->api_request($refund_url, $payload);

        if (is_wp_error($response)) {
            $this->log('Refund failed for order #' . $order_id . ': ' . $response->get_error_message(), 'error');
            return new WP_Error('refund_failed', $response->get_error_message());
        }

        $body = json_decode(wp_remote_retrieve_body($response));

        if (isset($body->results->status) && $body->results->status === 'success') {
            $this->log('Refund successful for order #' . $order_id . ' amount: ' . $amount);
            $order->add_order_note(
                sprintf(__('PayPlus refund of %s processed. Transaction: %s', 'payplus-slim'), $amount, $body->data->transaction_uid ?? '')
            );
            return true;
        }

        $error = $body->results->description ?? __('Refund rejected by PayPlus.', 'payplus-slim');
        $this->log('Refund rejected for order #' . $order_id . ': ' . $error, 'error');
        return new WP_Error('refund_rejected', $error);
    }

    /**
     * Make API request to PayPlus.
     */
    private function api_request($url, $payload)
    {
        $body = is_string($payload) ? $payload : wp_json_encode($payload, JSON_UNESCAPED_UNICODE);

        $args = [
            'body'        => $body,
            'timeout'     => 60,
            'httpversion' => '1.0',
            'blocking'    => true,
            'headers'     => [
                'Content-Type'    => 'application/json',
                'Authorization'   => wp_json_encode([
                    'api_key'    => $this->api_key,
                    'secret_key' => $this->secret_key,
                ]),
                'domain'          => home_url(),
                'X-creationsource' => 'WordPress PayPlus Slim',
                'X-versionpayplus' => PAYPLUS_SLIM_VERSION,
            ],
        ];

        $this->log('API Request to: ' . $url);
        $this->log('Payload: ' . $body);

        $response = wp_remote_post($url, $args);

        if (!is_wp_error($response)) {
            $this->log('Response: ' . wp_remote_retrieve_body($response));
        }

        return $response;
    }

    /**
     * Log messages if logging is enabled.
     */
    private function log($message, $level = 'info')
    {
        if ($this->get_option('logging') !== 'yes') {
            return;
        }
        $logger = wc_get_logger();
        $logger->log($level, $message, ['source' => 'payplus-slim']);
    }
}

// Hook receipt page outside the class (WooCommerce needs this for the redirect flow)
add_action('woocommerce_receipt_payplus-slim', function ($order_id) {
    $gateways = WC()->payment_gateways()->get_available_payment_gateways();
    if (isset($gateways['payplus-slim'])) {
        $gateways['payplus-slim']->receipt_page($order_id);
    }
});
