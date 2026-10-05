<?php
defined('ABSPATH') || exit;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;

/**
 * PayPlus Slim order admin UI (HPOS + legacy order screens).
 */
class WC_PayPlus_Slim_Admin_Order
{
    public const META_PAYLOAD            = '_payplus_slim_payload';
    public const META_RESPONSE           = '_payplus_slim_response';
    public const META_PAGE_REQUEST_UID   = '_payplus_slim_page_request_uid';
    public const META_CALLBACK_RESPONSE  = '_payplus_slim_callback_response';
    public const META_METHOD             = '_payplus_slim_method';
    public const META_COMPLETION_TRIGGER = '_payplus_slim_completion_trigger';

    public static function init(): void
    {
        add_action('add_meta_boxes', [__CLASS__, 'register_metabox']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
    }

    public static function register_metabox(): void
    {
        $screen = self::get_order_screen_id();
        if ($screen === '') {
            return;
        }

        add_meta_box(
            'payplus-slim-order-data',
            self::get_metabox_title(),
            [__CLASS__, 'render_metabox'],
            $screen,
            'side',
            'default'
        );
    }

    public static function enqueue_assets(string $hook): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== self::get_order_screen_id()) {
            return;
        }

        wp_enqueue_style(
            'payplus-slim-admin-order',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/admin-order.css',
            [],
            PAYPLUS_SLIM_VERSION
        );

        wp_enqueue_script(
            'payplus-slim-admin-order',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/admin-order.min.js',
            [],
            PAYPLUS_SLIM_VERSION,
            true
        );
        wp_localize_script('payplus-slim-admin-order', 'payplusSlimAdminOrder', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('payplus_slim_capture'),
            'i18n'    => [
                /* translators: %s: amount to charge */
                'confirm' => __('Charge %s on PayPlus for this order?', 'payplus-payment-gateway-slim'),
                'working' => __('Charging…', 'payplus-payment-gateway-slim'),
                'failed'  => __('The charge failed.', 'payplus-payment-gateway-slim'),
            ],
        ]);
    }

    private static function render_capture_box(WC_Order $order): void
    {
        $gateways = function_exists('WC') && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        $gateway  = $gateways['payplus-slim'] ?? null;
        if (!$gateway instanceof WC_PayPlus_Slim_Gateway || !$gateway->can_capture_authorization($order)) {
            return;
        }

        $total = wc_format_decimal($order->get_total(), wc_get_price_decimals());

        echo '<div class="payplus-slim-capture" data-order-id="' . esc_attr((string) $order->get_id()) . '">';
        echo '<p class="payplus-slim-capture__title"><strong>'
            . esc_html__('Charge this authorization (J5)', 'payplus-payment-gateway-slim')
            . '</strong></p>';
        echo '<label class="screen-reader-text" for="payplus-slim-capture-amount">'
            . esc_html__('Amount to charge', 'payplus-payment-gateway-slim')
            . '</label>';
        echo '<div class="payplus-slim-capture__row">';
        echo '<input type="number" id="payplus-slim-capture-amount" class="payplus-slim-capture__amount" step="0.01" min="0.01"'
            . ' max="' . esc_attr($total) . '" value="' . esc_attr($total) . '" />';
        echo '<button type="button" class="button button-primary payplus-slim-capture__button">'
            . esc_html__('Charge', 'payplus-payment-gateway-slim')
            . '</button>';
        echo '</div>';
        echo '<p class="payplus-slim-capture__notice" role="status" aria-live="polite"></p>';
        echo '</div>';
    }

    /**
     * @param WP_Post|WC_Order $post_or_order
     */
    public static function render_metabox($post_or_order): void
    {
        $order = ($post_or_order instanceof WP_Post)
            ? wc_get_order($post_or_order->ID)
            : $post_or_order;

        if (!$order instanceof WC_Order) {
            return;
        }

        if (!self::is_payplus_slim_order($order)) {
            echo '<p class="payplus-slim-order-empty">'
                . esc_html__('This order was not paid with PayPlus Slim.', 'payplus-payment-gateway-slim')
                . '</p>';
            return;
        }

        $response_json  = (string) $order->get_meta(self::META_RESPONSE);
        $callback_json  = (string) $order->get_meta(self::META_CALLBACK_RESPONSE);
        $payload_json   = (string) $order->get_meta(self::META_PAYLOAD);
        $page_uid       = (string) $order->get_meta(self::META_PAGE_REQUEST_UID);
        $method         = (string) $order->get_meta(self::META_METHOD);
        $trigger        = (string) $order->get_meta(self::META_COMPLETION_TRIGGER);

        $response = self::decode_json($response_json);
        if (!$response) {
            $response = self::normalize_callback_as_response(self::decode_json($callback_json));
        }

        echo '<div class="payplus-slim-order-box">';

        self::render_capture_box($order);

        if (class_exists('WC_PayPlus_Slim_Invoice')) {
            WC_PayPlus_Slim_Invoice::render_single_order_button($order);
        }

        self::render_completion_badge($order, $trigger);

        if ($method !== '') {
            echo '<p class="payplus-slim-order-method"><strong>'
                . esc_html__('Method', 'payplus-payment-gateway-slim')
                . ':</strong> '
                . esc_html($method)
                . '</p>';
        }

        if ($page_uid !== '') {
            echo '<p class="payplus-slim-order-page-uid"><strong>'
                . esc_html__('Page UID', 'payplus-payment-gateway-slim')
                . ':</strong> <code>'
                . esc_html($page_uid)
                . '</code></p>';
        }

        if (is_array($response)) {
            self::render_transaction_summary($order, $response);
        } else {
            echo '<p class="payplus-slim-order-empty">'
                . esc_html__('No PayPlus transaction response stored yet.', 'payplus-payment-gateway-slim')
                . '</p>';
        }

        self::render_raw_details(
            [
                'payplus_payload'            => $payload_json,
                'payplus_response'           => $response_json,
                'payplus_page_uid'           => $page_uid,
                'payplus_callback_response'  => $callback_json,
                'payplus_method'             => $method,
                'payplus_completion_trigger' => $trigger,
            ]
        );

        echo '</div>';
    }

    private static function get_order_screen_id(): string
    {
        if (
            class_exists(CustomOrdersTableController::class)
            && function_exists('wc_get_container')
            && wc_get_container()->get(CustomOrdersTableController::class)->custom_orders_table_usage_is_enabled()
        ) {
            return wc_get_page_screen_id('shop-order');
        }

        return 'shop_order';
    }

    private static function get_metabox_title(): string
    {
        $logo = PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/PayPlusLogo.svg';

        return sprintf(
            '<img class="payplus-slim-order-metabox-logo" src="%1$s" alt="%2$s" /> %3$s',
            esc_url($logo),
            esc_attr__('PayPlus', 'payplus-payment-gateway-slim'),
            esc_html__('PayPlus Slim', 'payplus-payment-gateway-slim')
        );
    }

    private static function is_payplus_slim_order(WC_Order $order): bool
    {
        $method = (string) $order->get_payment_method();
        if (strpos($method, 'payplus-slim') === 0) {
            return true;
        }

        return $order->get_meta(self::META_PAGE_REQUEST_UID) !== ''
            || $order->get_meta(self::META_RESPONSE) !== ''
            || $order->get_meta(self::META_CALLBACK_RESPONSE) !== ''
            || $order->get_meta(self::META_PAYLOAD) !== '';
    }

    private static function render_completion_badge(WC_Order $order, string $trigger): void
    {
        $type = strtolower((string) $order->get_meta('_payplus_slim_type'));
        if ($trigger !== '' && in_array($type, ['approval', 'check'], true)) {
            echo '<p class="payplus-slim-order-trigger payplus-slim-order-trigger--approval"><strong>'
                . esc_html__('Status', 'payplus-payment-gateway-slim')
                . ':</strong> '
                . esc_html__('Approved, not paid', 'payplus-payment-gateway-slim')
                . '</p>';
            return;
        }

        $labels = [
            'return'         => __('Paid via customer return / payment process', 'payplus-payment-gateway-slim'),
            'callback'       => __('Paid via PayPlus server callback', 'payplus-payment-gateway-slim'),
            'hosted_confirm' => __('Paid via hosted fields confirmation', 'payplus-payment-gateway-slim'),
            'admin_capture'  => __('Paid by charging the authorization (J5) from the order screen', 'payplus-payment-gateway-slim'),
        ];

        if ($trigger === '' || !isset($labels[$trigger])) {
            echo '<p class="payplus-slim-order-trigger payplus-slim-order-trigger--pending">'
                . esc_html__('Status not yet finalized by PayPlus.', 'payplus-payment-gateway-slim')
                . '</p>';
            return;
        }

        echo '<p class="payplus-slim-order-trigger payplus-slim-order-trigger--'
            . esc_attr($trigger)
            . '"><strong>'
            . esc_html__('Completed by', 'payplus-payment-gateway-slim')
            . ':</strong> '
            . esc_html($labels[$trigger])
            . '</p>';
    }

    /**
     * @param array<string, mixed> $response
     */
    private static function render_transaction_summary(WC_Order $order, array $response): void
    {
        $transactions = [];
        $related      = isset($response['related_transactions']) && is_array($response['related_transactions'])
            ? $response['related_transactions']
            : [];

        if ($related !== [] && array_values($related) === $related) {
            // Split payment: the related list is the payment itself.
            foreach ($related as $transaction) {
                if (is_array($transaction)) {
                    $transactions[] = $transaction;
                }
            }
        } else {
            // Charge of an authorization: the charge first, then its parent approval.
            unset($response['related_transactions']);
            $transactions[] = $response;
            foreach ($related as $group) {
                if (!is_array($group)) {
                    continue;
                }
                foreach ($group as $transaction) {
                    if (is_array($transaction)) {
                        $transactions[] = $transaction;
                    }
                }
            }
        }

        foreach ($transactions as $index => $transaction) {
            if ($index > 0) {
                echo '<hr class="payplus-slim-order-separator" />';
            }
            self::render_transaction_table($order, $transaction);
        }
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private static function render_transaction_table(WC_Order $order, array $transaction): void
    {
        $type   = (string) ($transaction['type'] ?? $order->get_meta('_payplus_slim_type'));
        $status = (string) ($transaction['status'] ?? '');
        if ($status === '' && (string) ($transaction['status_code'] ?? '') === '000') {
            $status = 'approved';
        }

        $heading_type = ($type === 'Approval' || $type === 'Check')
            ? __('Pre-Authorization', 'payplus-payment-gateway-slim')
            : __('Payment', 'payplus-payment-gateway-slim');

        $status_label = $status === 'rejected'
            ? '<span class="payplus-slim-status-rejected">' . esc_html__('Rejected', 'payplus-payment-gateway-slim') . '</span>'
            : esc_html(ucfirst($status !== '' ? $status : __('Approved', 'payplus-payment-gateway-slim')));

        $method = (string) (
            $transaction['method']
            ?? $transaction['alternative_method_name']
            ?? $order->get_meta(self::META_METHOD)
        );

        $expiry_month = (string) ($transaction['expiry_month'] ?? $order->get_meta('_payplus_slim_expiry_month'));
        $expiry_year  = (string) ($transaction['expiry_year'] ?? $order->get_meta('_payplus_slim_expiry_year'));
        $expiry       = ($expiry_month !== '' || $expiry_year !== '')
            ? trim($expiry_month . '/' . $expiry_year, '/')
            : '';

        $amount = $transaction['amount'] ?? $order->get_meta('_payplus_slim_amount');
        if ($amount !== '' && $amount !== null) {
            $amount = wc_price((float) $amount, ['currency' => $order->get_currency()]);
        } else {
            $amount = '';
        }

        $rows = [
            __('Transaction #', 'payplus-payment-gateway-slim') => (string) ($transaction['number'] ?? $order->get_meta('_payplus_slim_number')),
            __('DateTime', 'payplus-payment-gateway-slim')      => (string) ($transaction['date'] ?? ''),
            __('Method', 'payplus-payment-gateway-slim')        => $method,
            __('Brand', 'payplus-payment-gateway-slim')         => (string) ($transaction['brand_name'] ?? $order->get_meta('_payplus_slim_brand_name')),
            __('Issuer', 'payplus-payment-gateway-slim')        => (string) ($transaction['issuer_name'] ?? $transaction['clearing_name'] ?? ''),
            __('Type', 'payplus-payment-gateway-slim')          => $type,
            __('Last Digits', 'payplus-payment-gateway-slim')   => (string) ($transaction['four_digits'] ?? $order->get_meta('_payplus_slim_four_digits')),
            __('Expiry Date', 'payplus-payment-gateway-slim')   => $expiry,
            __('Payments', 'payplus-payment-gateway-slim')      => (string) ($transaction['number_of_payments'] ?? ''),
            __('Voucher #', 'payplus-payment-gateway-slim')     => (string) ($transaction['voucher_num'] ?? ''),
            __('Approval #', 'payplus-payment-gateway-slim')    => (string) ($transaction['approval_num'] ?? ''),
            __('Token', 'payplus-payment-gateway-slim')         => (string) ($transaction['token_uid'] ?? ''),
            __('Total', 'payplus-payment-gateway-slim')         => $amount,
            __('Status', 'payplus-payment-gateway-slim')        => $status_label,
        ];

        echo '<div class="payplus-slim-order-heading">'
            . esc_html(sprintf(
                /* translators: 1: Payment or Pre-Authorization */
                __('PayPlus %s', 'payplus-payment-gateway-slim'),
                $heading_type
            ))
            . ' '
            . wp_kses_post($status_label)
            . '</div>';

        echo '<table class="payplus-slim-order-table"><tbody>';
        foreach ($rows as $label => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            echo '<tr><th scope="row">' . esc_html((string) $label) . '</th><td>';
            if ($label === __('Total', 'payplus-payment-gateway-slim') || $label === __('Status', 'payplus-payment-gateway-slim')) {
                echo wp_kses_post((string) $value);
            } else {
                echo esc_html((string) $value);
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /**
     * @param array<string, string> $fields
     */
    private static function render_raw_details(array $fields): void
    {
        $items = array_filter($fields, static function ($value) {
            return $value !== '';
        });

        if ($items === []) {
            return;
        }

        echo '<div class="payplus-slim-order-raw">';
        echo '<p class="payplus-slim-order-raw-title">'
            . esc_html__('Raw PayPlus fields', 'payplus-payment-gateway-slim')
            . '</p>';
        echo '<div class="payplus-slim-order-raw-buttons">';

        foreach ($items as $key => $value) {
            $pretty = self::pretty_json($value);
            $panel_id = 'payplus-slim-raw-' . sanitize_html_class($key);

            echo '<details class="payplus-slim-order-raw-item">';
            echo '<summary class="button">' . esc_html($key) . '</summary>';
            echo '<dl class="payplus-slim-order-raw-list" id="' . esc_attr($panel_id) . '">';
            echo '<dt><code>' . esc_html($key) . '</code></dt>';
            echo '<dd><pre>' . esc_html($pretty) . '</pre></dd>';
            echo '</dl>';
            echo '</details>';
        }

        echo '</div></div>';
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decode_json(string $json): ?array
    {
        if ($json === '') {
            return null;
        }

        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Map callback payload shape onto the flatter IPN response fields used by the UI.
     *
     * @param array<string, mixed>|null $callback
     * @return array<string, mixed>|null
     */
    private static function normalize_callback_as_response(?array $callback): ?array
    {
        if (!$callback) {
            return null;
        }

        $transaction = [];
        if (!empty($callback['transaction']) && is_array($callback['transaction'])) {
            $transaction = $callback['transaction'];
        } elseif (!empty($callback['data']['transaction']) && is_array($callback['data']['transaction'])) {
            $transaction = $callback['data']['transaction'];
        }

        if ($transaction === []) {
            return $callback;
        }

        $card = [];
        if (!empty($callback['data']['card_information']) && is_array($callback['data']['card_information'])) {
            $card = $callback['data']['card_information'];
        } elseif (!empty($callback['card_information']) && is_array($callback['card_information'])) {
            $card = $callback['card_information'];
        }

        return array_filter([
            'amount'                   => $transaction['amount'] ?? null,
            'method'                   => $transaction['method'] ?? $transaction['alternative_method_name'] ?? null,
            'alternative_method_name'  => $transaction['alternative_method_name'] ?? null,
            'brand_name'               => $card['brand_name'] ?? $transaction['brand_name'] ?? null,
            'issuer_name'              => $card['issuer_name'] ?? $transaction['issuer_name'] ?? null,
            'type'                     => $transaction['type'] ?? null,
            'number'                   => $transaction['number'] ?? null,
            'date'                     => $transaction['date'] ?? null,
            'four_digits'              => $card['four_digits'] ?? $transaction['four_digits'] ?? null,
            'expiry_month'             => $card['expiry_month'] ?? $transaction['expiry_month'] ?? null,
            'expiry_year'              => $card['expiry_year'] ?? $transaction['expiry_year'] ?? null,
            'number_of_payments'       => $transaction['number_of_payments']
                ?? ($transaction['payments']['number_of_payments'] ?? null),
            'voucher_num'              => $transaction['voucher_num'] ?? $transaction['voucher_number'] ?? null,
            'approval_num'             => $transaction['approval_num'] ?? $transaction['approval_number'] ?? null,
            'token_uid'                => $card['token'] ?? $transaction['token_uid'] ?? null,
            'status'                   => $transaction['status'] ?? null,
            'status_code'              => $transaction['status_code'] ?? null,
            'page_request_uid'         => $transaction['payment_page_request_uid']
                ?? $transaction['page_request_uid']
                ?? null,
        ], static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    private static function pretty_json(string $value): string
    {
        $decoded = json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return (string) wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $value;
    }
}
