<?php
defined('ABSPATH') || exit;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;

/**
 * PayPlus Invoice+ (Books) receipt lookup for admin orders.
 */
class WC_PayPlus_Slim_Invoice
{
    public const META_ORIGINAL_URL      = '_payplus_slim_invoice_original_url';
    public const META_COPY_URL          = '_payplus_slim_invoice_copy_url';
    public const META_MORE_INFO         = '_payplus_slim_more_info';
    public const META_PAYMENT_PAGE_UID  = '_payplus_slim_payment_page_uid';
    public const META_LOOKUP_KEY        = '_payplus_slim_invoice_lookup_key';
    public const MAX_BATCH              = 50;

    public static function init(): void
    {
        add_action('wp_ajax_payplus_slim_invoice_lookup', [__CLASS__, 'ajax_lookup']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
        add_filter('manage_edit-shop_order_columns', [__CLASS__, 'add_orders_column']);
        add_action('manage_shop_order_posts_custom_column', [__CLASS__, 'render_orders_column'], 10, 2);
        add_filter('woocommerce_shop_order_list_table_columns', [__CLASS__, 'add_orders_column']);
        add_action('woocommerce_shop_order_list_table_custom_column', [__CLASS__, 'render_hpos_column'], 10, 2);
    }

    public static function is_enabled(): bool
    {
        $settings = self::get_settings();
        return ($settings['enable_invoice_plus'] ?? 'no') === 'yes';
    }

    /**
     * @return array<string, mixed>
     */
    private static function get_settings(): array
    {
        $settings = get_option('woocommerce_payplus-slim_settings', []);
        return is_array($settings) ? $settings : [];
    }

    public static function enqueue_assets(string $hook): void
    {
        if (!self::is_enabled() || !current_user_can('edit_shop_orders')) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen) {
            return;
        }

        $is_list = in_array($screen->id, ['edit-shop_order', 'woocommerce_page_wc-orders'], true);
        $is_single = $screen->id === self::get_order_screen_id();
        if (!$is_list && !$is_single) {
            return;
        }

        wp_enqueue_style(
            'payplus-slim-admin-order',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/admin-order.css',
            [],
            PAYPLUS_SLIM_VERSION
        );
        wp_enqueue_script(
            'payplus-slim-admin-invoice',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/admin-invoice.min.js',
            ['jquery'],
            PAYPLUS_SLIM_VERSION,
            true
        );
        wp_localize_script(
            'payplus-slim-admin-invoice',
            'payplusSlimInvoice',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce'   => wp_create_nonce('payplus_slim_invoice'),
                'i18n'    => [
                    'receiptNotAvailable' => __('The receipt is not available yet.', 'payplus-payment-gateway-slim'),
                    'viewReceipt'         => __('View receipt', 'payplus-payment-gateway-slim'),
                    'lookingUp'           => __('Looking up receipt…', 'payplus-payment-gateway-slim'),
                ],
            ]
        );
    }

    /**
     * @param array<string, string> $columns
     * @return array<string, string>
     */
    public static function add_orders_column(array $columns): array
    {
        if (!self::is_enabled() || !current_user_can('edit_shop_orders')) {
            return $columns;
        }

        $columns['payplus_slim_invoice'] = __('Invoice+', 'payplus-payment-gateway-slim');
        return $columns;
    }

    /**
     * @param string $column
     * @param int    $post_id
     */
    public static function render_orders_column(string $column, $post_id): void
    {
        if ($column !== 'payplus_slim_invoice') {
            return;
        }

        $order = wc_get_order((int) $post_id);
        if ($order instanceof WC_Order) {
            self::render_list_cell($order);
        }
    }

    /**
     * @param string   $column
     * @param WC_Order $order
     */
    public static function render_hpos_column(string $column, $order): void
    {
        if ($column !== 'payplus_slim_invoice' || !$order instanceof WC_Order) {
            return;
        }

        self::render_list_cell($order);
    }

    public static function render_list_cell(WC_Order $order): void
    {
        if (!self::is_payplus_slim_order($order)) {
            echo '<span class="payplus-slim-invoice payplus-slim-invoice--na">—</span>';
            return;
        }

        $cached = self::get_usable_cached_url($order);
        echo '<span class="payplus-slim-invoice"';
        if ($cached !== '' || self::get_transaction_uuid($order) !== '') {
            echo ' data-order-id="' . esc_attr((string) $order->get_id()) . '"';
        }
        if ($cached !== '') {
            echo ' data-cached-url="' . esc_url($cached) . '"';
        }
        echo '>';

        if ($cached !== '') {
            echo wp_kses(
                self::link_html($cached),
                [
                    'a'    => [
                        'class'  => true,
                        'href'   => true,
                        'target' => true,
                        'rel'    => true,
                        'title'  => true,
                    ],
                    'span' => [
                        'class'       => true,
                        'aria-hidden' => true,
                    ],
                ]
            );
        } else {
            echo '<span class="payplus-slim-invoice__status">'
                . esc_html__('Invoice+ doc pending', 'payplus-payment-gateway-slim')
                . '</span>';
        }

        echo '</span>';
    }

    public static function render_single_order_button(WC_Order $order): void
    {
        if (!self::is_enabled() || !self::is_payplus_slim_order($order)) {
            return;
        }

        $cached = self::get_usable_cached_url($order);
        echo '<p class="payplus-slim-invoice-single">';
        echo '<button type="button" class="button payplus-slim-invoice-view" data-order-id="'
            . esc_attr((string) $order->get_id()) . '"';
        if ($cached !== '') {
            echo ' data-cached-url="' . esc_url($cached) . '"';
        }
        echo '>'
            . esc_html__('View Invoice+ doc', 'payplus-payment-gateway-slim')
            . '</button>';
        echo '<span class="payplus-slim-invoice-single__notice" aria-live="polite"></span>';
        echo '</p>';
    }

    public static function ajax_lookup(): void
    {
        if (!current_user_can('edit_shop_orders')) {
            wp_send_json_success([]);
        }

        check_ajax_referer('payplus_slim_invoice', 'nonce');

        if (!self::is_enabled()) {
            wp_send_json_success([]);
        }

        $raw_ids = isset($_POST['order_ids'])
            ? map_deep(wp_unslash($_POST['order_ids']), 'sanitize_text_field')
            : [];
        if (!is_array($raw_ids)) {
            $raw_ids = [$raw_ids];
        }

        $order_ids = [];
        foreach ($raw_ids as $id) {
            $id = absint($id);
            if ($id > 0) {
                $order_ids[] = $id;
            }
        }
        $order_ids = array_values(array_unique(array_slice($order_ids, 0, self::MAX_BATCH)));

        $results = [];
        foreach ($order_ids as $order_id) {
            try {
                $results[(string) $order_id] = self::lookup_order($order_id);
            } catch (Throwable $e) {
                $results[(string) $order_id] = ['found' => false];
            }
        }

        wp_send_json_success($results);
    }

    /**
     * @return array{found: bool, original_url?: string, copy_url?: string}
     */
    public static function lookup_order(int $order_id): array
    {
        $missing = ['found' => false];
        $order   = wc_get_order($order_id);
        if (!$order instanceof WC_Order || !self::is_payplus_slim_order($order)) {
            return $missing;
        }

        $cached = self::get_cached_original_url($order);
        if ($cached !== '' && self::cache_key_matches($order)) {
            $copy = (string) $order->get_meta(self::META_COPY_URL);
            $out  = [
                'found'        => true,
                'original_url' => $cached,
            ];
            if ($copy !== '') {
                $out['copy_url'] = $copy;
            }
            return $out;
        }

        if (self::get_transaction_uuid($order) === '') {
            return $missing;
        }

        $credentials = self::get_api_credentials();
        if ($credentials['api_key'] === '' || $credentials['secret_key'] === '') {
            return $missing;
        }

        $parsed = self::request_doc($credentials, $order);
        if ($parsed === null || $parsed['original_url'] === '') {
            return $missing;
        }

        $order->update_meta_data(self::META_ORIGINAL_URL, esc_url_raw($parsed['original_url']));
        $order->update_meta_data(self::META_LOOKUP_KEY, self::get_cache_key($order));
        if ($parsed['copy_url'] !== '') {
            $order->update_meta_data(self::META_COPY_URL, esc_url_raw($parsed['copy_url']));
        }
        $order->save();

        $out = [
            'found'        => true,
            'original_url' => $parsed['original_url'],
        ];
        if ($parsed['copy_url'] !== '') {
            $out['copy_url'] = $parsed['copy_url'];
        }

        return $out;
    }

    public static function get_lookup_id(WC_Order $order): string
    {
        $stored = (string) $order->get_meta(self::META_MORE_INFO);
        if ($stored !== '') {
            return $stored;
        }

        $payload = json_decode((string) $order->get_meta('_payplus_slim_payload'), true);
        if (is_array($payload) && !empty($payload['more_info'])) {
            return (string) $payload['more_info'];
        }

        return (string) $order->get_id();
    }

    public static function persist_lookup_id(WC_Order $order, string $more_info): void
    {
        if ($more_info === '') {
            return;
        }
        $order->update_meta_data(self::META_MORE_INFO, $more_info);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function persist_charge_context(WC_Order $order, array $payload): void
    {
        if (!empty($payload['more_info'])) {
            $order->update_meta_data(self::META_MORE_INFO, (string) $payload['more_info']);
        }
        if (!empty($payload['payment_page_uid'])) {
            $order->update_meta_data(self::META_PAYMENT_PAGE_UID, (string) $payload['payment_page_uid']);
        }
    }

    public static function get_transaction_uuid(WC_Order $order): string
    {
        $uid = trim((string) $order->get_meta('_payplus_slim_transaction_uid'));
        if ($uid !== '' && self::looks_like_uuid($uid)) {
            return $uid;
        }

        $txn_id = trim((string) $order->get_transaction_id());
        if ($txn_id !== '' && self::looks_like_uuid($txn_id)) {
            return $txn_id;
        }

        $response = json_decode((string) $order->get_meta('_payplus_slim_response'), true);
        if (is_array($response)) {
            $from_response = self::first_non_empty($response, [
                'transaction_uid',
                'transaction_uuid',
                'uid',
            ]);
            if ($from_response !== '' && self::looks_like_uuid($from_response)) {
                return $from_response;
            }
            if (isset($response['transaction']) && is_array($response['transaction'])) {
                $from_txn = self::first_non_empty($response['transaction'], ['uid', 'transaction_uid', 'transaction_uuid']);
                if ($from_txn !== '' && self::looks_like_uuid($from_txn)) {
                    return $from_txn;
                }
            }
        }

        return '';
    }

    public static function get_payment_page_uid(WC_Order $order): string
    {
        $stored = trim((string) $order->get_meta(self::META_PAYMENT_PAGE_UID));
        if ($stored !== '') {
            return $stored;
        }

        $payload = json_decode((string) $order->get_meta('_payplus_slim_payload'), true);
        if (is_array($payload) && !empty($payload['payment_page_uid'])) {
            return trim((string) $payload['payment_page_uid']);
        }

        $settings = self::get_settings();
        $sandbox  = ($settings['api_test_mode'] ?? 'no') === 'yes';

        return trim((string) ($sandbox ? ($settings['dev_payment_page_id'] ?? '') : ($settings['payment_page_id'] ?? '')));
    }

    public static function get_cached_original_url(WC_Order $order): string
    {
        return (string) $order->get_meta(self::META_ORIGINAL_URL);
    }

    public static function get_usable_cached_url(WC_Order $order): string
    {
        $cached = self::get_cached_original_url($order);
        if ($cached === '' || !self::cache_key_matches($order)) {
            return '';
        }

        return $cached;
    }

    private static function get_cache_key(WC_Order $order): string
    {
        $txn = self::get_transaction_uuid($order);

        return $txn !== '' ? 'txn:' . $txn : '';
    }

    private static function cache_key_matches(WC_Order $order): bool
    {
        $stored = (string) $order->get_meta(self::META_LOOKUP_KEY);

        return $stored !== '' && $stored === self::get_cache_key($order);
    }

    private static function looks_like_uuid(string $value): bool
    {
        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $value
        );
    }

    /**
     * @return array{api_key: string, secret_key: string, api_url: string}
     */
    private static function get_api_credentials(): array
    {
        $settings = self::get_settings();
        $sandbox  = ($settings['api_test_mode'] ?? 'no') === 'yes';

        return [
            'api_key'    => trim((string) ($sandbox ? ($settings['dev_api_key'] ?? '') : ($settings['api_key'] ?? ''))),
            'secret_key' => trim((string) ($sandbox ? ($settings['dev_secret_key'] ?? '') : ($settings['secret_key'] ?? ''))),
            'api_url'    => $sandbox ? PAYPLUS_SLIM_API_URL_DEV : PAYPLUS_SLIM_API_URL_PRODUCTION,
        ];
    }

    /**
     * @param array{api_key: string, secret_key: string, api_url: string} $credentials
     * @return array{original_url: string, copy_url: string}|null
     */
    private static function request_doc(array $credentials, WC_Order $order): ?array
    {
        $query = self::build_list_query($order);
        if ($query === []) {
            return null;
        }

        $url = $credentials['api_url'] . 'books/docs/list?' . http_build_query(
            $query,
            '',
            '&',
            PHP_QUERY_RFC3986
        );

        $response = wp_remote_get(
            $url,
            [
                'timeout' => 15,
                'headers' => [
                    'accept'     => 'application/json',
                    'api-key'    => $credentials['api_key'],
                    'secret-key' => $credentials['secret_key'],
                ],
            ]
        );

        if (is_wp_error($response)) {
            return null;
        }

        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($decoded)) {
            return null;
        }

        $doc = self::pick_matching_doc($decoded, self::get_transaction_uuid($order));
        if (!is_array($doc)) {
            return null;
        }

        $original = self::first_non_empty($doc, [
            'original_doc',
            'original_doc_download',
            'originalDocAddress',
            'original_doc_url',
            'original_url',
            'doc_original_url',
            'doc_url',
            'url',
        ]);
        $copy     = self::first_non_empty($doc, [
            'true_copy_doc',
            'true_copy_doc_download',
            'copyDocAddress',
            'copy_doc_url',
            'copy_url',
            'copy_doc',
            'doc_copy_url',
        ]);

        if ($original === '') {
            return null;
        }

        return [
            'original_url' => $original,
            'copy_url'     => $copy,
        ];
    }

    /**
     * @return array<string, scalar>
     */
    private static function build_list_query(WC_Order $order): array
    {
        $txn = self::get_transaction_uuid($order);
        if ($txn === '') {
            return [];
        }

        return [
            'take'              => 1,
            'transaction_uuid'  => $txn,
        ];
    }

    /**
     * @param array<string, mixed>|list<mixed> $body
     */
    private static function pick_matching_doc(array $body, string $transaction_uuid): ?array
    {
        if ($transaction_uuid === '') {
            return null;
        }

        $docs = self::extract_docs($body);
        if ($docs === []) {
            $single = self::extract_first_doc($body);
            $docs   = $single !== null ? [$single] : [];
        }
        if ($docs === []) {
            return null;
        }

        foreach ($docs as $doc) {
            if (self::doc_has_value($doc, $transaction_uuid, [
                'transaction_uuid',
                'transaction_uid',
                'transactionUID',
                'uid',
            ])) {
                return $doc;
            }
        }

        return $docs[0];
    }

    /**
     * @param array<string, mixed>|list<mixed> $body
     * @return list<array<string, mixed>>
     */
    private static function extract_docs(array $body): array
    {
        $candidates = [
            ['details', 'items'],
            ['data', 'details', 'items'],
            ['docs'],
            ['documents'],
            ['items'],
            ['results', 'docs'],
            ['results', 'documents'],
            ['results', 'items'],
            ['data', 'docs'],
            ['data', 'documents'],
            ['data', 'items'],
        ];

        foreach ($candidates as $path) {
            $value = self::path_value($body, $path);
            $docs  = self::as_doc_list($value);
            if ($docs !== []) {
                return $docs;
            }
        }

        if (self::is_list($body)) {
            return self::as_doc_list($body);
        }

        if (isset($body['results']) && self::is_list($body['results'])) {
            return self::as_doc_list($body['results']);
        }

        if (isset($body['data']) && self::is_list($body['data'])) {
            return self::as_doc_list($body['data']);
        }

        return [];
    }

    /**
     * @param mixed $value
     * @return list<array<string, mixed>>
     */
    private static function as_doc_list($value): array
    {
        if (!is_array($value) || $value === []) {
            return [];
        }

        if (!self::is_list($value)) {
            return self::looks_like_doc($value) ? [$value] : [];
        }

        $docs = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                $docs[] = $item;
            }
        }

        return $docs;
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $keys
     */
    private static function doc_has_value(array $doc, string $expected, array $keys): bool
    {
        $expected = strtolower($expected);
        if (strtolower(self::first_non_empty($doc, $keys)) === $expected) {
            return true;
        }

        if (isset($doc['transaction']) && is_array($doc['transaction'])) {
            return strtolower(self::first_non_empty($doc['transaction'], $keys)) === $expected;
        }

        return false;
    }

    /**
     * @param array<string, mixed>|list<mixed> $body
     * @return array<string, mixed>|null
     */
    private static function extract_first_doc(array $body): ?array
    {
        $candidates = [
            ['details', 'items'],
            ['data', 'details', 'items'],
            ['docs'],
            ['documents'],
            ['items'],
            ['results', 'docs'],
            ['results', 'documents'],
            ['results', 'items'],
            ['data', 'docs'],
            ['data', 'documents'],
            ['data', 'items'],
        ];

        foreach ($candidates as $path) {
            $value = self::path_value($body, $path);
            $doc   = self::first_array_item($value);
            if ($doc !== null) {
                return $doc;
            }
        }

        if (self::is_list($body)) {
            $doc = self::first_array_item($body);
            if ($doc !== null) {
                return $doc;
            }
        }

        if (isset($body['results']) && self::is_list($body['results'])) {
            $doc = self::first_array_item($body['results']);
            if ($doc !== null) {
                return $doc;
            }
        }

        if (isset($body['data']) && self::is_list($body['data'])) {
            $doc = self::first_array_item($body['data']);
            if ($doc !== null) {
                return $doc;
            }
        }

        if (isset($body['doc']) && is_array($body['doc']) && !self::is_list($body['doc'])) {
            return $body['doc'];
        }

        if (self::looks_like_doc($body)) {
            return $body;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $source
     * @param list<string>         $path
     * @return mixed
     */
    private static function path_value(array $source, array $path)
    {
        $current = $source;
        foreach ($path as $key) {
            if (!is_array($current) || !array_key_exists($key, $current)) {
                return null;
            }
            $current = $current[$key];
        }

        return $current;
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>|null
     */
    private static function first_array_item($value): ?array
    {
        if (!is_array($value) || $value === []) {
            return null;
        }

        if (!self::is_list($value)) {
            return self::looks_like_doc($value) ? $value : null;
        }

        foreach ($value as $item) {
            if (is_array($item)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $keys
     */
    private static function first_non_empty(array $doc, array $keys): string
    {
        foreach ($keys as $key) {
            if (empty($doc[$key]) || !is_scalar($doc[$key])) {
                continue;
            }
            $value = trim((string) $doc[$key]);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param array<mixed> $value
     */
    private static function is_list(array $value): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($value);
        }

        $i = 0;
        foreach ($value as $key => $_) {
            if ($key !== $i) {
                return false;
            }
            $i++;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function looks_like_doc(array $value): bool
    {
        $keys = [
            'original_doc',
            'original_doc_download',
            'originalDocAddress',
            'original_doc_url',
            'original_url',
            'doc_url',
            'url',
            'true_copy_doc',
        ];
        foreach ($keys as $key) {
            if (!empty($value[$key])) {
                return true;
            }
        }

        return false;
    }

    private static function is_payplus_slim_order(WC_Order $order): bool
    {
        $method = (string) $order->get_payment_method();
        if (strpos($method, 'payplus-slim') === 0) {
            return true;
        }

        return $order->get_meta('_payplus_slim_page_request_uid') !== ''
            || $order->get_meta('_payplus_slim_payload') !== ''
            || $order->get_meta(self::META_MORE_INFO) !== '';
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

    private static function link_html(string $url): string
    {
        return '<a class="payplus-slim-invoice__link" href="' . esc_url($url)
            . '" target="_blank" rel="noopener noreferrer" title="'
            . esc_attr__('View Invoice+ receipt', 'payplus-payment-gateway-slim')
            . '"><span class="dashicons dashicons-media-document" aria-hidden="true"></span>'
            . '<span class="screen-reader-text">'
            . esc_html__('View Invoice+ receipt', 'payplus-payment-gateway-slim')
            . '</span></a>';
    }
}
