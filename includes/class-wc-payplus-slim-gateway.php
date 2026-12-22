<?php
defined('ABSPATH') || exit;

class WC_PayPlus_Slim_Gateway extends WC_Payment_Gateway
{
    /**
     * Fields PayPlus adds to the customer return URL; read only for logging and
     * to pick the order. Payment status always comes from the IPN.
     */
    private const RETURN_FIELDS = [
        'more_info',
        'success_order_id',
        'status_code',
        'transaction_uid',
        'page_request_uid',
        'type',
        'number',
        'four_digits',
        'brand_name',
        'amount',
        'approval_num',
        'voucher_num',
        'status',
        'description',
        'error_code',
        'error_description',
        'results_description',
    ];

    private bool $is_sandbox;
    private string $api_key;
    private string $secret_key;
    private string $payment_page_uid;
    private int $charge_method;
    private string $api_url;
    private string $successful_status;
    private string $failure_status;
    private bool $fire_payment_complete;
    private bool $logging_enabled;
    private string $display_mode;
    private int $iframe_height;
    private int $max_installments;
    private string $paying_vat;
    private bool $fallback_vat_enabled;
    private float $fallback_vat_percentage;
    private bool $hide_other_charge_methods;
    private bool $auto_load_apple_pay_script;
    private bool $google_pay_button_enabled;
    private bool $google_pay_in_list_enabled;
    private bool $google_pay_floating_button_enabled;
    private bool $apple_pay_button_enabled;
    private bool $apple_pay_in_list_enabled;
    private bool $apple_pay_floating_button_enabled;
    private bool $show_hosted_amount;
    private bool $show_powered_by;
    private ?int $log_order_context = null;
    /** Whether an admin settings section card is currently open. */
    private bool $settings_section_open = false;

    public function __construct()
    {
        $this->configure_gateway_identity();
        $this->has_fields = false;
        $this->supports           = ['products', 'refunds'];

        $this->init_form_fields();
        $this->init_settings();

        $this->enabled          = $this->get_gateway_enabled();
        $this->title            = $this->get_checkout_title();
        $this->description      = $this->get_checkout_description();
        $this->is_sandbox       = $this->get_option('api_test_mode') === 'yes';
        $this->api_key          = $this->is_sandbox ? $this->get_option('dev_api_key') : $this->get_option('api_key');
        $this->secret_key       = $this->is_sandbox ? $this->get_option('dev_secret_key') : $this->get_option('secret_key');
        $this->payment_page_uid = $this->is_sandbox ? $this->get_option('dev_payment_page_id') : $this->get_option('payment_page_id');
        $this->charge_method     = (int) $this->get_option('transaction_type', '1');
        if ($this->is_primary_gateway()) {
            $this->maybe_migrate_status_settings();
        }
        $this->successful_status = $this->normalize_order_status_setting($this->get_option('successful_order_status', 'processing'));
        $this->failure_status    = $this->normalize_order_status_setting($this->get_option('failure_order_status', 'default-woo'));
        $this->fire_payment_complete = $this->get_option('fire_completed', 'yes') === 'yes';
        $this->logging_enabled   = $this->get_option('logging') === 'yes';
        $this->display_mode     = $this->get_configured_display_mode();
        $this->iframe_height    = (int) $this->get_option('iframe_height', 600);
        $this->max_installments = (int) $this->get_option('max_installments', 1);
        $this->paying_vat       = $this->get_option('paying_vat', 'yes');
        $this->fallback_vat_enabled = $this->get_option('fallback_vat_enabled', 'yes') === 'yes';
        $this->fallback_vat_percentage = max(0.0, (float) $this->get_option('fallback_vat_percentage', '18'));
        $hide_other_methods     = $this->get_option('hide_other_charge_methods', 'yes');
        $this->hide_other_charge_methods = in_array($hide_other_methods, ['yes', '1'], true);
        $this->auto_load_apple_pay_script = $this->get_option('auto_load_apple_pay_script', 'yes') === 'yes';
        $this->google_pay_button_enabled = $this->get_option('enable_google_pay_button', 'no') === 'yes';
        $this->google_pay_in_list_enabled = $this->get_option('show_google_pay_in_payment_list', 'no') === 'yes';
        $this->google_pay_floating_button_enabled = $this->get_option('enable_google_pay_floating_button', 'yes') === 'yes';
        $this->apple_pay_button_enabled = $this->get_option('enable_apple_pay_button', 'no') === 'yes';
        $this->apple_pay_in_list_enabled = $this->get_option('show_apple_pay_in_payment_list', 'no') === 'yes';
        $this->apple_pay_floating_button_enabled = $this->get_option('enable_apple_pay_floating_button', 'yes') === 'yes';
        $this->show_hosted_amount = $this->get_option('show_hosted_amount', 'yes') === 'yes';
        $this->show_powered_by = $this->get_option('show_powered_by', 'no') === 'yes';

        if ($this->display_mode === 'embedded') {
            $this->has_fields = true;
        }

        $this->api_url = $this->is_sandbox ? PAYPLUS_SLIM_API_URL_DEV : PAYPLUS_SLIM_API_URL_PRODUCTION;

        add_action('woocommerce_receipt_' . $this->id, [$this, 'receipt_page']);

        if ($this->is_primary_gateway()) {
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
            add_action('woocommerce_api_payplus_slim_gateway', [$this, 'handle_return']);
            add_action('woocommerce_api_payplus_slim_callback', [$this, 'handle_callback']);

            // Render the hosted-fields markup ONCE, outside the payment box that WC
            // replaces via AJAX on every checkout update (address/shipping/coupon
            // changes). JS relocates it into place instead of recreating it, so the
            // mounted PayPlus iframes are never destroyed. See render_hosted_fields_store().
            // Hooked on both the main checkout page and the pay-for-order page.
            add_action('woocommerce_before_checkout_form', [$this, 'render_hosted_fields_store']);
            add_action('woocommerce_pay_order_before_payment', [$this, 'render_hosted_fields_store']);
        }
    }

    /**
     * WooCommerce storefront AJAX URL template (%%endpoint%% → wc-ajax action).
     */
    public static function get_wc_ajax_url(string $endpoint = '%%endpoint%%'): string
    {
        if (!class_exists('WC_AJAX')) {
            return admin_url('admin-ajax.php');
        }

        return WC_AJAX::get_endpoint($endpoint);
    }

    /**
     * Hide the method when API credentials for the active environment are incomplete.
     */
    public function is_available(): bool
    {
        if (!parent::is_available()) {
            return false;
        }

        return $this->api_key !== ''
            && $this->secret_key !== ''
            && $this->payment_page_uid !== '';
    }

    protected function configure_gateway_identity(): void
    {
        $this->id                 = 'payplus-slim';
        $this->icon               = PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/PayPlusLogo.svg';
        $this->method_title       = __('PayPlus Slim', 'payplus-payment-gateway-slim');
        $this->method_description = __('Slim PayPlus gateway — redirect, iframe, popup, or PayPlus Embedded.', 'payplus-payment-gateway-slim');
    }

    /**
     * Settings screen — centered layout with white cards per title section (WC-inspired).
     */
    public function admin_options(): void
    {
        $logo_url                    = PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/PayPlusLogo.svg';
        $this->settings_section_open = false;
        ?>
        <div class="payplus-slim-settings-layout">
            <aside class="payplus-slim-settings-toolbar" aria-label="<?php echo esc_attr__('PayPlus Slim settings controls', 'payplus-payment-gateway-slim'); ?>"></aside>
            <div class="payplus-slim-settings">
            <header class="payplus-slim-settings-hero">
                <h2 class="payplus-slim-settings-title">
                    <img
                        class="payplus-slim-settings-logo"
                        src="<?php echo esc_url($logo_url); ?>"
                        alt="<?php echo esc_attr__('PayPlus', 'payplus-payment-gateway-slim'); ?>"
                    />
                    <span class="payplus-slim-settings-title-text">
                        <?php echo esc_html($this->get_method_title()); ?>
                        <span class="payplus-slim-settings-version">
                            <?php
                            /* translators: %s: plugin version */
                            echo esc_html(sprintf('(%s)', PAYPLUS_SLIM_VERSION));
                            ?>
                        </span>
                    </span>
                </h2>
                <div class="payplus-slim-settings-hero__desc">
                    <?php echo wp_kses_post(wpautop($this->get_method_description())); ?>
                    <p class="payplus-slim-settings-hero__link">
                        <?php
                        echo wp_kses(
                            __('For more information about PayPlus visit <a href="https://www.payplus.co.il/wordpress" target="_blank" rel="noopener noreferrer">www.payplus.co.il/wordpress</a>', 'payplus-payment-gateway-slim'),
                            [
                                'a' => [
                                    'href'   => [],
                                    'target' => [],
                                    'rel'    => [],
                                ],
                            ]
                        );
                        ?>
                    </p>
                </div>
            </header>

            <div class="payplus-slim-settings-sections">
                <table class="form-table">
                    <?php $this->generate_settings_html(); ?>
                </table>
                <?php
                if ($this->settings_section_open) {
                    echo '</div></div>';
                    $this->settings_section_open = false;
                }
                ?>
            </div>
            </div><!-- .payplus-slim-settings -->
        </div><!-- .payplus-slim-settings-layout -->
        <?php
    }

    /**
     * Append the default checked/unchecked state to checkbox labels.
     *
     * @param string $key  Field key.
     * @param array  $data Field data.
     */
    public function generate_checkbox_html($key, $data): string
    {
        $data = wp_parse_args(
            $data,
            [
                'label'   => '',
                'default' => 'no',
            ]
        );

        $label = (string) $data['label'];
        if ($label !== '' && strpos($label, '(Default -') === false) {
            $suffix = ($data['default'] === 'yes')
                ? __('(Default - Checked)', 'payplus-payment-gateway-slim')
                : __('(Default - Unchecked)', 'payplus-payment-gateway-slim');
            $data['label'] = $label . ' ' . $suffix;
        }

        return parent::generate_checkbox_html($key, $data);
    }

    /**
     * Wrap each type=title group in a white settings card (keeps fields inside #mainform).
     *
     * @param string $key  Field key.
     * @param array  $data Field data.
     */
    public function generate_title_html($key, $data): string
    {
        $field_key = $this->get_field_key($key);
        $data      = wp_parse_args(
            $data,
            [
                'title'       => '',
                'class'       => '',
                'description' => '',
            ]
        );

        $core_sections = ['general_section', 'display_section', 'api_section'];
        $scope_class   = in_array($key, $core_sections, true)
            ? 'payplus-slim-settings-section--core'
            : 'payplus-slim-settings-section--advanced';
        $section_class = trim(
            'payplus-slim-settings-section ' . $scope_class . ' ' . (string) $data['class']
        );

        ob_start();
        ?>
            </table>
            <?php if ($this->settings_section_open) : ?>
                </div><!-- .payplus-slim-settings-section__controls -->
                </div><!-- .payplus-slim-settings-section -->
            <?php endif; ?>
            <div class="<?php echo esc_attr($section_class); ?>" data-payplus-section="<?php echo esc_attr($key); ?>">
                <div class="payplus-slim-settings-section__details">
                    <h3 class="wc-settings-sub-title" id="<?php echo esc_attr($field_key); ?>">
                        <?php echo wp_kses_post($data['title']); ?>
                    </h3>
                    <?php if (!empty($data['description'])) : ?>
                        <div class="payplus-slim-settings-section__description">
                            <?php echo wp_kses_post($data['description']); ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="payplus-slim-settings-section__controls">
                    <table class="form-table">
        <?php
        $this->settings_section_open = true;

        return (string) ob_get_clean();
    }

    protected function is_primary_gateway(): bool
    {
        return true;
    }

    protected function get_gateway_enabled(): string
    {
        return $this->get_option('enabled', 'no');
    }

    protected function get_checkout_title(): string
    {
        return $this->get_option('title');
    }

    protected function get_checkout_description(): string
    {
        return $this->get_option('description');
    }

    protected function get_configured_display_mode(): string
    {
        return $this->get_option('display_mode', 'redirect');
    }

    public function get_settings_url(): string
    {
        return admin_url('admin.php?page=wc-settings&tab=checkout&section=payplus-slim');
    }

    /**
     * Clear credentials verification when saved API keys change.
     */
    public function process_admin_options(): bool
    {
        $before = $this->get_credentials_fingerprint_from_saved();
        $saved  = parent::process_admin_options();
        $after  = $this->get_credentials_fingerprint_from_saved();

        if ($before !== $after) {
            $this->update_option('credentials_verified_hash', '');
        }

        return $saved;
    }

    /**
     * Custom settings row: Test / Verified credentials control.
     */
    public function generate_credentials_test_html(string $key, array $data): string
    {
        $field_key = $this->get_field_key($key);
        $data      = wp_parse_args($data, [
            'title'       => '',
            'description' => '',
        ]);

        $env       = $this->get_option('api_test_mode', 'no') === 'yes' ? 'sandbox' : 'production';
        $verified  = $this->are_saved_credentials_verified();
        $has_keys  = $this->saved_credentials_complete($env);

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr($field_key); ?>"><?php echo esc_html($data['title']); ?></label>
            </th>
            <td class="forminp">
                <fieldset>
                    <div
                        id="payplus-slim-credentials-test"
                        class="payplus-slim-credentials-test<?php echo $verified ? ' is-verified' : ''; ?>"
                        data-env="<?php echo esc_attr($env); ?>"
                        data-verified-env="<?php echo esc_attr($verified ? $env : ''); ?>"
                        data-verified-hash="<?php echo esc_attr((string) $this->get_option('credentials_verified_hash', '')); ?>"
                    >
                        <button
                            type="button"
                            class="button button-secondary payplus-slim-credentials-test-btn"
                            <?php disabled(!$has_keys && !$verified); ?>
                        >
                            <?php echo esc_html__('Test credentials', 'payplus-payment-gateway-slim'); ?>
                        </button>
                        <span class="payplus-slim-credentials-verified<?php echo $verified ? ' is-visible' : ''; ?>">
                            <?php echo esc_html__('Verified', 'payplus-payment-gateway-slim'); ?>
                        </span>
                        <button
                            type="button"
                            class="button-link payplus-slim-credentials-retest<?php echo $verified ? ' is-visible' : ''; ?>"
                        >
                            <?php echo esc_html__('Test again', 'payplus-payment-gateway-slim'); ?>
                        </button>
                        <span class="payplus-slim-credentials-test-status" aria-live="polite"></span>
                    </div>
                    <?php if (!empty($data['description'])) : ?>
                        <p class="description"><?php echo wp_kses_post($data['description']); ?></p>
                    <?php endif; ?>
                </fieldset>
            </td>
        </tr>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Do not persist the UI-only credentials_test field.
     *
     * @param mixed $value
     */
    public function validate_credentials_test_field(string $key, $value): string
    {
        return '';
    }

    /**
     * AJAX: generate a sample payment page link with the posted credentials.
     */
    public function ajax_test_credentials(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Permission denied.', 'payplus-payment-gateway-slim')], 403);
        }

        check_ajax_referer('payplus_slim_admin', 'nonce');

        $is_sandbox = isset($_POST['environment']) && sanitize_text_field(wp_unslash((string) $_POST['environment'])) === 'sandbox';
        $api_key    = isset($_POST['api_key']) ? trim(sanitize_text_field(wp_unslash((string) $_POST['api_key']))) : '';
        $secret_key = isset($_POST['secret_key']) ? trim(sanitize_text_field(wp_unslash((string) $_POST['secret_key']))) : '';
        $page_uid   = isset($_POST['payment_page_uid']) ? trim(sanitize_text_field(wp_unslash((string) $_POST['payment_page_uid']))) : '';
        $hide_other = isset($_POST['hide_other_charge_methods'])
            ? sanitize_text_field(wp_unslash((string) $_POST['hide_other_charge_methods']))
            : $this->get_option('hide_other_charge_methods', 'yes');
        $hide_other_methods = in_array($hide_other, ['yes', '1'], true);

        if ($api_key === '' || $secret_key === '' || $page_uid === '') {
            wp_send_json_error([
                'message' => __('API Key, Secret Key, and Payment Page UID are required.', 'payplus-payment-gateway-slim'),
            ], 400);
        }

        $settings_url = $this->get_settings_url();
        $lang         = explode('_', get_locale());
        $payload      = [
            'payment_page_uid'          => $page_uid,
            'charge_method'             => 1,
            'expiry_datetime'           => '15',
            'language_code'             => strtolower($lang[0] ?? 'en'),
            'currency_code'             => get_woocommerce_currency(),
            'amount'                    => 1,
            'more_info'                 => 'payplus-slim-settings-test',
            'more_info_4'               => 'payplus-slim-' . PAYPLUS_SLIM_VERSION,
            'refURL_success'            => $settings_url,
            'refURL_failure'            => $settings_url,
            'refURL_callback'           => add_query_arg('wc-api', 'payplus_slim_callback', home_url('/')),
            'customer'                  => [
                'customer_name' => 'PayPlus Slim Settings Test',
                'email'         => (string) get_option('admin_email'),
            ],
            'items'                     => [
                [
                    'name'     => 'Settings verification',
                    'quantity' => 1,
                    'price'    => 1,
                    'vat_type' => 2,
                ],
            ],
            'sendEmailApproval'         => false,
            'sendEmailFailure'          => false,
            'create_token'              => false,
            'hide_other_charge_methods' => $hide_other_methods,
            'charge_default'            => 'credit-card',
        ];

        $api_url  = $is_sandbox ? PAYPLUS_SLIM_API_URL_DEV : PAYPLUS_SLIM_API_URL_PRODUCTION;
        $response = $this->api_request_with_credentials(
            'PaymentPages/generateLink',
            $payload,
            $api_key,
            $secret_key,
            $api_url,
            'payplus-slim-payment'
        );

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 500);
        }

        $body = json_decode(wp_remote_retrieve_body($response), false);
        $link = $body->data->payment_page_link ?? '';
        $status = $body->results->status ?? '';

        if ($status !== 'success' || $link === '') {
            $message = $body->results->description ?? __('PayPlus rejected the credentials or payment page.', 'payplus-payment-gateway-slim');
            if (is_object($message) || is_array($message)) {
                $message = wp_json_encode($message);
            }
            wp_send_json_error(['message' => (string) $message], 400);
        }

        $hash = $this->build_credentials_fingerprint($api_key, $secret_key, $page_uid, $is_sandbox ? 'sandbox' : 'production');
        $this->update_option('credentials_verified_hash', $hash);

        wp_send_json_success([
            'payment_page_link' => esc_url_raw((string) $link),
            'verified_hash'     => $hash,
            'message'           => __('Credentials verified. Opening a sample payment page.', 'payplus-payment-gateway-slim'),
        ]);
    }

    private function saved_credentials_complete(string $env): bool
    {
        if ($env === 'sandbox') {
            return $this->get_option('dev_api_key', '') !== ''
                && $this->get_option('dev_secret_key', '') !== ''
                && $this->get_option('dev_payment_page_id', '') !== '';
        }

        return $this->get_option('api_key', '') !== ''
            && $this->get_option('secret_key', '') !== ''
            && $this->get_option('payment_page_id', '') !== '';
    }

    private function get_credentials_fingerprint_from_saved(): string
    {
        $env = $this->get_option('api_test_mode', 'no') === 'yes' ? 'sandbox' : 'production';
        if ($env === 'sandbox') {
            return $this->build_credentials_fingerprint(
                (string) $this->get_option('dev_api_key', ''),
                (string) $this->get_option('dev_secret_key', ''),
                (string) $this->get_option('dev_payment_page_id', ''),
                $env
            );
        }

        return $this->build_credentials_fingerprint(
            (string) $this->get_option('api_key', ''),
            (string) $this->get_option('secret_key', ''),
            (string) $this->get_option('payment_page_id', ''),
            $env
        );
    }

    private function are_saved_credentials_verified(): bool
    {
        $stored = (string) $this->get_option('credentials_verified_hash', '');
        if ($stored === '') {
            return false;
        }

        return hash_equals($stored, $this->get_credentials_fingerprint_from_saved());
    }

    private function build_credentials_fingerprint(string $api_key, string $secret_key, string $page_uid, string $env): string
    {
        return hash('sha256', $env . '|' . $api_key . '|' . $secret_key . '|' . $page_uid);
    }

    /**
     * @param array|string $payload
     * @return array|WP_Error
     */
    private function api_request_with_credentials(
        string $endpoint,
        $payload,
        string $api_key,
        string $secret_key,
        string $api_url,
        string $log_source = 'payplus-slim'
    ) {
        $url  = $api_url . $endpoint;
        $body = is_array($payload) ? wp_json_encode($payload, JSON_UNESCAPED_UNICODE) : $payload;

        $args = [
            'body'        => $body,
            'timeout'     => 60,
            'httpversion' => '1.1',
            'blocking'    => true,
            'headers'     => [
                'Content-Type'     => 'application/json',
                'Authorization'    => wp_json_encode([
                    'api_key'    => $api_key,
                    'secret_key' => $secret_key,
                ]),
                'domain'           => home_url(),
                'X-creationsource' => 'WordPress PayPlus Slim',
                'X-versionpayplus' => PAYPLUS_SLIM_VERSION,
            ],
        ];

        $this->log_to_source($log_source, "→ POST {$endpoint} (credentials test)", 'info', null);
        $this->log_to_source($log_source, "  Payload: {$body}", 'info', null);

        $response = wp_remote_post($url, $args);

        if (is_wp_error($response)) {
            $this->log_to_source($log_source, '  Credentials test error: ' . $response->get_error_message(), 'error', null);
        } else {
            $this->log_to_source(
                $log_source,
                '  Credentials test response: ' . $this->sanitize_response_for_log(wp_remote_retrieve_body($response)),
                'info',
                null
            );
        }

        return $response;
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            'general_section' => [
                'title'       => __('General', 'payplus-payment-gateway-slim'),
                'type'        => 'title',
                'description' => __('Basic checkout display for the PayPlus Slim payment method.', 'payplus-payment-gateway-slim'),
            ],
            'enabled' => [
                'title'   => __('Enable/Disable', 'payplus-payment-gateway-slim'),
                'type'    => 'checkbox',
                'label'   => __('Enable PayPlus Slim Gateway', 'payplus-payment-gateway-slim'),
                'default' => 'no',
            ],
            'title' => [
                'title'       => __('Title', 'payplus-payment-gateway-slim'),
                'type'        => 'text',
                'description' => __('Title shown at checkout.', 'payplus-payment-gateway-slim'),
                'default'     => __('Pay with Credit Card (PayPlus)', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
            ],
            'description' => [
                'title'   => __('Description', 'payplus-payment-gateway-slim'),
                'type'    => 'textarea',
                'default' => __('Pay securely via PayPlus.', 'payplus-payment-gateway-slim'),
            ],

            'display_section' => [
                'title'       => __('Display Mode', 'payplus-payment-gateway-slim'),
                'type'        => 'title',
                'description' => __('Choose how customers see the PayPlus payment experience at checkout.', 'payplus-payment-gateway-slim'),
            ],
            'display_mode' => [
                'title'       => __('Display Mode', 'payplus-payment-gateway-slim'),
                'type'        => 'select',
                'description' => __('How the payment page is presented to the customer.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'options'     => [
                    'redirect'       => __('Redirect to PayPlus', 'payplus-payment-gateway-slim'),
                    'inline_iframe'  => __('Payment page iFrame — same checkout page', 'payplus-payment-gateway-slim'),
                    'iframe_page'    => __('Payment page iFrame — next page', 'payplus-payment-gateway-slim'),
                    'popup_iframe'   => __('Payment page popup iFrame', 'payplus-payment-gateway-slim'),
                    'embedded'       => __('PayPlus Embedded', 'payplus-payment-gateway-slim'),
                ],
                'default' => 'redirect',
                'class'   => 'payplus-slim-display-mode',
            ],
            'iframe_height' => [
                'title'       => __('iFrame Height (px)', 'payplus-payment-gateway-slim'),
                'type'        => 'number',
                'description' => __('Height of payment-page iframes in pixels.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 600,
                'custom_attributes' => ['min' => '300', 'max' => '1200', 'step' => '50'],
                'class'       => 'payplus-slim-field-iframe',
            ],
            'hide_other_charge_methods' => [
                'title'       => __('Hide Other Payment Methods On Payment Page', 'payplus-payment-gateway-slim'),
                'type'        => 'select',
                'description' => __('Choose No to show every payment method enabled on the selected PayPlus payment page. This does not affect PayPlus Embedded.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'options'     => [
                    'no'  => __('No — show all available payment methods', 'payplus-payment-gateway-slim'),
                    'yes' => __('Yes — show only credit card', 'payplus-payment-gateway-slim'),
                ],
                'default' => 'yes',
                'class'   => 'payplus-slim-field-payment-page',
            ],

            'api_section' => [
                'title'       => __('API Credentials', 'payplus-payment-gateway-slim'),
                'type'        => 'title',
                'description' => __('Production and sandbox credentials from your PayPlus account.', 'payplus-payment-gateway-slim'),
            ],
            'api_test_mode' => [
                'title'   => __('Environment', 'payplus-payment-gateway-slim'),
                'type'    => 'select',
                'options' => [
                    'no'  => __('Production', 'payplus-payment-gateway-slim'),
                    'yes' => __('Sandbox / Development', 'payplus-payment-gateway-slim'),
                ],
                'default'     => 'no',
                'description' => __('Use sandbox credentials for testing.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
            ],
            'api_key' => [
                'title'       => __('API Key', 'payplus-payment-gateway-slim'),
                'type'        => 'text',
                'description' => __('Production API Key from your PayPlus account.', 'payplus-payment-gateway-slim'),
                'default'     => '',
                'desc_tip'    => true,
                'class'       => 'payplus-slim-field-production',
            ],
            'secret_key' => [
                'title'       => __('Secret Key', 'payplus-payment-gateway-slim'),
                'type'        => 'password',
                'description' => __('Production Secret Key from your PayPlus account.', 'payplus-payment-gateway-slim'),
                'default'     => '',
                'desc_tip'    => true,
                'class'       => 'payplus-slim-field-production',
            ],
            'payment_page_id' => [
                'title'       => __('Payment Page UID', 'payplus-payment-gateway-slim'),
                'type'        => 'text',
                'description' => __('Payment Page UID from your PayPlus account.', 'payplus-payment-gateway-slim'),
                'default'     => '',
                'desc_tip'    => true,
                'class'       => 'payplus-slim-field-production',
            ],
            'dev_api_key' => [
                'title'       => __('Dev API Key', 'payplus-payment-gateway-slim'),
                'type'        => 'text',
                'description' => __('Sandbox API Key from your PayPlus account.', 'payplus-payment-gateway-slim'),
                'default'     => '',
                'desc_tip'    => true,
                'class'       => 'payplus-slim-field-sandbox',
            ],
            'dev_secret_key' => [
                'title'       => __('Dev Secret Key', 'payplus-payment-gateway-slim'),
                'type'        => 'password',
                'description' => __('Sandbox Secret Key from your PayPlus account.', 'payplus-payment-gateway-slim'),
                'default'     => '',
                'desc_tip'    => true,
                'class'       => 'payplus-slim-field-sandbox',
            ],
            'dev_payment_page_id' => [
                'title'       => __('Dev Payment Page UID', 'payplus-payment-gateway-slim'),
                'type'        => 'text',
                'description' => __('Sandbox Payment Page UID from your PayPlus account.', 'payplus-payment-gateway-slim'),
                'default'     => '',
                'desc_tip'    => true,
                'class'       => 'payplus-slim-field-sandbox',
            ],
            'credentials_test' => [
                'title'       => __('Verify credentials', 'payplus-payment-gateway-slim'),
                'type'        => 'credentials_test',
                'description' => __('When API Key, Secret Key, and Payment Page UID are filled for the selected environment, open a sample PayPlus payment page to confirm the keys work. No WooCommerce order is created.', 'payplus-payment-gateway-slim'),
            ],

            'embedded_section' => [
                'title'       => __('PayPlus Embedded', 'payplus-payment-gateway-slim'),
                'type'        => 'title',
                'class'       => 'payplus-slim-settings-section--embedded',
                'description' => esc_html__('Settings for the PayPlus Embedded checkout form. Shown only when Display Mode is PayPlus Embedded.', 'payplus-payment-gateway-slim'),
            ],
            'show_hosted_amount' => [
                'title'       => __('Show Amount in Embedded Form', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Display the current order total inside the PayPlus Embedded form', 'payplus-payment-gateway-slim'),
                'description' => __('Shows a live amount indicator on the PayPlus Embedded form. The amount updates automatically when the cart changes.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'yes',
                'class'       => 'payplus-slim-field-embedded',
            ],
            'show_powered_by' => [
                'title'       => __('Show PayPlus credit on checkout', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Display a “Powered by PayPlus” credit on the Embedded checkout form', 'payplus-payment-gateway-slim'),
                'description' => __('Off by default. Payment pages hosted by PayPlus may still show PayPlus branding on their own site.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'no',
                'class'       => 'payplus-slim-field-embedded',
            ],
            'max_installments' => [
                'title'       => __('Max Installments', 'payplus-payment-gateway-slim'),
                'type'        => 'number',
                'description' => __('Maximum installments for PayPlus Embedded. Set to 1 to hide the dropdown.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 1,
                'custom_attributes' => ['min' => '1', 'max' => '36', 'step' => '1'],
                'class'       => 'payplus-slim-field-embedded',
            ],
            'wallets_section' => [
                'title'       => __('Google Pay & Apple Pay', 'payplus-payment-gateway-slim'),
                'type'        => 'title',
                'description' => __('Separate checkout options and payment-page wallet helpers (not the buttons inside PayPlus Embedded).', 'payplus-payment-gateway-slim'),
            ],
            'enable_google_pay_button' => [
                'title'       => __('Google Pay', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Enable Google Pay on checkout', 'payplus-payment-gateway-slim'),
                'description' => __('Uses the same PayPlus credentials and payment page while opening Google Pay as the only available charge method.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'no',
            ],
            'show_google_pay_in_payment_list' => [
                'title'       => __('Google Pay in Payment List', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Show Google Pay in the checkout payment methods list', 'payplus-payment-gateway-slim'),
                'description' => __('When disabled, Google Pay stays available only through the floating button (if that option is enabled).', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'no',
                'class'       => 'payplus-slim-field-google-pay',
            ],
            'enable_google_pay_floating_button' => [
                'title'       => __('Floating Google Pay Button', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Show the fixed Google Pay shortcut on checkout', 'payplus-payment-gateway-slim'),
                'description' => __('Displays a fixed Google Pay button near the top side of the checkout viewport. When Google Pay is hidden from the payment list, this is the only checkout entry point.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'yes',
                'class'       => 'payplus-slim-field-google-pay',
            ],
            'enable_apple_pay_button' => [
                'title'       => __('Apple Pay', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Enable Apple Pay on checkout', 'payplus-payment-gateway-slim'),
                'description' => __('Uses the same PayPlus credentials and payment page while opening Apple Pay as the only available charge method.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'no',
            ],
            'show_apple_pay_in_payment_list' => [
                'title'       => __('Apple Pay in Payment List', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Show Apple Pay in the checkout payment methods list', 'payplus-payment-gateway-slim'),
                'description' => __('When disabled, Apple Pay stays available only through the floating button (if that option is enabled).', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'no',
                'class'       => 'payplus-slim-field-apple-pay',
            ],
            'enable_apple_pay_floating_button' => [
                'title'       => __('Floating Apple Pay Button', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Show the fixed Apple Pay shortcut on checkout', 'payplus-payment-gateway-slim'),
                'description' => __('Displays a fixed Apple Pay button near the top side of the checkout viewport. When Apple Pay is hidden from the payment list, this is the only checkout entry point.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'yes',
                'class'       => 'payplus-slim-field-apple-pay',
            ],
            'auto_load_apple_pay_script' => [
                'title'       => __('Automatically Load Apple Pay Payment Page Script', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Enable Apple Pay inside PayPlus payment-page iframes', 'payplus-payment-gateway-slim'),
                'description' => __('Loads PayPlus’s required Apple Pay bridge for popup, same-page, and next-page iframe modes in both Classic and Blocks checkout.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'yes',
                'class'       => 'payplus-slim-field-iframe',
            ],

            'orders_section' => [
                'title'       => __('Orders & Transactions', 'payplus-payment-gateway-slim'),
                'type'        => 'title',
                'description' => __('How successful payments and VAT data are handled.', 'payplus-payment-gateway-slim'),
            ],
            'transaction_type' => [
                'title'       => __('Transaction Type', 'payplus-payment-gateway-slim'),
                'type'        => 'select',
                'description' => __('Charge captures immediately; Payment Completed and Successful Order Status apply. Authorization (J5) reserves funds and sets the order to On Hold without payment_complete(). Capture from WooCommerce is not available in Slim — complete capture in the PayPlus dashboard if needed.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'class'       => 'payplus-slim-field-transaction-type',
                'options'     => [
                    '1' => __('Charge', 'payplus-payment-gateway-slim'),
                    '2' => __('Authorization', 'payplus-payment-gateway-slim'),
                ],
                'default' => '1',
            ],
            'enable_invoice_plus' => [
                'title'       => __('Invoice+ receipts', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Show Invoice+ document links on WooCommerce orders', 'payplus-payment-gateway-slim'),
                'description' => __('Looks up Invoice+ / Books documents only by the PayPlus transaction UUID stored on the order. Orders without a transaction UUID stay as Invoice+ doc pending.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'no',
            ],
            'successful_order_status' => [
                'title'       => __('Successful Order Status', 'payplus-payment-gateway-slim'),
                'type'        => 'select',
                'description' => __('Status set after a successful charge (after Payment Completed, when enabled). Default Woo keeps the status WooCommerce sets. Authorization (J5) orders are always set to On Hold.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'options'     => $this->get_order_status_setting_options(),
                'default'     => 'processing',
            ],
            'fire_completed' => [
                'title'       => __('Payment Completed', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Fire Payment Completed On Successful Charge', 'payplus-payment-gateway-slim'),
                'description' => __('Runs WooCommerce payment_complete() once for every successful charge (paid date, stock, emails, and the woocommerce_payment_complete hook used by other plugins). Works with any Successful Order Status.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'yes',
            ],
            'failure_order_status' => [
                'title'       => __('Failure Order Status', 'payplus-payment-gateway-slim'),
                'type'        => 'select',
                'description' => __('Status set when PayPlus reports a declined or failed transaction for the order. Default Woo leaves the order unchanged so the customer can try again.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'options'     => $this->get_order_status_setting_options(),
                'default'     => 'default-woo',
            ],
            'paying_vat' => [
                'title'       => __('Pass VAT Data', 'payplus-payment-gateway-slim'),
                'type'        => 'select',
                'description' => __('Sent on the payment-page payload only — PayPlus remote invoicing uses this (Slim does not create invoices). Pass: follow WooCommerce tax when enabled. Israel only: IL billing country. When WC tax is off, optional fallback rate below.', 'payplus-payment-gateway-slim')
                    . ' <span class="payplus-slim-vat-no-pass-note">'
                    . esc_html__('Do not pass: sends no VAT to PayPlus (paying_vat false, exempt lines).', 'payplus-payment-gateway-slim')
                    . '</span>',
                'desc_tip'    => false,
                'class'       => 'payplus-slim-field-paying-vat',
                'options'     => [
                    'yes'     => __('Pass', 'payplus-payment-gateway-slim'),
                    'no'      => __('Do not pass — no VAT sent', 'payplus-payment-gateway-slim'),
                    'il_only' => __('Pass only if customer is from Israel', 'payplus-payment-gateway-slim'),
                ],
                'default' => 'yes',
            ],
            'fallback_vat_enabled' => [
                'title'       => __('Fallback VAT (WooCommerce tax off)', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Tell PayPlus to apply VAT when WooCommerce taxes are disabled', 'payplus-payment-gateway-slim'),
                'description' => __('Adds paying_vat and vat_percentage to the payment-page payload so PayPlus can invoice remotely. Does not change WooCommerce totals (line prices stay as charged, vat_type included). Uncheck to send no VAT when WC tax is off. Do not pass always skips VAT.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'class'       => 'payplus-slim-field-fallback-vat',
                'default'     => 'yes',
            ],
            'fallback_vat_percentage' => [
                'title'             => __('Fallback VAT percentage', 'payplus-payment-gateway-slim'),
                'type'              => 'number',
                'description'       => __('Sent as vat_percentage on the payment-page payload when fallback VAT is used (default 18). Further invoice behavior is configured in PayPlus.', 'payplus-payment-gateway-slim'),
                'desc_tip'          => true,
                'class'             => 'payplus-slim-field-fallback-vat-pct',
                'default'           => '18',
                'custom_attributes' => [
                    'min'  => '0',
                    'max'  => '100',
                    'step' => '0.01',
                ],
            ],

            'enable_dedicated_admin_menus' => [
                'title'       => __('Dedicated Admin Menus', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Show PayPlus Slim in the WooCommerce side menu', 'payplus-payment-gateway-slim'),
                'description' => __('Adds a WooCommerce → PayPlus Slim shortcut that opens these gateway settings.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'yes',
            ],

            'enable_admin_bar_link' => [
                'title'       => __('Admin Bar Link', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Show PayPlus Slim in the WordPress admin bar', 'payplus-payment-gateway-slim'),
                'description' => __('Adds a top admin-bar link that opens these gateway settings.', 'payplus-payment-gateway-slim'),
                'desc_tip'    => true,
                'default'     => 'no',
            ],

            'logging_section' => [
                'title'       => __('Logging', 'payplus-payment-gateway-slim'),
                'type'        => 'title',
                'description' => __('Debug payment and callback traffic in WooCommerce status logs.', 'payplus-payment-gateway-slim'),
            ],
            'logging' => [
                'title'       => __('Enable Logging', 'payplus-payment-gateway-slim'),
                'type'        => 'checkbox',
                'label'       => __('Log PayPlus payment and callback activity to WooCommerce status logs', 'payplus-payment-gateway-slim'),
                'description' => __('Writes to payplus-slim-payment and payplus-slim-callback log sources in WooCommerce → Status → Logs.', 'payplus-payment-gateway-slim'),
                'default'     => 'yes',
            ],
        ];
    }

    /**
     * Enqueue frontend assets for payment-page iframe modes.
     */
    public function enqueue_checkout_scripts(bool $google_pay_available = false, bool $apple_pay_available = false): void
    {
        if (!is_checkout()) {
            return;
        }

        wp_enqueue_style(
            'payplus-slim-checkout',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/checkout.css',
            [],
            PAYPLUS_SLIM_VERSION
        );

        $payment_page_iframe_modes = ['popup_iframe', 'inline_iframe', 'iframe_page'];
        $google_payment_page_enabled = $this->google_pay_button_enabled && $google_pay_available;
        $apple_payment_page_enabled = $this->apple_pay_button_enabled && $apple_pay_available;
        $wallet_payment_page_enabled = $google_payment_page_enabled || $apple_payment_page_enabled;

        // Keep the gateway available for the floating button, but hide it from the
        // visible payment methods list when that setting is off.
        if ($google_payment_page_enabled && !$this->google_pay_in_list_enabled) {
            add_filter('body_class', static function (array $classes): array {
                $classes[] = 'payplus-slim-hide-google-pay-list';
                return $classes;
            });
        }

        if ($apple_payment_page_enabled && !$this->apple_pay_in_list_enabled) {
            add_filter('body_class', static function (array $classes): array {
                $classes[] = 'payplus-slim-hide-apple-pay-list';
                return $classes;
            });
        }

        $wallet_busy_handle = null;
        $need_wallet_busy   = (
            ($google_payment_page_enabled && $this->google_pay_floating_button_enabled)
            || ($apple_payment_page_enabled && $this->apple_pay_floating_button_enabled)
        ) && !is_order_received_page()
            && !is_wc_endpoint_url('order-pay');

        if ($need_wallet_busy) {
            // Start busy before any JS runs so first paint cannot enable buttons.
            add_filter('body_class', static function (array $classes): array {
                $classes[] = 'payplus-slim-checkout-busy';
                return $classes;
            });

            $wallet_busy_handle = 'payplus-slim-floating-wallet-busy';
            wp_enqueue_script(
                $wallet_busy_handle,
                PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/floating-wallet-busy.min.js',
                [],
                PAYPLUS_SLIM_VERSION,
                true
            );
        }

        // Availability is decided client-side via Google isReadyToPay / Payment
        // Request. Enqueue whenever Google Pay is enabled so the payment-list
        // entry can be hidden when unsupported; floating only mounts when its
        // setting is on.
        if (
            $google_payment_page_enabled
            && !is_order_received_page()
            && !is_wc_endpoint_url('order-pay')
        ) {
            $gpay_avail_handle = WC_PayPlus_Slim_Google_Pay::enqueue_availability_script();
            $gpay_floating_deps = array_values(array_filter([$gpay_avail_handle, $wallet_busy_handle]));

            wp_enqueue_script(
                'payplus-slim-google-pay-floating',
                PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/google-pay-floating.min.js',
                $gpay_floating_deps,
                PAYPLUS_SLIM_VERSION,
                true
            );

            if ($this->google_pay_floating_button_enabled) {
                wp_localize_script(
                    'payplus-slim-google-pay-floating',
                    'payplusSlimGooglePayFloating',
                    [
                        'gatewayId' => 'payplus-slim-google-pay',
                        'iconUrl'   => PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/google-g.svg',
                        'label'     => __('Pay with Google Pay', 'payplus-payment-gateway-slim'),
                    ]
                );
            }
        }

        // Availability is decided client-side via ApplePaySession.canMakePayments().
        // Enqueue whenever Apple Pay is enabled so the payment-list entry can be
        // hidden on unsupported browsers; the floating button only mounts when
        // its setting is on.
        if (
            $apple_payment_page_enabled
            && !is_order_received_page()
            && !is_wc_endpoint_url('order-pay')
        ) {
            $apple_floating_deps = array_values(array_filter([$wallet_busy_handle]));

            wp_enqueue_script(
                'payplus-slim-apple-pay-floating',
                PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/apple-pay-floating.min.js',
                $apple_floating_deps,
                PAYPLUS_SLIM_VERSION,
                true
            );

            if ($this->apple_pay_floating_button_enabled) {
                wp_localize_script(
                    'payplus-slim-apple-pay-floating',
                    'payplusSlimApplePayFloating',
                    [
                        'gatewayId' => 'payplus-slim-apple-pay',
                        'iconUrl'   => PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/apple-pay.svg',
                        'label'     => __('Pay with Apple Pay', 'payplus-payment-gateway-slim'),
                    ]
                );
            }
        }

        if (
            $this->auto_load_apple_pay_script
            && (
                in_array($this->display_mode, $payment_page_iframe_modes, true)
                || $apple_payment_page_enabled
            )
        ) {
            wp_enqueue_script(
                'payplus-slim-apple-pay-payment-page',
                PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/applePayScriptV2.min.js',
                ['jquery'],
                PAYPLUS_SLIM_VERSION,
                true
            );
            wp_localize_script(
                'payplus-slim-apple-pay-payment-page',
                'payplusSlimApplePayBridge',
                [
                    'scriptUrl' => WC_PayPlus_Slim_Apple_Pay::get_bridge_script_url(),
                    'debug'     => $this->logging_enabled,
                ]
            );

            wp_enqueue_script(
                'payplus-slim-apple-pay-debug',
                PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/apple-pay-debug.min.js',
                ['payplus-slim-apple-pay-payment-page'],
                PAYPLUS_SLIM_VERSION,
                true
            );
        }

        if ($this->display_mode === 'embedded') {
            // Blocks owns its own SDK component and settings. Loading the
            // classic integration there creates a second hosted page and lets
            // the two checkout implementations overwrite each other's session
            // UID.
            if ($this->is_blocks_checkout_page()) {
                return;
            }

            $this->prepare_hosted_checkout_context('classic');
            // A full classic page load always needs a new UUID. Reusing one
            // that the browser already initialized (or already charged) makes
            // PayPlus reject InitPaymentPage — the fields never appear.
            $this->invalidate_hosted_session_page();
            $this->enqueue_hosted_scripts();
            if (!$wallet_payment_page_enabled) {
                return;
            }
        }

        // Checkout Blocks loads its own registered payment-method script and
        // style. The classic jQuery integration must not run there.
        if ($this->is_blocks_checkout_page()) {
            return;
        }

        $checkout_display_mode = $this->display_mode;
        if ($checkout_display_mode === 'embedded') {
            $checkout_display_mode = 'popup_iframe';
        }

        $uses_payment_page_iframe = in_array($checkout_display_mode, $payment_page_iframe_modes, true);
        if (!$uses_payment_page_iframe && !$wallet_payment_page_enabled) {
            return;
        }

        if (!$uses_payment_page_iframe) {
            return;
        }

        wp_enqueue_script(
            'payplus-slim-checkout',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/checkout.min.js',
            ['jquery', 'wp-i18n'],
            PAYPLUS_SLIM_VERSION,
            true
        );
        wp_set_script_translations(
            'payplus-slim-checkout',
            'payplus-payment-gateway-slim'
        );

        wp_localize_script('payplus-slim-checkout', 'payplusSlim', [
            'ajaxUrl'           => self::get_wc_ajax_url(),
            'pollNonce'         => wp_create_nonce('payplus_slim_poll'),
            'iframeHeight'      => $this->iframe_height,
            'displayMode'       => $checkout_display_mode,
            'applePayScriptUrl' => WC_PayPlus_Slim_Apple_Pay::get_bridge_script_url(),
        ]);
    }

    /**
     * Enqueue scripts/styles for the embedded (hosted fields) mode.
     */
    private function enqueue_hosted_scripts(): void
    {
        $order       = $this->get_pending_order_for_gateway();
        $this->debug_log('enqueue_hosted_scripts: target=' . ($order ? 'order #' . $order->get_id() : 'cart'));

        $hosted_data = $this->generate_hosted_page($order);

        if (is_wp_error($hosted_data)) {
            $this->debug_log('enqueue_hosted_scripts: generate_hosted_page FAILED — ' . $hosted_data->get_error_message() . '. Aborting script/style enqueue.');
            return;
        }

        wp_enqueue_style(
            'payplus-slim-hosted-fields',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/css/hosted-fields.css',
            [],
            PAYPLUS_SLIM_VERSION
        );

        wp_enqueue_script(
            'payplus-slim-sdk',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/payplus-hosted-fields.min.js',
            ['jquery'],
            PAYPLUS_SLIM_VERSION,
            true
        );

        $hosted_deps = ['jquery', 'wp-i18n', 'payplus-slim-sdk'];

        wp_enqueue_script(
            'payplus-slim-hosted',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/hosted-fields.min.js',
            $hosted_deps,
            PAYPLUS_SLIM_VERSION,
            true
        );
        wp_set_script_translations(
            'payplus-slim-hosted',
            'payplus-payment-gateway-slim'
        );

        wp_localize_script('payplus-slim-hosted', 'payplusHosted', [
            'hostedResponse'   => $hosted_data,
            'ajaxUrl'          => self::get_wc_ajax_url(),
            'confirmNonce'     => wp_create_nonce('payplus_slim_hosted_confirm'),
            'maxInstallments'  => $this->max_installments,
            'isRtl'            => is_rtl(),
            'showHostedAmount' => $this->show_hosted_amount,
            'showPoweredBy'    => $this->show_powered_by,
        ]);
    }

    /**
     * Render inline payment fields for embedded (hosted fields) mode.
     *
     * IMPORTANT: This output is rebuilt by WooCommerce on every checkout AJAX
     * update (address change, shipping change, coupon apply, etc. all trigger
     * `update_order_review`, which replaces the whole payment box HTML). If the
     * actual hosted-fields markup (#cc, #cvv, ...) lived here, PayPlus's mounted
     * iframes would be destroyed and re-created on every keystroke, and PayPlus
     * rejects re-initializing the same hosted_fields_uuid — causing 403s and
     * "error initializing hosted field" errors. So this only renders an empty
     * placeholder; the real markup lives outside this box (see
     * render_hosted_fields_store()) and JS relocates it in/out around each
     * checkout update, so the iframes are never destroyed.
     */
    public function payment_fields(): void
    {
        if ($this->display_mode !== 'embedded') {
            if ($this->description) {
                echo wp_kses_post(wpautop(wptexturize($this->description)));
            }
            return;
        }

        if ($this->description) {
            echo '<p>' . esc_html($this->description) . '</p>';
        }

        $this->debug_log('payment_fields: rendering .pp-hf-target placeholder (doing_ajax=' . (wp_doing_ajax() ? 'yes' : 'no') . ')');

        echo '<div class="pp-hf-target"></div>';
        echo '<div id="pp-hf-error" class="pp-hf-error" style="display:none;"></div>';
    }

    /**
     * Render the actual hosted-fields markup ONCE per page load, outside of
     * WooCommerce's AJAX-replaced payment box (see payment_fields() above).
     * Hidden by default; JS shows/relocates it once the gateway is selected.
     */
    public function render_hosted_fields_store(): void
    {
        if (
            $this->display_mode !== 'embedded'
            || !is_checkout()
            || is_order_received_page()
            || $this->is_blocks_checkout_page()
        ) {
            return;
        }

        $this->debug_log('render_hosted_fields_store: rendering persistent fields container (once per page load)');

        $max_installments            = $this->max_installments;
        $show_amount                 = $this->show_hosted_amount;
        $show_powered_by             = $this->show_powered_by;
        $cart_total                  = WC()->cart ? WC()->cart->get_total('') : '';
        $currency_symbol             = get_woocommerce_currency_symbol();
        // Keep the initial markup rendered but far off-screen. display:none can
        // prevent third-party iframe SDKs from calculating/initializing fields;
        // this stable off-screen container lets PayPlus finish mounting before
        // JS moves the complete form into WooCommerce's replaceable payment box.
        echo '<div id="payplus-slim-hosted-store" aria-hidden="true" style="position:absolute !important;left:-100000px !important;top:0 !important;width:480px !important;opacity:0 !important;pointer-events:none !important;">';
        include PAYPLUS_SLIM_PLUGIN_DIR . 'templates/hosted-fields.php';
        echo '</div>';
    }

    /**
     * Process payment.
     * - Redirect: returns the PayPlus payment URL.
     * - iframe_page: generates the link, then sends the customer to order-pay.
     * - Popup/inline/embedded: returns payment_details for checkout JS; redirect is a same-page hash no-op.
     */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);

        $this->set_log_order_context($order_id);
        $this->log_payment(
            sprintf(
                'process_payment started | mode=%1$s | total=%2$s %3$s | status=%4$s',
                $this->display_mode,
                $order ? $order->get_total() : 'n/a',
                $order ? $order->get_currency() : '',
                $order ? $order->get_status() : 'missing'
            ),
            'info',
            $order_id
        );

        $order_received_url = $order->get_checkout_order_received_url();

        if ($this->display_mode === 'embedded') {
            $this->debug_log('process_payment EMBEDDED: order #' . $order_id);

            // Always perform a final authoritative sync after WooCommerce has
            // created/recalculated the order. This guarantees the page the SDK
            // is about to charge has the exact order total and order ID even if
            // a frontend cart-update request was delayed or missed.
            $updated = $this->update_hosted_page($order);
            $this->debug_log('process_payment: final update_hosted_page result = ' . ($updated ? 'OK' : 'FAILED'));
            if (!$updated || !$this->hosted_page_is_ready_for_order($order)) {
                $this->invalidate_hosted_session_page();
                $this->log_payment('process_payment failed | embedded hosted page not verified for this order/amount', 'error', $order_id);
                wc_add_notice(__('Payment setup failed. Please refresh the page and try again.', 'payplus-payment-gateway-slim'), 'error');
                return ['result' => 'fail', 'redirect' => ''];
            }

            $this->log_payment('process_payment completed | embedded hosted fields ready for charge', 'info', $order_id);

            // JS intercepts payment_details; hash redirect is a no-op if JS fails.
            return [
                'result'                     => 'success',
                'redirect'                   => '#payplus-slim-processing',
                'payplus_slim_hosted_fields' => true,
                'payplus_slim_order_id'      => $order_id,
                'payplus_slim_order_key'     => $order->get_order_key(),
                'payplus_slim_received_url'  => $order_received_url,
            ];
        }

        if (in_array($this->display_mode, ['popup_iframe', 'inline_iframe'], true)) {
            $payment_link = $this->generate_payment_link($order);

            if (is_wp_error($payment_link)) {
                $this->log_payment(
                    'process_payment failed | generate_payment_link error: ' . $payment_link->get_error_message(),
                    'error',
                    $order_id
                );
                wc_add_notice($payment_link->get_error_message(), 'error');
                return ['result' => 'fail', 'redirect' => ''];
            }

            // Store in meta so blocks / receipt safety net can reuse the link.
            $order->update_meta_data($this->get_payment_url_meta_key(), $payment_link);
            $order->save();

            $is_popup = $this->display_mode === 'popup_iframe';

            $this->log_payment(
                sprintf(
                    'process_payment completed | %1$s iframe | payment_url=%2$s',
                    $is_popup ? 'popup' : 'inline',
                    $payment_link
                ),
                'info',
                $order_id
            );

            // JS intercepts payment_details on checkout; hash redirect is a no-op if JS fails.
            return [
                'result'                      => 'success',
                'redirect'                    => '#payplus-slim-processing',
                'payplus_slim_payment_iframe' => true,
                'payplus_slim_popup'          => $is_popup,
                'payplus_slim_inline'         => !$is_popup,
                'payplus_slim_payment_url'    => $payment_link,
                'payplus_slim_order_id'       => $order_id,
                'payplus_slim_order_key'      => $order->get_order_key(),
                'payplus_slim_received_url'   => $order_received_url,
                'payplus_slim_gateway_id'     => $this->id,
            ];
        }

        if ($this->display_mode === 'iframe_page') {
            $payment_link = $this->generate_payment_link($order);

            if (is_wp_error($payment_link)) {
                $this->log_payment(
                    'process_payment failed | generate_payment_link error: ' . $payment_link->get_error_message(),
                    'error',
                    $order_id
                );
                wc_add_notice($payment_link->get_error_message(), 'error');
                return ['result' => 'fail', 'redirect' => ''];
            }

            $order->update_meta_data($this->get_payment_url_meta_key(), $payment_link);
            $order->save();

            $this->log_payment(
                'process_payment completed | iframe_page | redirecting to order-pay | payment_url=' . $payment_link,
                'info',
                $order_id
            );

            // Intentional next-page UX: order-pay → receipt_page renders the iframe.
            return [
                'result'                    => 'success',
                'redirect'                  => $order->get_checkout_payment_url(true),
                'payplus_slim_iframe_page'  => true,
                'payplus_slim_payment_url'  => $payment_link,
                'payplus_slim_order_id'     => $order_id,
                'payplus_slim_order_key'    => $order->get_order_key(),
                'payplus_slim_received_url' => $order_received_url,
            ];
        }

        // Redirect mode (modern WC offsite pattern): go straight to PayPlus.
        $payment_link = $this->generate_payment_link($order);

        if (is_wp_error($payment_link)) {
            $this->log_payment(
                'process_payment failed | generate_payment_link error: ' . $payment_link->get_error_message(),
                'error',
                $order_id
            );
            wc_add_notice($payment_link->get_error_message(), 'error');
            return ['result' => 'fail', 'redirect' => ''];
        }

        $order->update_meta_data($this->get_payment_url_meta_key(), $payment_link);
        $order->save();

        $this->log_payment(
            'process_payment completed | redirect to PayPlus | payment_url=' . $payment_link,
            'info',
            $order_id
        );

        return [
            'result'   => 'success',
            'redirect' => $payment_link,
        ];
    }

    /**
     * Order-pay receipt: iframe_page (primary), popup safety net, redirect back-compat.
     */
    public function receipt_page(int $order_id): void
    {
        $order = wc_get_order($order_id);

        if (!$order) {
            wc_add_notice(__('Order not found.', 'payplus-payment-gateway-slim'), 'error');
            wp_safe_redirect(wc_get_checkout_url());
            exit;
        }

        if ($this->display_mode === 'iframe_page') {
            $payment_link = $this->get_or_create_payment_link($order);

            if (is_wp_error($payment_link)) {
                wc_print_notice(
                    __('Payment setup failed: ', 'payplus-payment-gateway-slim') . $payment_link->get_error_message(),
                    'error'
                );
                return;
            }

            $this->render_iframe_page($payment_link, $order);
            return;
        }

        // Safety net if popup somehow lands on order-pay (JS usually handles checkout).
        if ($this->display_mode === 'popup_iframe') {
            $payment_link = $this->get_or_create_payment_link($order);

            if (is_wp_error($payment_link)) {
                wc_add_notice(__('Payment setup failed: ', 'payplus-payment-gateway-slim') . $payment_link->get_error_message(), 'error');
                wp_safe_redirect(wc_get_checkout_url());
                exit;
            }

            $this->render_iframe_popup($payment_link, $order);
            return;
        }

        // Back-compat: redirect mode no longer uses receipt as the primary hop.
        $payment_link = $this->get_or_create_payment_link($order);

        if (is_wp_error($payment_link)) {
            wc_add_notice(__('Payment setup failed: ', 'payplus-payment-gateway-slim') . $payment_link->get_error_message(), 'error');
            wp_safe_redirect(wc_get_checkout_url());
            exit;
        }

        $this->log('Receipt back-compat redirect → ' . $payment_link, 'info', $order_id);
        add_filter('allowed_redirect_hosts', [$this, 'allow_payplus_redirect_host']);
        wp_safe_redirect($payment_link);
        exit;
    }

    /**
     * Lets wp_safe_redirect() send the customer to a PayPlus payment page.
     *
     * @param string[] $hosts
     * @return string[]
     */
    public function allow_payplus_redirect_host(array $hosts): array
    {
        $hosts[] = $this->is_sandbox ? 'paymentsdev.payplus.co.il' : 'payments.payplus.co.il';

        return $hosts;
    }

    /**
     * wc-ajax: poll order status for payment-page iframe modes.
     */
    public function ajax_check_order(): void
    {
        check_ajax_referer('payplus_slim_poll', 'nonce');

        $order_id  = isset($_REQUEST['order_id']) ? absint(wp_unslash($_REQUEST['order_id'])) : 0;
        $order_key = isset($_REQUEST['order_key']) ? sanitize_text_field(wp_unslash($_REQUEST['order_key'])) : '';
        $order     = $order_id ? wc_get_order($order_id) : null;
        if (!$order instanceof WC_Order || !$this->can_access_order_request($order, $order_key)) {
            wp_send_json_error(null, 403);
        }

        // Any Successful Order Status (including custom ones) counts once completion ran.
        $completed = $this->order_is_finalized($order);
        wp_send_json_success(['completed' => $completed]);
    }

    /**
     * AJAX handler — returns the payment page link for popup mode (used by blocks checkout).
     */
    public function ajax_get_payment_link(): void
    {
        check_ajax_referer('payplus_slim_poll', 'nonce');

        $order_id  = isset($_REQUEST['order_id']) ? absint(wp_unslash($_REQUEST['order_id'])) : 0;
        $order_key = isset($_REQUEST['order_key']) ? sanitize_text_field(wp_unslash($_REQUEST['order_key'])) : '';
        $order     = $order_id ? wc_get_order($order_id) : null;
        if (!$order instanceof WC_Order || !$this->can_access_order_request($order, $order_key) || !$this->is_payplus_slim_order($order)) {
            wp_send_json_error(['message' => 'Order not found'], 403);
        }

        $payment_link = $this->generate_payment_link($order);

        if (is_wp_error($payment_link)) {
            wp_send_json_error(['message' => $payment_link->get_error_message()], 500);
        }

        wp_send_json_success([
            'payment_url'        => $payment_link,
            'order_received_url' => $order->get_checkout_order_received_url(),
        ]);
    }

    /**
     * Render the iframe popup overlay on the receipt page (classic checkout).
     */
    private function render_iframe_popup(string $url, WC_Order $order): void
    {
        $height = $this->iframe_height;
        ?>
        <div id="payplus-slim-popup-overlay" style="position:fixed;inset:0;z-index:999999;background:rgba(0,0,0,.6);display:flex;align-items:center;justify-content:center;">
            <div id="payplus-slim-popup-container" style="position:relative;width:90%;max-width:550px;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 20px 60px rgba(0,0,0,.3);">
                <button type="button" id="payplus-slim-popup-close"
                    style="position:absolute;top:8px;right:12px;z-index:10;background:none;border:none;font-size:24px;cursor:pointer;color:#666;"
                    aria-label="<?php esc_attr_e('Close', 'payplus-payment-gateway-slim'); ?>">&times;</button>
                <iframe
                    id="pp_iframe"
                    src="<?php echo esc_url($url); ?>"
                    style="width:100%;height:<?php echo esc_attr($height); ?>px;border:none;display:block;"
                    allow="payment *"
                    allowpaymentrequest>
                </iframe>
            </div>
        </div>
        <?php
        $this->enqueue_order_pay_script($order);
    }

    /**
     * Render a payment page in the normal WooCommerce order-pay content.
     */
    private function render_iframe_page(string $url, WC_Order $order): void
    {
        ?>
        <section class="payplus-slim-iframe-page" aria-label="<?php esc_attr_e('Secure PayPlus payment', 'payplus-payment-gateway-slim'); ?>">
            <iframe
                id="pp_iframe"
                class="payplus-slim-payment-iframe"
                src="<?php echo esc_url($url); ?>"
                title="<?php esc_attr_e('Secure PayPlus payment', 'payplus-payment-gateway-slim'); ?>"
                style="width:100%;height:<?php echo esc_attr($this->iframe_height); ?>px;border:0;display:block"
                allow="payment *"
                allowpaymentrequest>
            </iframe>
        </section>
        <?php
        $this->enqueue_order_pay_script($order);
    }

    /**
     * Reuse the URL generated during checkout when possible.
     *
     * @return string|WP_Error
     */
    private function get_or_create_payment_link(WC_Order $order)
    {
        $payment_link = (string) $order->get_meta($this->get_payment_url_meta_key());
        if ($payment_link !== '') {
            return $payment_link;
        }

        $payment_link = $this->generate_payment_link($order);
        if (!is_wp_error($payment_link)) {
            $order->update_meta_data($this->get_payment_url_meta_key(), $payment_link);
            $order->save();
        }

        return $payment_link;
    }

    /**
     * Poll from the top-level order-pay page because PayPlus return navigation
     * occurs inside the iframe.
     */
    private function enqueue_order_pay_script(WC_Order $order): void
    {
        wp_enqueue_script(
            'payplus-slim-order-pay',
            PAYPLUS_SLIM_PLUGIN_URL . 'assets/js/order-pay.min.js',
            [],
            PAYPLUS_SLIM_VERSION,
            true
        );

        wp_add_inline_script(
            'payplus-slim-order-pay',
            'window.payplusSlimOrderPay = ' . wp_json_encode([
                'pollUrl'          => self::get_wc_ajax_url('payplus_slim_check_order'),
                'pollNonce'        => wp_create_nonce('payplus_slim_poll'),
                'orderId'          => (int) $order->get_id(),
                'orderKey'         => $order->get_order_key(),
                'orderReceivedUrl' => $order->get_checkout_order_received_url(),
                'checkoutUrl'      => wc_get_checkout_url(),
            ]) . ';',
            'before'
        );
    }

    /**
     * Customer return URL — UX redirect only after nonce validation.
     * Order completion is driven by the authenticated PayPlus callback / IPN.
     */
    public function handle_return(): void
    {
        $nonce     = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        $order_key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';

        // PayPlus returns by GET or POST (return mode setting).
        $input = [];
        foreach (self::RETURN_FIELDS as $field) {
            if (isset($_REQUEST[$field]) && is_scalar($_REQUEST[$field])) {
                $input[$field] = sanitize_text_field(wp_unslash($_REQUEST[$field]));
            }
        }

        $order_id  = $this->get_order_id_from_return($input);
        $key_order = ($order_key !== '' && $order_id) ? wc_get_order($order_id) : null;

        // POST returns arrive cross-site without session cookies, so the nonce
        // fails; the order key from our own refURL proves the same thing.
        $verified = wp_verify_nonce($nonce, 'payplus_slim_return')
            || ($key_order instanceof WC_Order && hash_equals($key_order->get_order_key(), $order_key));

        if (!$verified) {
            // Untrusted return URL: never mutate the order. Callback/IPN completes payment.
            if ($order_id) {
                $this->set_log_order_context($order_id);
                $this->log_payment(
                    'Return ignored: invalid or missing nonce (no IPN / no order mutation)',
                    'warning',
                    $order_id
                );
                $order = wc_get_order($order_id);
                if ($order instanceof WC_Order) {
                    if ($this->order_is_finalized($order)) {
                        wp_safe_redirect($this->customer_return_url($order, $input, $order_key));
                        exit;
                    }
                    wc_add_notice(
                        __('Your payment is still being confirmed. If the order does not update shortly, contact the store.', 'payplus-payment-gateway-slim'),
                        'notice'
                    );
                    wp_safe_redirect(wc_get_checkout_url());
                    exit;
                }
            }
            wp_die(esc_html__('Invalid or expired request.', 'payplus-payment-gateway-slim'), 403);
        }

        if (!$order_id) {
            wp_die(esc_html__('Missing order information.', 'payplus-payment-gateway-slim'), 400);
        }

        $this->set_log_order_context($order_id);

        $order       = wc_get_order($order_id);
        $status_code = $input['status_code'] ?? '';

        if (!$order) {
            wp_die(esc_html__('Order not found.', 'payplus-payment-gateway-slim'), 404);
        }

        $this->log_payment_page_response(
            $order_id,
            'return',
            $this->payment_response_outcome($status_code),
            $input
        );

        if ($status_code === '000' && !$this->order_is_finalized($order)) {
            $this->log_payment('Customer return processing successful payment', 'info', $order_id);
            $this->process_successful_return($order, $input['page_request_uid'] ?? '');
        } elseif ($status_code !== '000') {
            $this->log_payment('Customer returned with failed payment response', 'warning', $order_id);
            wc_add_notice(__('Payment was not successful. Please try again.', 'payplus-payment-gateway-slim'), 'error');
            wp_safe_redirect(wc_get_checkout_url());
            exit;
        }

        $redirect_to = $this->customer_return_url($order, $input, $order_key);
        $this->finalize_session();
        wp_safe_redirect($redirect_to);
        exit;
    }

    /**
     * Thank-you URL for a customer return. The order key is only included when the
     * request proves it belongs to the order; otherwise WooCommerce asks for the
     * order email before showing any order details.
     */
    private function customer_return_url(WC_Order $order, array $input, string $order_key): string
    {
        $order_id = (int) $order->get_id();
        $owns     = $order_key !== '' && hash_equals((string) $order->get_order_key(), $order_key);

        if (!$owns) {
            $customer_id = (int) $order->get_customer_id();
            $owns        = $customer_id && get_current_user_id() === $customer_id;
        }

        if (!$owns && WC()->session) {
            foreach (['order_awaiting_payment', 'payplus_slim_hosted_updated_for_order', 'payplus_slim_hosted_charge_lock'] as $session_key) {
                if (absint(WC()->session->get($session_key)) === $order_id) {
                    $owns = true;
                    break;
                }
            }
        }

        if (!$owns) {
            $owns = $this->page_request_uid_belongs_to_order($order, (string) ($input['page_request_uid'] ?? ''));
        }

        if ($owns) {
            return $order->get_checkout_order_received_url();
        }

        $this->log_payment('Return without order proof - redirecting to the thank-you page without the order key', 'warning', $order_id);

        return add_query_arg('order-received', $order_id, wc_get_checkout_url());
    }

    /**
     * Server-to-server callback from PayPlus.
     *
     * PayPlus posts a JSON body (not query params). Shape matches the classic
     * plugin: transaction.more_info, transaction.uid, transaction.status_code,
     * transaction.payment_page_request_uid, plus required HTTP_HASH HMAC.
     */
    public function handle_callback(): void
    {
        $parsed = $this->parse_payplus_callback_payload();
        $flat   = $parsed['flat'];

        $this->log_callback(
            sprintf(
                'Callback request received | content_type=%1$s | body_bytes=%2$d | hash=%3$s',
                isset($_SERVER['CONTENT_TYPE']) ? sanitize_text_field(wp_unslash($_SERVER['CONTENT_TYPE'])) : 'empty',
                $parsed['body_bytes'],
                $parsed['hash_valid'] ? 'valid' : ($parsed['hash_present'] ? 'invalid' : 'missing')
            )
        );

        if ($this->secret_key === '') {
            $this->log_callback('Callback rejected: secret key not configured', 'error');
            status_header(403);
            exit('Invalid signature');
        }

        if (!$parsed['hash_present'] || !$parsed['hash_valid']) {
            $this->log_callback(
                !$parsed['hash_present']
                    ? 'Callback rejected: missing HTTP_HASH signature'
                    : 'Callback rejected: invalid HTTP_HASH signature',
                'error'
            );
            status_header(403);
            exit('Invalid signature');
        }

        $order_id = $this->resolve_order_id_from_callback($flat);

        if (!$order_id) {
            $this->log_callback(
                'Callback rejected: missing order ID | more_info=' . ($flat['more_info'] ?: 'empty')
                . ' | page_request_uid=' . ($flat['page_request_uid'] ?: 'empty'),
                'error'
            );
            status_header(400);
            exit('Missing order ID');
        }

        $this->set_log_order_context($order_id);
        $this->log_callback('Callback order resolved', 'info', $order_id);

        $order = wc_get_order($order_id);
        if (!$order) {
            $this->log_callback('Callback rejected: order not found', 'error', $order_id);
            status_header(404);
            exit('Order not found');
        }

        if ($parsed['stored'] !== '') {
            $order->update_meta_data('_payplus_slim_callback_response', $parsed['stored']);
            $order->save();
        }

        $status_before   = $order->get_status();
        $status_code     = $flat['status_code'] ?? '';
        $transaction_uid = $flat['transaction_uid'] ?? '';
        $type            = $flat['type'] ?? '';

        $this->log_callback($this->describe_order_for_log($order, 'Callback order loaded'), 'info', $order_id);

        $this->log_payment_page_response(
            $order_id,
            'callback',
            $this->payment_response_outcome($status_code),
            $flat
        );

        $this->log_callback(
            sprintf(
                'Callback parsed | status_code=%1$s | type=%2$s | transaction_uid=%3$s | page_request_uid=%4$s | already_finalized=%5$s',
                $status_code ?: 'empty',
                $type ?: 'empty',
                $transaction_uid ?: 'empty',
                $flat['page_request_uid'] ?: 'empty',
                $this->order_is_finalized($order) ? 'yes' : 'no'
            ),
            'info',
            $order_id
        );

        if ($status_code === '000' && !$this->order_is_finalized($order)) {
            $this->log_callback('Callback processing payment', 'info', $order_id);
            // Signed by PayPlus: its page may be verified when it is this
            // order's page or the transaction names this order.
            $callback_pruid = $flat['page_request_uid'] ?? '';
            if (
                $callback_pruid !== ''
                && (
                    $this->page_request_uid_belongs_to_order($order, $callback_pruid)
                    || $this->more_info_matches_order($flat['more_info'] ?? '', $order_id)
                )
            ) {
                $this->remember_page_request_uid($order, $callback_pruid);
                $order->save();
            }
            $this->run_ipn_verification($order, 'callback');
        } elseif ($status_code === '000') {
            $this->log_callback(
                sprintf(
                    'Callback skipped IPN: already finalized (status=%1$s)',
                    $status_before
                ),
                'notice',
                $order_id
            );
        } else {
            $this->log_callback(
                sprintf(
                    'Callback received non-success payment response (status_code=%1$s)',
                    $status_code ?: 'empty'
                ),
                'warning',
                $order_id
            );
            if ($status_code !== '' && $this->more_info_matches_order($flat['more_info'], $order_id)) {
                $this->apply_failure_status(
                    $order,
                    /* translators: %s: PayPlus status code */
                    sprintf(__('PayPlus reported a failed transaction (status %s).', 'payplus-payment-gateway-slim'), $status_code)
                );
            }
        }

        $order = wc_get_order($order_id);
        if ($order) {
            $this->log_callback(
                sprintf(
                    'Callback finished | status_before=%1$s | status_after=%2$s',
                    $status_before,
                    $order->get_status()
                ),
                'info',
                $order_id
            );
        }

        status_header(200);
        header('Content-Type: application/json; charset=utf-8');
        echo wp_json_encode([
            'status'  => 'success',
            'message' => 'PayPlus callback processed.',
        ]);
        exit;
    }

    /**
     * Refund via PayPlus API.
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order           = wc_get_order($order_id);
        $transaction_uid = $order->get_meta('_payplus_slim_transaction_uid');

        if (empty($transaction_uid)) {
            return new WP_Error('missing_txn', __('No PayPlus transaction found for this order.', 'payplus-payment-gateway-slim'));
        }

        $payload = [
            'transaction_uid' => $transaction_uid,
            'amount'          => round((float) $amount, 2),
        ];

        if ($reason) {
            $payload['more_info'] = $reason;
        }

        $response = $this->api_request('Transactions/RefundByTransactionUID', $payload, 'payplus-slim-payment');

        if (is_wp_error($response)) {
            $this->log('Refund failed: ' . $response->get_error_message(), 'error', $order_id);
            return new WP_Error('refund_error', $response->get_error_message());
        }

        $body = json_decode(wp_remote_retrieve_body($response), false);

        if (isset($body->results->status) && $body->results->status === 'success') {
            $refund_txn = $body->data->transaction_uid ?? '';
            $this->log("Refund OK | amount={$amount} | refund_txn={$refund_txn}", 'info', $order_id);
            /* translators: 1: refund amount 2: refund transaction UID */
            $order->add_order_note(sprintf(__('PayPlus refund of %1$s processed. Txn: %2$s', 'payplus-payment-gateway-slim'), $amount, $refund_txn));
            return true;
        }

        $error = $body->results->description ?? __('Refund rejected by PayPlus.', 'payplus-payment-gateway-slim');
        $this->log('Refund rejected: ' . $error, 'error', $order_id);
        return new WP_Error('refund_rejected', $error);
    }

    // ─── Hosted Fields ──────────────────────────────────────────────────────────

    /**
     * Whether the currently rendered checkout page contains Checkout Blocks.
     */
    public function is_blocks_checkout_page(): bool
    {
        $post_id = get_queried_object_id();
        if ($post_id && function_exists('has_block') && has_block('woocommerce/checkout', $post_id)) {
            return true;
        }

        $utils = '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils';
        return $post_id === wc_get_page_id('checkout')
            && class_exists($utils)
            && $utils::is_checkout_block_default();
    }

    /**
     * Start a classic/Blocks hosted-fields page context.
     *
     * A context change intentionally clears only the browser-session hosted
     * page. The next checkout creates one page owned by that checkout type;
     * existing order metadata is left intact for audit/recovery.
     */
    public function prepare_hosted_checkout_context(string $context): void
    {
        $session = WC()->session;
        if (!$session) {
            return;
        }

        $previous = (string) $session->get('payplus_slim_checkout_context');
        if ($previous !== $context) {
            $from = $previous ?: 'unset';
            $this->debug_log("checkout context changed {$from} -> {$context}; clearing session hosted page");
            $this->invalidate_hosted_session_page();
        }

        $session->set('payplus_slim_checkout_context', $context);
    }

    public function get_hosted_checkout_context(): string
    {
        return WC()->session ? (string) WC()->session->get('payplus_slim_checkout_context') : '';
    }

    /**
     * Drop the cached hosted-fields page so the next generateLink is fresh.
     */
    public function invalidate_hosted_session_page(): void
    {
        $session = WC()->session;
        if (!$session) {
            return;
        }

        $session->set('payplus_slim_hosted_data', null);
        $session->set('payplus_slim_hosted_ts', null);
        $session->set('payplus_slim_hosted_full', null);
        $session->set('payplus_slim_hosted_target', null);
        $session->set('payplus_slim_page_request_uid', null);
        $session->set('payplus_slim_hosted_updated_for_order', 0);
        $session->set('payplus_slim_hosted_verified_more_info', '');
        $session->set('payplus_slim_hosted_verified_amount', '');
        $session->set('payplus_slim_hosted_update_failed', false);
        $session->set('payplus_slim_hosted_charge_lock', 0);
    }

    /**
     * Generate a hosted payment page (with hosted_fields: true).
     *
     * If $order is given (an existing order awaiting payment — e.g. the classic
     * "pay for order" page, or a Blocks checkout resuming a previously created
     * order), the page is built from THAT order's real data (amount, items,
     * more_info = order ID) and attached directly to it. This keeps the page
     * shown to the shopper always in sync with the order actually being paid,
     * regardless of which checkout (classic or Blocks) they view it from or
     * switch between.
     *
     * Otherwise (no order yet — first visit to a normal checkout page), the
     * page is built from the current cart and cached in the session, to be
     * attached to whichever order gets created once the shopper submits.
     *
     * @return array|WP_Error
     */
    public function generate_hosted_page(?WC_Order $order = null)
    {
        $this->set_log_order_context($order ? $order->get_id() : null);

        // Only generate once per PHP request per target (prevents duplicate API
        // calls from multiple callers — e.g. classic enqueue + payment_fields —
        // within the same request).
        static $cached_result = null;
        static $cached_key = null;
        $key = $order ? 'order_' . $order->get_id() : 'cart';
        if ($cached_result !== null && $cached_key === $key) {
            return $cached_result;
        }

        // Reuse the one page already created for this checkout/target. This is
        // essential because Blocks can request payment-method settings through
        // more than one HTTP request; generating again would overwrite the
        // session UID while the browser SDK still owns the first one.
        $session = WC()->session;
        if ($session) {
            $stored_data   = $session->get('payplus_slim_hosted_full');
            $stored_target = (string) $session->get('payplus_slim_hosted_target');
            if (
                $stored_target === $key
                && is_array($stored_data)
                && !empty($stored_data['hosted_fields_uuid'])
                && !empty($stored_data['page_request_uid'])
            ) {
                $this->debug_log('generate_hosted_page REUSE: pruid=' . $stored_data['page_request_uid'] . ' target=' . $key);
                $cached_result = $stored_data;
                $cached_key    = $key;
                return $stored_data;
            }

            // 8.2.5: Place Order has bound the browser to one page. Never
            // generateLink a replacement the SDK cannot charge.
            if (absint($session->get('payplus_slim_hosted_charge_lock'))) {
                if (is_array($stored_data) && !empty($stored_data['page_request_uid'])) {
                    $this->debug_log('generate_hosted_page LOCKED: reusing bound page, refusing generateLink');
                    $cached_result = $stored_data;
                    $cached_key    = $key;
                    return $stored_data;
                }

                return new WP_Error(
                    'hosted_locked',
                    __('Payment is already in progress.', 'payplus-payment-gateway-slim')
                );
            }
        }

        if ($order) {
            $payload = $this->build_payload($order);
            $payload['hosted_fields'] = true;
            $payload['create_token']  = true;
            unset($payload['hide_other_charge_methods'], $payload['charge_default']);
            $payload['refURL_cancel'] = wc_get_checkout_url();
            $payload['refURL_origin'] = site_url();
        } else {
            if (!WC()->cart || WC()->cart->is_empty()) {
                return new WP_Error('empty_cart', __('Cart is empty.', 'payplus-payment-gateway-slim'));
            }

            $cart = WC()->cart;
            $cart->calculate_totals();

            $lang = explode('_', get_locale());
            $nonce = wp_create_nonce('payplus_slim_return');

            $success_url = add_query_arg([
                'wc-api'   => 'payplus_slim_gateway',
                '_wpnonce' => $nonce,
            ], home_url('/'));

            $callback_url = add_query_arg('wc-api', 'payplus_slim_callback', home_url('/'));

            $checkout = WC()->checkout();
            $billing_first_name = $checkout->get_value('billing_first_name') ?: 'Guest';
            $billing_last_name  = $checkout->get_value('billing_last_name') ?: '';
            $billing_email      = $checkout->get_value('billing_email') ?: '';
            $billing_phone      = $checkout->get_value('billing_phone') ?: '';

            $items = [];
            $items_total = 0.0;
            $paying_vat = $this->resolve_paying_vat_for_cart($cart);
            $balance_vat = $paying_vat ? 0 : 2;

            foreach ($cart->get_cart() as $cart_item) {
                $product  = $cart_item['data'];
                $price    = round((float) wc_get_price_including_tax($product), 2);
                $quantity = $cart_item['quantity'];
                $items_total += $price * $quantity;
                $items[] = [
                    'name'     => $product->get_name(),
                    'quantity' => $quantity,
                    'price'    => $price,
                    'vat_type' => $this->resolve_product_vat_type(
                        $product instanceof WC_Product ? $product : null,
                        $paying_vat
                    ),
                ];
            }

            $shipping = round((float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax(), 2);
            if ($shipping > 0) {
                $items_total += $shipping;
                $items[] = [
                    'name'     => __('Shipping', 'payplus-payment-gateway-slim'),
                    'quantity' => 1,
                    'price'    => $shipping,
                    'vat_type' => $this->resolve_cart_shipping_vat_type($cart, $paying_vat),
                ];
            }

            if ($cart->get_discount_total() > 0) {
                $discount = round((float) $cart->get_discount_total() + (float) $cart->get_discount_tax(), 2);
                $items_total -= $discount;
                // PayPlus validates amount against the sum of item prices.
                // Coupon lines must use a negative price (same as the main plugin),
                // not discount_type/discount_value on a positive line.
                $items[] = [
                    'name'     => __('Discount', 'payplus-payment-gateway-slim'),
                    'quantity' => 1,
                    'price'    => -1 * $discount,
                    'vat_type' => $balance_vat,
                ];
            }

            $amount = round($items_total, 2);

            $payload = [
                'payment_page_uid' => $this->payment_page_uid,
                'charge_method'    => $this->charge_method,
                'currency_code'    => get_woocommerce_currency(),
                'refURL_success'   => $success_url,
                'refURL_failure'   => wc_get_checkout_url(),
                'refURL_callback'  => $callback_url,
                'refURL_cancel'    => wc_get_checkout_url(),
                'refURL_origin'    => site_url(),
                'hosted_fields'    => true,
                'create_token'     => true,
                'amount'           => $amount,
                'more_info'        => 'cart_' . substr(md5(wp_json_encode($cart->get_cart_contents())), 0, 8),
                'customer'         => [
                    'customer_name' => trim($billing_first_name . ' ' . $billing_last_name),
                    'email'         => $billing_email,
                    'phone'         => $billing_phone,
                ],
                'items'            => $items,
            ];
            $this->apply_paying_vat_to_payload($payload, $paying_vat);
        }

        $this->log_payment(
            sprintf(
                'generate_hosted_page request | target=%1$s%2$s',
                $key,
                $order ? ' | ' . $this->describe_order_for_log($order) : ''
            ),
            'info',
            $order ? $order->get_id() : null
        );

        $response = $this->api_request('PaymentPages/generateLink', $payload, 'payplus-slim-payment');

        if (is_wp_error($response)) {
            $this->debug_log('generate_hosted_page FAILED: ' . $response->get_error_message());
            return $response;
        }

        $raw_body = wp_remote_retrieve_body($response);

        $body = json_decode($raw_body, true);

        if (!isset($body['data']['hosted_fields_uuid'])) {
            $error = $body['results']['description'] ?? 'Missing hosted_fields_uuid';
            $this->debug_log('generate_hosted_page REJECTED: ' . $error);
            return new WP_Error('api_rejected', $error);
        }

        $hosted_data = [
            'hosted_fields_uuid' => $body['data']['hosted_fields_uuid'],
            'page_request_uid'   => $body['data']['page_request_uid'] ?? '',
            'payment_page_uid'   => $this->payment_page_uid,
            'origin'             => $this->is_sandbox
                ? 'https://restapidev.payplus.co.il'
                : 'https://restapi.payplus.co.il',
        ];

        $this->log_payment(
            'generate_hosted_page success | pruid=' . $hosted_data['page_request_uid']
            . ($order ? '' : ' | cart, no order yet'),
            'info',
            $order ? $order->get_id() : null
        );

        if ($order) {
            $order->update_meta_data('_payplus_slim_payload', wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->remember_page_request_uid($order, (string) $hosted_data['page_request_uid']);
            if (class_exists('WC_PayPlus_Slim_Invoice')) {
                WC_PayPlus_Slim_Invoice::persist_charge_context($order, $payload);
            }
            $order->save();
        }

        if ($session) {
            $session->set('payplus_slim_page_request_uid', $hosted_data['page_request_uid']);
            $session->set('payplus_slim_hosted_full', $hosted_data);
            $session->set('payplus_slim_hosted_target', $key);
        }

        $cached_result = $hosted_data;
        $cached_key = $key;
        return $hosted_data;
    }

    /**
     * Find an existing, unpaid order that this gateway should resume showing
     * hosted fields for — instead of generating a fresh page tied to the
     * current cart. Covers:
     * - The classic "pay for order" page (/checkout/order-pay/{id}/).
     * - Any checkout (classic or Blocks) being revisited while an order from
     *   an earlier, incomplete attempt is still awaiting payment in session.
     *
     * Without this, switching between classic and Blocks checkout mid-attempt
     * (or simply reloading) would generate an unrelated, cart-based hosted
     * page each time — leaving the actual pending order's fields/hosted page
     * out of sync (wrong amount, more_info, or missing entirely).
     */
    public function get_pending_order_for_gateway(): ?WC_Order
    {
        global $wp;

        if (function_exists('is_checkout_pay_page') && is_checkout_pay_page() && !empty($wp->query_vars['order-pay'])) {
            $order = wc_get_order(absint($wp->query_vars['order-pay']));
            if ($order && $this->order_belongs_to_gateway($order) && !$this->order_is_finalized($order)) {
                return $order;
            }
        }

        $session    = WC()->session;
        $pending_id = $session ? absint($session->get('order_awaiting_payment')) : 0;

        if ($pending_id) {
            $order = wc_get_order($pending_id);
            if (
                $order
                && $this->order_belongs_to_gateway($order)
                && !$this->order_is_finalized($order)
            ) {
                return $order;
            }
        }

        return null;
    }

    private function order_belongs_to_gateway(WC_Order $order): bool
    {
        return $order->get_payment_method() === $this->id
            && !in_array($order->get_status(), ['processing', 'completed', 'cancelled', 'refunded', 'trash'], true);
    }

    /**
     * Any Slim gateway id (main + wallet sub-gateways).
     */
    private function is_payplus_slim_order(WC_Order $order): bool
    {
        $method = (string) $order->get_payment_method();

        return $method === 'payplus-slim'
            || strpos($method, 'payplus-slim-') === 0;
    }

    /**
     * Order-scoped storefront AJAX must prove ownership via order_key,
     * checkout session, or logged-in customer match.
     *
     * @param string $order_key Sanitized order key from the nonce-checked request.
     */
    private function can_access_order_request(WC_Order $order, string $order_key = ''): bool
    {
        if ($order_key !== '' && hash_equals($order->get_order_key(), $order_key)) {
            return true;
        }

        if (function_exists('WC') && WC()->session) {
            $awaiting = absint(WC()->session->get('order_awaiting_payment'));
            if ($awaiting && $awaiting === $order->get_id()) {
                return true;
            }
        }

        $user_id = get_current_user_id();
        if ($user_id && (int) $order->get_customer_id() === $user_id) {
            return true;
        }

        return false;
    }

    /**
     * Update the hosted payment page with real order data after WC creates the order.
     */
    public function update_hosted_page(WC_Order $order): bool
    {
        $this->set_log_order_context($order->get_id());
        $session = WC()->session;
        $page_request_uid = $session ? (string) $session->get('payplus_slim_page_request_uid') : '';

        $this->debug_log('update_hosted_page: order #' . $order->get_id() . ' | active pruid=' . ($page_request_uid ?: 'EMPTY'));

        if (empty($page_request_uid)) {
            $this->debug_log('update_hosted_page: NO bound session pruid — refusing order-meta fallback');
            if ($session) {
                $session->set('payplus_slim_hosted_update_failed', true);
                $session->set('payplus_slim_hosted_updated_for_order', 0);
            }
            return false;
        }

        if ($session) {
            $session->set('payplus_slim_hosted_charge_lock', $order->get_id());
            $session->set('payplus_slim_hosted_update_failed', false);
        }

        $payload = $this->build_payload($order);
        $payload['hosted_fields'] = true;
        unset($payload['hide_other_charge_methods'], $payload['charge_default']);

        $this->log_payment(
            'update_hosted_page request | pruid=' . ($page_request_uid ?: 'EMPTY'),
            'info',
            $order->get_id()
        );

        $response = $this->api_request('PaymentPages/Update/' . $page_request_uid, $payload, 'payplus-slim-payment');

        if (is_wp_error($response)) {
            $this->debug_log('update_hosted_page FAILED: ' . $response->get_error_message());
            if ($session) {
                $session->set('payplus_slim_hosted_update_failed', true);
                $session->set('payplus_slim_hosted_updated_for_order', 0);
            }
            $this->invalidate_hosted_session_page();
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $status = $body['results']['status'] ?? '';

        if ($status !== 'success') {
            $this->debug_log('update_hosted_page REJECTED: ' . ($body['results']['description'] ?? 'unknown'));
            if ($session) {
                $session->set('payplus_slim_hosted_update_failed', true);
                $session->set('payplus_slim_hosted_updated_for_order', 0);
            }
            $this->invalidate_hosted_session_page();
            return false;
        }

        $this->log_payment('update_hosted_page success | pruid=' . $page_request_uid, 'info', $order->get_id());
        $order->update_meta_data('_payplus_slim_payload', wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->remember_page_request_uid($order, $page_request_uid);
        if (class_exists('WC_PayPlus_Slim_Invoice')) {
            WC_PayPlus_Slim_Invoice::persist_charge_context($order, $payload);
        }
        $order->save();

        if ($session) {
            // The same browser-mounted page is now order-owned. Updating the
            // cache target prevents a later Blocks settings request/reload from
            // generating a replacement page between order creation and charge.
            $session->set('payplus_slim_page_request_uid', $page_request_uid);
            $session->set('payplus_slim_hosted_target', 'order_' . $order->get_id());
            $session->set('payplus_slim_hosted_updated_for_order', $order->get_id());
            $session->set('payplus_slim_hosted_verified_more_info', (string) ($payload['more_info'] ?? ''));
            $session->set('payplus_slim_hosted_verified_amount', isset($payload['amount']) ? round((float) $payload['amount'], 2) : '');
            $session->set('payplus_slim_hosted_update_failed', false);
            $session->set('payplus_slim_hosted_charge_lock', $order->get_id());
        }

        return true;
    }

    /**
     * Record a payment page this plugin created (or bound) for the order. Only
     * pages in this history may later be verified with PayPlus for the order.
     */
    private function remember_page_request_uid(WC_Order $order, string $page_request_uid): void
    {
        $page_request_uid = sanitize_text_field($page_request_uid);
        if ($page_request_uid === '') {
            return;
        }

        $history   = $order->get_meta('_payplus_slim_pruid_history');
        $history   = is_array($history) ? $history : [];
        $history   = array_values(array_diff($history, [$page_request_uid]));
        $history[] = $page_request_uid;

        $order->update_meta_data('_payplus_slim_pruid_history', array_slice($history, -20));
        $order->update_meta_data('_payplus_slim_page_request_uid', $page_request_uid);
    }

    private function page_request_uid_belongs_to_order(WC_Order $order, string $page_request_uid): bool
    {
        if ($page_request_uid === '') {
            return false;
        }

        $history = $order->get_meta('_payplus_slim_pruid_history');
        if (is_array($history) && in_array($page_request_uid, $history, true)) {
            return true;
        }

        // Orders created before the history existed: the server-stored page only.
        $current = (string) $order->get_meta('_payplus_slim_page_request_uid');

        return $current !== '' && hash_equals($current, $page_request_uid);
    }

    /**
     * 8.2.5: more_info must be this WooCommerce order id, not a cart hash.
     */
    public function more_info_matches_order($more_info, $order_id): bool
    {
        if (!is_numeric($more_info) || !is_numeric($order_id)) {
            return false;
        }

        $from_more  = absint($more_info);
        $from_order = absint($order_id);

        return $from_more > 0 && $from_order > 0 && $from_more === $from_order;
    }

    /**
     * 8.2.5: do not charge a cart-total page against a different order total.
     */
    public function hosted_amount_matches_order($payload_amount, $order): bool
    {
        if (!$order instanceof WC_Order) {
            return false;
        }
        if ($payload_amount === null || $payload_amount === '') {
            return false;
        }

        $page_amount = round((float) $payload_amount, 2);
        $order_total = round((float) $order->get_total('edit'), 2);
        if ($page_amount <= 0 && $order_total <= 0) {
            return true;
        }

        return abs($page_amount - $order_total) < 0.02;
    }

    public function hosted_page_is_ready_for_order(WC_Order $order): bool
    {
        $session = WC()->session;
        if (!$session) {
            return false;
        }

        if ($session->get('payplus_slim_hosted_update_failed')) {
            return false;
        }

        $order_id = $order->get_id();
        $verified = absint($session->get('payplus_slim_hosted_updated_for_order'));
        $more_info = $session->get('payplus_slim_hosted_verified_more_info');
        $amount    = $session->get('payplus_slim_hosted_verified_amount');

        return $verified === $order_id
            && $this->more_info_matches_order($more_info, $order_id)
            && $this->hosted_amount_matches_order($amount, $order);
    }

    /**
     * JS polls this after Place Order so SubmitPayment only runs on a page
     * bound to this order id and amount (8.2.5 wait-and-submit).
     */
    public function ajax_hosted_ready(): void
    {
        check_ajax_referer('payplus_slim_hosted_confirm', 'nonce');

        $order_id  = isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0;
        $order_key = isset($_REQUEST['order_key']) ? sanitize_text_field(wp_unslash($_REQUEST['order_key'])) : '';
        $order     = $order_id ? wc_get_order($order_id) : null;
        if (!$order instanceof WC_Order || !$this->can_access_order_request($order, $order_key)) {
            wp_send_json_success([
                'can_submit'     => false,
                'amount_matches' => false,
            ]);
        }

        $session   = WC()->session;
        $more_info = $session ? (string) $session->get('payplus_slim_hosted_verified_more_info') : '';
        $amount    = $session ? $session->get('payplus_slim_hosted_verified_amount') : '';
        $ready     = $this->hosted_page_is_ready_for_order($order);

        wp_send_json_success([
            'can_submit'        => $ready,
            'more_info'         => $more_info,
            'expected_order_id' => $order_id,
            'expected_amount'   => round((float) $order->get_total('edit'), 2),
            'page_amount'       => $amount,
            'amount_matches'    => $this->hosted_amount_matches_order($amount, $order),
        ]);
    }

    /**
     * AJAX handler: confirm hosted fields payment after SDK charge completes.
     */
    public function confirm_hosted_payment(): void
    {
        check_ajax_referer('payplus_slim_hosted_confirm', 'nonce');

        $raw_order_id = isset($_POST['order_id'])
            ? sanitize_text_field(wp_unslash($_POST['order_id']))
            : '';
        $order_id = absint($raw_order_id);
        $page_request_uid = isset($_POST['page_request_uid'])
            ? sanitize_text_field(wp_unslash($_POST['page_request_uid']))
            : '';
        $transaction_uid = isset($_POST['transaction_uid'])
            ? sanitize_text_field(wp_unslash($_POST['transaction_uid']))
            : '';
        $order_key = isset($_REQUEST['order_key']) ? sanitize_text_field(wp_unslash($_REQUEST['order_key'])) : '';
        $this->debug_log(
            'confirm_hosted_payment: raw_order_id="' . $raw_order_id . '" parsed=' . $order_id
            . ' charged_pruid=' . ($page_request_uid ?: 'EMPTY')
        );

        if (!$order_id) {
            $this->debug_log('confirm_hosted_payment: MISSING order ID!');
            wp_send_json_error(['message' => 'Missing order ID'], 400);
        }

        $this->set_log_order_context($order_id);

        $order = wc_get_order($order_id);
        if (!$order || !$this->can_access_order_request($order, $order_key) || !$this->is_payplus_slim_order($order)) {
            $this->log_payment('confirm_hosted_payment failed | order access denied', 'error', $order_id);
            wp_send_json_error(['message' => 'Order not found'], 403);
        }

        $this->log_payment_page_response(
            $order_id,
            'hosted_confirm',
            'received',
            [
                'page_request_uid' => $page_request_uid,
                'transaction_uid'  => $transaction_uid,
            ]
        );

        $this->log_payment(
            sprintf(
                'confirm_hosted_payment started | page_request_uid=%1$s | transaction_uid=%2$s | status=%3$s',
                $page_request_uid ?: 'empty',
                $transaction_uid ?: 'empty',
                $order->get_status()
            ),
            'info',
            $order_id
        );

        if ($this->order_is_finalized($order)) {
            $this->log_payment_page_response($order_id, 'hosted_confirm', 'success', [
                'reason' => 'order already finalized',
            ]);
            $this->log_payment('confirm_hosted_payment skipped IPN | order already finalized', 'info', $order_id);
            $this->finalize_session();
            wp_send_json_success([
                'redirect' => $order->get_checkout_order_received_url(),
            ]);
            return;
        }

        // The browser says which page it charged, but the request is customer
        // controlled: only a page created for this order may be verified, and
        // the transaction itself is always read back from PayPlus.
        if ($page_request_uid !== '') {
            if ($this->page_request_uid_belongs_to_order($order, $page_request_uid)) {
                $this->remember_page_request_uid($order, $page_request_uid);
                $order->save();
            } else {
                $this->log_payment(
                    'confirm_hosted_payment ignored page_request_uid not created for this order: ' . $page_request_uid,
                    'error',
                    $order_id
                );
            }
        }

        $this->run_ipn_verification($order, 'hosted_confirm');

        // complete_order() may update a freshly loaded WC_Order instance after the
        // order cache is cleared by intermediate saves. Always re-read before
        // deciding whether confirmation succeeded. A short retry covers the
        // concurrent confirm/return race where another request holds the lock.
        $order = null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $order = wc_get_order($order_id);
            if ($order && $this->order_is_finalized($order)) {
                break;
            }
            if ($attempt < 4) {
                usleep(200000); // 200ms
            }
        }

        if ($order && $this->order_is_finalized($order)) {
            $this->log_payment_page_response($order_id, 'hosted_confirm', 'success', [
                'final_status' => $order->get_status(),
            ]);
            $this->log_payment('confirm_hosted_payment success | order finalized', 'info', $order_id);
            $this->finalize_session();
            wp_send_json_success([
                'redirect' => $order->get_checkout_order_received_url(),
            ]);
        } else {
            $this->log_payment_page_response($order_id, 'hosted_confirm', 'failed', [
                'final_status' => $order ? $order->get_status() : 'missing',
                'reason'       => 'IPN did not finalize order',
            ]);
            $this->log_payment('confirm_hosted_payment failed | IPN did not finalize order', 'error', $order_id);
            wp_send_json_error([
                'message' => __('Payment verification failed. Please contact support.', 'payplus-payment-gateway-slim'),
            ], 500);
        }
    }

    /**
     * AJAX: Update the hosted payment page with current cart data.
     * Called when cart changes (items added/removed, shipping, coupons)
     * so the server-side page amount stays in sync. Iframes stay mounted.
     */
    public function ajax_update_hosted_amount(): void
    {
        check_ajax_referer('payplus_slim_hosted_confirm', 'nonce');

        // Blocks creates the order through Store API before its
        // onCheckoutSuccess observer submits the already-mounted PayPlus
        // fields. Bind that active page to the real order first so PayPlus
        // receives more_info=<order ID> as well as the authoritative total.
        $order_id  = isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0;
        $order_key = isset($_REQUEST['order_key']) ? sanitize_text_field(wp_unslash($_REQUEST['order_key'])) : '';
        if ($order_id) {
            $order = wc_get_order($order_id);
            if (
                !$order
                || !$this->can_access_order_request($order, $order_key)
                || !$this->order_belongs_to_gateway($order)
            ) {
                wp_send_json_error(['message' => 'Invalid PayPlus order'], 403);
            }

            $this->set_log_order_context($order_id);
            $this->debug_log('ajax_update_hosted_amount: binding active page to order #' . $order_id);
            if (!$this->update_hosted_page($order)) {
                wp_send_json_error(['message' => 'Could not bind hosted page to order'], 500);
            }

            wp_send_json_success([
                'amount'   => (float) $order->get_total(),
                'order_id' => $order_id,
            ]);
        }

        // The session page is the page currently mounted in the browser. Only
        // fall back to order meta for an explicit resumed/pay-for-order flow.
        $session = WC()->session;
        $page_request_uid = $session ? $session->get('payplus_slim_page_request_uid') : '';
        $pending_order = $this->get_pending_order_for_gateway();
        if ($pending_order) {
            $this->set_log_order_context($pending_order->get_id());
        }
        if (empty($page_request_uid) && $pending_order) {
            $page_request_uid = $pending_order->get_meta('_payplus_slim_page_request_uid');
        }

        if (empty($page_request_uid)) {
            wp_send_json_error(['message' => 'No active hosted page'], 400);
        }

        $cart = WC()->cart;
        if (!$cart || $cart->is_empty()) {
            wp_send_json_error(['message' => 'Cart is empty'], 400);
        }

        $cart->calculate_totals();

        $items = [];
        $items_total = 0.0;
        $paying_vat = $this->resolve_paying_vat_for_cart($cart);
        $balance_vat = $paying_vat ? 0 : 2;

        foreach ($cart->get_cart() as $cart_item) {
            $product  = $cart_item['data'];
            $price    = round((float) wc_get_price_including_tax($product), 2);
            $quantity = $cart_item['quantity'];
            $items_total += $price * $quantity;
            $items[] = [
                'name'     => $product->get_name(),
                'quantity' => $quantity,
                'price'    => $price,
                'vat_type' => $this->resolve_product_vat_type(
                    $product instanceof WC_Product ? $product : null,
                    $paying_vat
                ),
            ];
        }

        $shipping = round((float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax(), 2);
        if ($shipping > 0) {
            $items_total += $shipping;
            $items[] = [
                'name'     => __('Shipping', 'payplus-payment-gateway-slim'),
                'quantity' => 1,
                'price'    => $shipping,
                'vat_type' => $this->resolve_cart_shipping_vat_type($cart, $paying_vat),
            ];
        }

        if ($cart->get_discount_total() > 0) {
            $discount = round((float) $cart->get_discount_total() + (float) $cart->get_discount_tax(), 2);
            $items_total -= $discount;
            // PayPlus validates amount against the sum of item prices.
            // Coupon lines must use a negative price (same as the main plugin),
            // not discount_type/discount_value on a positive line.
            $items[] = [
                'name'     => __('Discount', 'payplus-payment-gateway-slim'),
                'quantity' => 1,
                'price'    => -1 * $discount,
                'vat_type' => $balance_vat,
            ];
        }

        $amount = round($items_total, 2);

        $this->debug_log('ajax_update_hosted_amount: pruid=' . $page_request_uid . ' | new amount=' . $amount);

        $checkout = WC()->checkout();
        $nonce = wp_create_nonce('payplus_slim_return');
        $payload = [
            'payment_page_uid' => $this->payment_page_uid,
            'charge_method'    => $this->charge_method,
            'currency_code'    => get_woocommerce_currency(),
            'refURL_success'   => add_query_arg([
                'wc-api'   => 'payplus_slim_gateway',
                '_wpnonce' => $nonce,
            ], home_url('/')),
            'refURL_failure'   => wc_get_checkout_url(),
            'refURL_callback'  => add_query_arg('wc-api', 'payplus_slim_callback', home_url('/')),
            'refURL_cancel'    => wc_get_checkout_url(),
            'refURL_origin'    => site_url(),
            'amount'           => $amount,
            'more_info'        => $pending_order
                ? (string) $pending_order->get_id()
                : 'cart_' . substr(md5(wp_json_encode($cart->get_cart_contents())), 0, 8),
            'customer'         => [
                'customer_name' => trim(
                    (string) $checkout->get_value('billing_first_name')
                    . ' '
                    . (string) $checkout->get_value('billing_last_name')
                ) ?: 'Guest',
                'email' => (string) $checkout->get_value('billing_email'),
                'phone' => (string) $checkout->get_value('billing_phone'),
            ],
            'items'            => $items,
            'hosted_fields'    => true,
            'create_token'     => true,
        ];
        $this->apply_paying_vat_to_payload($payload, $paying_vat);

        $this->log_payment(
            'ajax_update_hosted_amount request | pruid=' . $page_request_uid . ' | amount=' . $amount,
            'info',
            $pending_order ? $pending_order->get_id() : null
        );

        $response = $this->api_request('PaymentPages/Update/' . $page_request_uid, $payload, 'payplus-slim-payment');

        if (is_wp_error($response)) {
            $this->debug_log('ajax_update_hosted_amount FAILED: ' . $response->get_error_message());
            wp_send_json_error(['message' => $response->get_error_message()], 500);
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $status = $body['results']['status'] ?? '';

        if ($status !== 'success') {
            $error_desc = $body['results']['description'] ?? 'Update failed';
            $this->debug_log('ajax_update_hosted_amount REJECTED: ' . $error_desc);
            wp_send_json_error(['message' => $error_desc, 'code' => $body['results']['error_code'] ?? 0], 422);
        }

        $this->debug_log('ajax_update_hosted_amount OK: amount=' . $amount . ' synced to pruid=' . $page_request_uid);
        $this->log_payment('ajax_update_hosted_amount success | amount=' . $amount . ' | pruid=' . $page_request_uid, 'info', $pending_order ? $pending_order->get_id() : null);
        wp_send_json_success(['amount' => $amount]);
    }

    /**
     * AJAX: Regenerate a fresh hosted payment page.
     * Called after block-double-transactions or page-expired errors.
     * Returns new UUIDs so the frontend can re-init the SDK.
     */
    public function ajax_regenerate_hosted(): void
    {
        check_ajax_referer('payplus_slim_hosted_confirm', 'nonce');

        $this->invalidate_hosted_session_page();

        $order       = $this->get_pending_order_for_gateway();
        $hosted_data = $this->generate_hosted_page($order);

        if (is_wp_error($hosted_data)) {
            wp_send_json_error(['message' => $hosted_data->get_error_message()], 500);
        }

        $cart_total = WC()->cart ? WC()->cart->get_total('') : 0;

        wp_send_json_success([
            'hosted_fields_uuid' => $hosted_data['hosted_fields_uuid'],
            'page_request_uid'   => $hosted_data['page_request_uid'],
            'origin'             => $hosted_data['origin'],
            'amount'             => $cart_total,
        ]);
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    /**
     * Public accessor for blocks integration to generate a payment link.
     *
     * @return string|WP_Error
     */
    public function get_payment_link_for_order(WC_Order $order)
    {
        return $this->generate_payment_link($order);
    }

    public function get_payment_url_meta_key(): string
    {
        return '_payplus_slim_payment_url';
    }

    protected function get_default_charge_method(): string
    {
        return 'credit-card';
    }

    protected function should_hide_other_charge_methods(): bool
    {
        return $this->hide_other_charge_methods;
    }

    /**
     * Generate payment page link via the PayPlus API.
     *
     * @return string|WP_Error Payment page URL or error.
     */
    private function generate_payment_link(WC_Order $order)
    {
        $order_id = $order->get_id();
        $this->set_log_order_context($order_id);
        $payload  = $this->build_payload($order);

        $this->log_payment('generate_payment_link request | ' . $this->describe_order_for_log($order), 'info', $order_id);

        $response = $this->api_request('PaymentPages/generateLink', $payload, 'payplus-slim-payment');

        if (is_wp_error($response)) {
            $this->log_payment('generate_payment_link failed: ' . $response->get_error_message(), 'error', $order_id);
            return new WP_Error('api_error', __('Could not connect to payment provider.', 'payplus-payment-gateway-slim'));
        }

        $body = json_decode(wp_remote_retrieve_body($response), false);

        if (!isset($body->data->payment_page_link)) {
            $error_desc = $body->results->description ?? 'Unknown error';
            $this->log_payment('generate_payment_link rejected: ' . $error_desc, 'error', $order_id);
            return new WP_Error('api_rejected', $error_desc);
        }

        $order->update_meta_data('_payplus_slim_payload', wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->remember_page_request_uid($order, (string) ($body->data->page_request_uid ?? ''));
        if (class_exists('WC_PayPlus_Slim_Invoice')) {
            WC_PayPlus_Slim_Invoice::persist_charge_context($order, $payload);
        }
        $order->save();

        $this->log_payment(
            sprintf(
                'generate_payment_link success | pruid=%1$s | payment_url=%2$s',
                $body->data->page_request_uid ?? '',
                $body->data->payment_page_link
            ),
            'info',
            $order_id
        );

        return $body->data->payment_page_link;
    }

    private function build_payload(WC_Order $order): array
    {
        $lang    = explode('_', get_locale());
        $nonce   = wp_create_nonce('payplus_slim_return');
        $success = add_query_arg([
            'wc-api'           => 'payplus_slim_gateway',
            '_wpnonce'         => $nonce,
            'success_order_id' => $order->get_id(),
            'key'              => $order->get_order_key(),
        ], home_url('/'));

        $callback = add_query_arg('wc-api', 'payplus_slim_callback', home_url('/'));

        $payload = [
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
            'hide_other_charge_methods' => $this->should_hide_other_charge_methods(),
            'charge_default'            => $this->get_default_charge_method(),
        ];

        $this->apply_paying_vat_to_payload($payload, $this->resolve_paying_vat($order));

        return $payload;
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
        $items       = [];
        $tax_active  = wc_tax_enabled();
        $items_total = 0.0;
        $paying_vat  = $this->resolve_paying_vat($order);
        $balance_vat = $paying_vat ? 0 : 2;

        foreach ($order->get_items(['line_item', 'fee']) as $item) {
            $name     = wp_strip_all_tags($item->get_name());
            $quantity = max(1, $item->get_quantity());

            if ($item instanceof WC_Order_Item_Fee) {
                $price    = round((float) $item->get_total() + (float) $item->get_total_tax(), 2);
                $vat_type = $this->resolve_fee_vat_type($item, $paying_vat);
            } else {
                $price    = round((float) $order->get_item_subtotal($item, $tax_active), 2);
                $product  = method_exists($item, 'get_product') ? $item->get_product() : null;
                $vat_type = $this->resolve_product_vat_type($product instanceof WC_Product ? $product : null, $paying_vat);
            }

            $items_total += $price * $quantity;

            $items[] = [
                'name'     => $name,
                'quantity' => $quantity,
                'price'    => $price,
                'vat_type' => $vat_type,
            ];
        }

        $shipping = round((float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), 2);
        if ($shipping > 0) {
            $items_total += $shipping;
            $items[] = [
                'name'     => $order->get_shipping_method() ?: __('Shipping', 'payplus-payment-gateway-slim'),
                'quantity' => 1,
                'price'    => $shipping,
                'vat_type' => $this->resolve_shipping_vat_type($order, $paying_vat),
            ];
        }

        $order_total = round((float) $order->get_total(), 2);
        $diff        = round($items_total - $order_total, 2);

        if ($diff > 0.01) {
            // Negative price so item sum equals order total (PayPlus validation).
            $items[] = [
                'name'     => __('Discount', 'payplus-payment-gateway-slim'),
                'quantity' => 1,
                'price'    => -1 * $diff,
                'vat_type' => $balance_vat,
            ];
        } elseif ($diff < -0.01) {
            $items[] = [
                'name'     => __('Adjustment', 'payplus-payment-gateway-slim'),
                'quantity' => 1,
                'price'    => abs($diff),
                'vat_type' => $balance_vat,
            ];
        }

        return $items;
    }

    /**
     * Set paying_vat (and vat_percentage when WC tax is off + fallback) on the
     * payment-page payload for PayPlus remote invoicing.
     *
     * @param array<string, mixed> $payload
     */
    private function apply_paying_vat_to_payload(array &$payload, bool $paying_vat): void
    {
        $payload['paying_vat'] = $paying_vat;

        if ($paying_vat && $this->should_send_fallback_vat_percentage()) {
            $payload['vat_percentage'] = $this->fallback_vat_percentage;
        }
    }

    /**
     * Whether to send vat_percentage (WC tax off + fallback enabled).
     */
    private function should_send_fallback_vat_percentage(): bool
    {
        return !wc_tax_enabled()
            && $this->fallback_vat_enabled
            && $this->paying_vat !== 'no';
    }

    /**
     * Determine paying_vat for the payment-page payload.
     * Do not pass: never. Pass: WC tax when enabled, else optional fallback.
     */
    private function resolve_paying_vat(WC_Order $order): bool
    {
        switch ($this->paying_vat) {
            case 'no':
                return false;

            case 'il_only':
                if (strtoupper($order->get_billing_country()) !== 'IL') {
                    return false;
                }
                if (wc_tax_enabled()) {
                    return true;
                }
                return $this->fallback_vat_enabled;

            case 'yes':
            default:
                if (wc_tax_enabled()) {
                    return (float) $order->get_total_tax() > 0;
                }
                return $this->fallback_vat_enabled;
        }
    }

    /**
     * Cart-stage paying_vat (hosted fields before an order exists).
     */
    private function resolve_paying_vat_for_cart(WC_Cart $cart): bool
    {
        switch ($this->paying_vat) {
            case 'no':
                return false;

            case 'il_only':
                $country = WC()->customer ? WC()->customer->get_billing_country() : '';
                if (strtoupper((string) $country) !== 'IL') {
                    return false;
                }
                if (wc_tax_enabled()) {
                    return true;
                }
                return $this->fallback_vat_enabled;

            case 'yes':
            default:
                if (wc_tax_enabled()) {
                    return (float) $cart->get_total_tax() > 0;
                }
                return $this->fallback_vat_enabled;
        }
    }

    /**
     * PayPlus vat_type: 0 = included, 1 = exclusive, 2 = exempt/none.
     * When WC tax is off and fallback VAT is active, mark lines as included (0)
     * so PayPlus remote invoicing can split VAT without changing charge totals.
     */
    private function resolve_product_vat_type(?WC_Product $product, bool $paying_vat): int
    {
        if (!$paying_vat) {
            return 2;
        }

        if (!wc_tax_enabled()) {
            if (!$product) {
                return 0;
            }
            return $product->get_tax_status() === 'none' ? 2 : 0;
        }

        if (!$product) {
            return wc_prices_include_tax() ? 0 : 1;
        }

        $status = $product->get_tax_status();
        if ($status === 'none') {
            return 2;
        }

        return wc_prices_include_tax() && $status === 'taxable' ? 0 : 1;
    }

    private function resolve_fee_vat_type(WC_Order_Item_Fee $item, bool $paying_vat): int
    {
        if (!$paying_vat) {
            return 2;
        }

        if (!wc_tax_enabled()) {
            return 0;
        }

        if ((float) $item->get_total_tax() > 0) {
            return wc_prices_include_tax() ? 0 : 1;
        }

        return 2;
    }

    private function resolve_shipping_vat_type(WC_Order $order, bool $paying_vat): int
    {
        if (!$paying_vat) {
            return 2;
        }

        if (!wc_tax_enabled()) {
            return 0;
        }

        // Price is sent tax-inclusive; mark included when shipping tax was charged.
        return (float) $order->get_shipping_tax() > 0 ? 0 : 2;
    }

    private function resolve_cart_shipping_vat_type(WC_Cart $cart, bool $paying_vat): int
    {
        if (!$paying_vat) {
            return 2;
        }

        if (!wc_tax_enabled()) {
            return 0;
        }

        return (float) $cart->get_shipping_tax() > 0 ? 0 : 2;
    }

    /**
     * Return-URL fields are customer controlled. They only select which of this
     * order's own pages to verify; status and transaction data come from IPN.
     */
    private function process_successful_return(WC_Order $order, string $page_request_uid): void
    {
        if ($page_request_uid !== '') {
            if ($this->page_request_uid_belongs_to_order($order, $page_request_uid)) {
                $this->remember_page_request_uid($order, $page_request_uid);
                $order->save();
            } else {
                $this->log_payment(
                    'Return ignored page_request_uid not created for this order: ' . $page_request_uid,
                    'error',
                    $order->get_id()
                );
            }
        }

        $this->run_ipn_verification($order, 'return');
    }

    private function run_ipn_verification(WC_Order $order, string $trigger = 'unknown'): void
    {
        $order_id         = $order->get_id();
        $this->set_log_order_context($order_id);
        $transaction_uid  = $order->get_meta('_payplus_slim_transaction_uid');
        $page_request_uid = $order->get_meta('_payplus_slim_page_request_uid');
        $status_before    = $order->get_status();
        $log_source       = $trigger === 'callback' ? 'payplus-slim-callback' : 'payplus-slim-payment';

        $this->log_to_source(
            $log_source,
            sprintf(
                'IPN verification started | trigger=%1$s | status_before=%2$s | page_request_uid=%3$s | transaction_uid=%4$s',
                $trigger,
                $status_before,
                $page_request_uid ?: 'empty',
                $transaction_uid ?: 'empty'
            ),
            'info',
            $order_id
        );

        $ipn_payload = ['related_transaction' => true];

        if (!empty($page_request_uid)) {
            $ipn_payload['payment_request_uid'] = $page_request_uid;
        } elseif (!empty($transaction_uid)) {
            $ipn_payload['transaction_uid'] = $transaction_uid;
        } else {
            $ipn_payload['more_info'] = (string) $order_id;
        }

        $response = $this->api_request('PaymentPages/ipn', $ipn_payload, $log_source);

        if (is_wp_error($response)) {
            $this->log_to_source($log_source, 'IPN verify failed: ' . $response->get_error_message(), 'error', $order_id);
            $order->add_order_note(__('PayPlus IPN verification failed — manual review needed.', 'payplus-payment-gateway-slim'));
            $order->update_status('on-hold');
            $order->save();
            $this->log_to_source(
                $log_source,
                sprintf('IPN verification placed order on hold | status_after=%s', $order->get_status()),
                'error',
                $order_id
            );
            return;
        }

        $body = json_decode(wp_remote_retrieve_body($response), false);

        if (
            isset($body->results->status, $body->data->status_code)
            && $body->results->status === 'success'
            && $body->data->status_code === '000'
        ) {
            // A paid transaction of another order must never complete this one.
            $ipn_more_info = isset($body->data->more_info) ? (string) $body->data->more_info : '';
            if (!$this->more_info_matches_order($ipn_more_info, $order_id)) {
                $this->log_to_source(
                    $log_source,
                    'IPN rejected: transaction belongs to more_info=' . sanitize_text_field($ipn_more_info ?: 'empty') . ', not this order',
                    'error',
                    $order_id
                );
                $order->add_order_note(__('PayPlus: the payment check returned a transaction that belongs to a different order. The order was not changed.', 'payplus-payment-gateway-slim'));
                $order->save();
                return;
            }

            $ipn_currency = isset($body->data->currency) ? strtoupper((string) $body->data->currency) : '';
            if ($ipn_currency !== '' && $ipn_currency !== strtoupper($order->get_currency())) {
                $this->log_to_source(
                    $log_source,
                    'IPN rejected: currency ' . sanitize_text_field($ipn_currency) . ' does not match order currency ' . $order->get_currency(),
                    'error',
                    $order_id
                );
                $order->add_order_note(__('PayPlus payment currency does not match the order. Manual review required.', 'payplus-payment-gateway-slim'));
                $order->save();
                return;
            }

            $paid_amount  = isset($body->data->amount) ? (float) $body->data->amount : -1.0;
            $order_amount = (float) $order->get_total();
            if ($paid_amount < 0 || abs($paid_amount - $order_amount) > 0.01) {
                $this->log_to_source(
                    $log_source,
                    "IPN amount mismatch: paid={$paid_amount}, expected={$order_amount}",
                    'error',
                    $order_id
                );
                $order->add_order_note(
                    sprintf(
                        /* translators: 1: paid amount, 2: expected order amount */
                        __('PayPlus payment amount mismatch. Paid: %1$s; expected: %2$s. Manual review required.', 'payplus-payment-gateway-slim'),
                        $paid_amount,
                        $order_amount
                    )
                );
                $order->save();
                $this->log_to_source(
                    $log_source,
                    sprintf('IPN verification left order unchanged | status_after=%s', $order->get_status()),
                    'error',
                    $order_id
                );
                return;
            }

            $this->log_to_source($log_source, 'IPN verified', 'info', $order_id);
            $this->save_ipn_meta($order, $body->data);
            $this->complete_order($order, $body->data, $trigger);

            // Prefer the persisted status — complete_order may have worked on a
            // reloaded order instance after cache invalidation.
            $order_after = wc_get_order($order_id);
            $this->log_to_source(
                $log_source,
                sprintf(
                    'IPN verification completed | status_before=%1$s | status_after=%2$s',
                    $status_before,
                    $order_after ? $order_after->get_status() : 'missing'
                ),
                'info',
                $order_id
            );
            return;
        }

        $error = $body->results->description ?? 'Unknown';
        $this->log_to_source($log_source, 'IPN rejected: ' . $error, 'error', $order_id);
        $order->add_order_note(__('PayPlus IPN rejected: ', 'payplus-payment-gateway-slim') . $error);
        $order->save();

        // PayPlus found this order's transaction and it failed (not "page not found").
        if (
            isset($body->data->status_code)
            && (string) $body->data->status_code !== '000'
            && $this->more_info_matches_order($body->data->more_info ?? '', $order_id)
        ) {
            $this->apply_failure_status(
                $order,
                /* translators: %s: PayPlus status description */
                sprintf(__('PayPlus reported a failed transaction: %s', 'payplus-payment-gateway-slim'), sanitize_text_field((string) ($body->data->status_description ?? $error)))
            );
        }
        $this->log_to_source(
            $log_source,
            sprintf('IPN verification rejected | status_after=%s', $order->get_status()),
            'error',
            $order_id
        );
    }

    private function save_ipn_meta(WC_Order $order, object $data): void
    {
        $fields = ['transaction_uid', 'number', 'type', 'four_digits', 'brand_name', 'expiry_month', 'expiry_year', 'amount', 'method'];

        foreach ($fields as $field) {
            if (isset($data->$field) && is_scalar($data->$field)) {
                $order->update_meta_data('_payplus_slim_' . $field, sanitize_text_field((string) $data->$field));
            }
        }

        $method = $data->method ?? $data->alternative_method_name ?? '';
        if ($method !== '') {
            $order->update_meta_data('_payplus_slim_method', sanitize_text_field((string) $method));
            $this->sync_payment_method_with_paid_method($order, sanitize_key((string) $method));
        }

        if (!empty($data->page_request_uid)) {
            $this->remember_page_request_uid($order, (string) $data->page_request_uid);
        }

        $order->update_meta_data(
            '_payplus_slim_response',
            wp_json_encode(
                map_deep((array) $data, static function ($value) {
                    return is_string($value) ? sanitize_text_field($value) : $value;
                }),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            )
        );

        if (isset($data->transaction_uid) && is_scalar($data->transaction_uid)) {
            $order->set_transaction_id(sanitize_text_field((string) $data->transaction_uid));
        }

        $order->save();
    }

    /**
     * Before 1.2.1 choosing Authorization switched Successful Order Status to
     * On Hold. Authorizations are now always On Hold and that setting applies
     * to charges and captures, so restore the default once.
     */
    private function maybe_migrate_status_settings(): void
    {
        if (get_option('payplus_slim_status_settings_migrated') === '1') {
            return;
        }

        if (
            ($this->settings['transaction_type'] ?? '1') === '2'
            && ($this->settings['successful_order_status'] ?? '') === 'on-hold'
        ) {
            $this->settings['successful_order_status'] = 'processing';
            update_option($this->get_option_key(), $this->settings, 'yes');
        }

        update_option('payplus_slim_status_settings_migrated', '1', true);
    }

    /**
     * "Default Woo" plus every registered WooCommerce status, keyed without the
     * wc- prefix so earlier saved values (processing / completed / on-hold) stay valid.
     *
     * @return array<string, string>
     */
    private function get_order_status_setting_options(): array
    {
        $options = ['default-woo' => __('Default Woo', 'payplus-payment-gateway-slim')];
        foreach (wc_get_order_statuses() as $status => $label) {
            $options[$this->normalize_order_status_setting($status)] = $label;
        }

        return $options;
    }

    private function normalize_order_status_setting(string $status): string
    {
        $status = sanitize_key($status);
        if ($status === '' || $status === 'default-woo') {
            return 'default-woo';
        }

        return strpos($status, 'wc-') === 0 ? substr($status, 3) : $status;
    }

    /**
     * Failure Order Status for a transaction PayPlus reported as declined/failed.
     */
    private function apply_failure_status(WC_Order $order, string $reason): void
    {
        if ($this->failure_status === 'default-woo' || $this->order_is_finalized($order)) {
            return;
        }
        if (!$order->has_status(['pending', 'failed', 'on-hold']) || $order->has_status($this->failure_status)) {
            return;
        }

        $order->update_status($this->failure_status, $reason);
    }

    /**
     * The PayPlus page can be paid with a different method than the one chosen
     * at checkout (e.g. opened as Google Pay, paid by card).
     */
    private function sync_payment_method_with_paid_method(WC_Order $order, string $paid_method): void
    {
        if ($paid_method === '' || !$this->is_payplus_slim_order($order)) {
            return;
        }

        $by_method = [
            'google-pay' => 'payplus-slim-google-pay',
            'apple-pay'  => 'payplus-slim-apple-pay',
        ];
        $target = $by_method[$paid_method] ?? 'payplus-slim';
        if ($order->get_payment_method() === $target) {
            return;
        }

        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        if (empty($gateways[$target])) {
            return;
        }

        $order->set_payment_method($gateways[$target]);
        $order->add_order_note(
            sprintf(
                /* translators: %s: payment method title */
                __('Payment method updated to %s (the method used on the PayPlus page).', 'payplus-payment-gateway-slim'),
                $gateways[$target]->get_title()
            )
        );
    }

    /**
     * Settings rules for a successful charge (checkout or admin J5 capture).
     * Payment Completed and Successful Order Status are independent.
     */
    private function apply_successful_charge(WC_Order $order, string $txn_id, string $note, bool $is_capture = false): void
    {
        if ($this->fire_payment_complete) {
            $order->payment_complete($txn_id);
        }

        if ($txn_id !== '' && $order->get_transaction_id() !== $txn_id) {
            $order->set_transaction_id($txn_id);
        }

        $order->add_order_note($note);

        $target_status = $this->successful_status;
        $paid_default  = $order->needs_processing() ? 'processing' : 'completed';
        if ($target_status === 'default-woo' && !$this->fire_payment_complete) {
            // Nothing else marks the order paid: use the status payment_complete() would set.
            $target_status = $paid_default;
        }
        // A captured authorization is already On Hold; an unpaid status would undo the charge.
        if ($is_capture && in_array($target_status, ['on-hold', 'pending', 'failed', 'cancelled'], true)) {
            $target_status = $paid_default;
        }

        if ($target_status !== 'default-woo' && !$order->has_status($target_status)) {
            $order->update_status($target_status, $note);
        }
    }

    /**
     * A J5 authorization that has not been captured yet.
     */
    public function can_capture_authorization(WC_Order $order): bool
    {
        return $this->is_payplus_slim_order($order)
            && in_array(strtolower((string) $order->get_meta('_payplus_slim_type')), ['approval', 'check'], true)
            && (string) $order->get_meta('_payplus_slim_transaction_uid') !== ''
            && (string) $order->get_meta('_payplus_slim_captured_amount') === ''
            && !$order->has_status(['cancelled', 'refunded', 'failed', 'trash']);
    }

    /**
     * Admin: charge (capture) a J5 authorization on PayPlus, then apply the
     * Successful Order Status / Payment Completed rules.
     */
    public function ajax_capture_authorization(): void
    {
        check_ajax_referer('payplus_slim_capture', 'nonce');

        if (!current_user_can('edit_shop_orders')) {
            wp_send_json_error(['message' => __('You do not have permission to edit orders.', 'payplus-payment-gateway-slim')], 403);
        }

        $order_id = isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0;
        $order    = $order_id ? wc_get_order($order_id) : null;
        if (!$order instanceof WC_Order || !$this->can_capture_authorization($order)) {
            wp_send_json_error(['message' => __('This order has no PayPlus authorization to charge.', 'payplus-payment-gateway-slim')], 400);
        }

        $total  = round((float) $order->get_total(), 2);
        $amount = isset($_POST['amount']) ? round((float) wc_format_decimal(sanitize_text_field(wp_unslash($_POST['amount']))), 2) : $total;
        if ($amount <= 0 || $amount > $total) {
            wp_send_json_error(['message' => __('Enter an amount greater than 0 and no higher than the order total.', 'payplus-payment-gateway-slim')], 400);
        }

        $this->set_log_order_context($order_id);

        if ($this->lock_order_payment($order_id)) {
            wp_send_json_error(['message' => __('A payment for this order is already in progress. Reload the page in a moment.', 'payplus-payment-gateway-slim')], 409);
        }

        $order = $this->get_fresh_order($order_id);
        if (!$order || !$this->can_capture_authorization($order)) {
            $this->unlock_order_payment($order_id);
            wp_send_json_error(['message' => __('This authorization was already charged.', 'payplus-payment-gateway-slim')], 409);
        }

        $auth_uid = (string) $order->get_meta('_payplus_slim_transaction_uid');
        $payload  = [
            'transaction_uid' => $auth_uid,
            'amount'          => $amount,
            'more_info'       => (string) $order_id,
        ];
        if (abs($amount - $total) < 0.01) {
            $payload['items'] = $this->extract_items($order);
        }

        $this->log_payment(sprintf('J5 capture requested | amount=%1$s | auth_uid=%2$s', $amount, $auth_uid), 'info', $order_id);

        $response = $this->api_request('Transactions/ChargeByTransactionUID', $payload, 'payplus-slim-payment');
        $body     = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), false);
        $txn      = $body->data->transaction ?? null;

        if (
            !isset($body->results->status, $txn->status_code)
            || $body->results->status !== 'success'
            || (string) $txn->status_code !== '000'
        ) {
            $error = is_wp_error($response)
                ? $response->get_error_message()
                : sanitize_text_field((string) ($txn->status_description ?? $body->results->description ?? __('Charge rejected by PayPlus.', 'payplus-payment-gateway-slim')));
            $this->unlock_order_payment($order_id);
            $this->log_payment('J5 capture failed: ' . $error, 'error', $order_id);
            /* translators: %s: PayPlus error description */
            $order->add_order_note(sprintf(__('PayPlus charge of the authorization failed: %s', 'payplus-payment-gateway-slim'), $error));
            wp_send_json_error(['message' => $error], 502);
        }

        $charge_uid = sanitize_text_field((string) ($txn->uid ?? ''));
        $number     = sanitize_text_field((string) ($txn->number ?? ''));

        $order->update_meta_data('_payplus_slim_auth_transaction_uid', $auth_uid);
        $order->update_meta_data('_payplus_slim_captured_amount', (string) $amount);
        $order->update_meta_data('_payplus_slim_completion_trigger', 'admin_capture');
        $order->update_meta_data('_payplus_slim_type', 'Charge');
        if ($charge_uid !== '') {
            $order->update_meta_data('_payplus_slim_transaction_uid', $charge_uid);
        }
        if ($number !== '') {
            $order->update_meta_data('_payplus_slim_number', $number);
        }
        $order->save();

        if (!$this->store_charge_transaction($order, $charge_uid)) {
            $this->store_capture_response_fallback($order, $txn, $amount);
        }

        $note = sprintf(
            /* translators: 1: charged amount 2: PayPlus transaction number */
            __('PayPlus charged the authorization: %1$s. Transaction #%2$s', 'payplus-payment-gateway-slim'),
            wc_format_decimal($amount, 2) . ' ' . $order->get_currency(),
            $number
        );
        $this->apply_successful_charge($order, $charge_uid, $note, true);
        $order->save();
        $this->unlock_order_payment($order_id);

        $this->log_payment(sprintf('J5 capture OK | charge_uid=%1$s | status=%2$s', $charge_uid, $order->get_status()), 'info', $order_id);

        wp_send_json_success(['status' => $order->get_status()]);
    }

    /**
     * Store PayPlus's own record of the charge (type, method, card, voucher,
     * approval) so the order shows the charge, not the earlier authorization.
     */
    private function store_charge_transaction(WC_Order $order, string $charge_uid): bool
    {
        if ($charge_uid === '') {
            return false;
        }

        $response = $this->api_request(
            'PaymentPages/ipn',
            ['transaction_uid' => $charge_uid, 'related_transaction' => true],
            'payplus-slim-payment'
        );
        if (is_wp_error($response)) {
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), false);
        $data = $body->data ?? null;
        if (
            !isset($body->results->status, $data->status_code, $data->transaction_uid)
            || $body->results->status !== 'success'
            || (string) $data->status_code !== '000'
            || (string) $data->transaction_uid !== $charge_uid
            || !$this->more_info_matches_order((string) ($data->more_info ?? ''), $order->get_id())
        ) {
            return false;
        }

        $this->save_ipn_meta($order, $data);

        return true;
    }

    /**
     * PayPlus could not be asked for the charge: keep the authorization's card
     * details and overlay what the charge answer returned.
     */
    private function store_capture_response_fallback(WC_Order $order, object $txn, float $amount): void
    {
        $previous = json_decode((string) $order->get_meta('_payplus_slim_response'), true);
        $previous = is_array($previous) ? $previous : [];
        unset($previous['related_transactions']);

        $charge = array_filter(
            [
                'transaction_uid'    => $txn->uid ?? null,
                'number'             => $txn->number ?? null,
                'date'               => $txn->date ?? null,
                'status_code'        => $txn->status_code ?? null,
                'approval_num'       => $txn->approval_number ?? null,
                'voucher_num'        => $txn->voucher_number ?? null,
                'number_of_payments' => $txn->payments->number_of_payments ?? null,
            ],
            static function ($value) {
                return is_scalar($value) && (string) $value !== '';
            }
        );

        $response = array_merge($previous, $charge, [
            'type'                 => 'Charge',
            'status'               => 'approved',
            'amount'               => $amount,
            'related_transactions' => ['parent' => $previous !== [] ? [$previous] : []],
        ]);

        $order->update_meta_data(
            '_payplus_slim_response',
            wp_json_encode(
                map_deep($response, static function ($value) {
                    return is_string($value) ? sanitize_text_field($value) : $value;
                }),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            )
        );
        $order->save();
    }

    private function complete_order(WC_Order $order, object $data, string $trigger = 'unknown'): void
    {
        $type          = $data->type ?? '';
        $number        = $data->number ?? '';
        $status_before = $order->get_status();
        $log_source    = $trigger === 'callback' ? 'payplus-slim-callback' : 'payplus-slim-payment';
        $order_id      = $order->get_id();

        // Never complete an already-paid order. Take a short-lived lock so
        // concurrent return + callback cannot both pass the status check during
        // the IPN round-trip.
        if ($this->lock_order_payment($order_id)) {
            $this->log_to_source(
                $log_source,
                sprintf(
                    'Order completion skipped | trigger=%1$s | reason=payment_locked | status=%2$s',
                    $trigger,
                    $status_before
                ),
                'notice',
                $order_id
            );
            return;
        }

        $order = $this->get_fresh_order($order_id);
        if (!$order) {
            $this->unlock_order_payment($order_id);
            return;
        }

        if ($this->order_is_paid($order)) {
            $this->log_to_source(
                $log_source,
                sprintf(
                    'Order completion skipped | trigger=%1$s | reason=already_paid | status=%2$s',
                    $trigger,
                    $order->get_status()
                ),
                'notice',
                $order_id
            );
            $this->unlock_order_payment($order_id);
            return;
        }

        $status_before = $order->get_status();
        $txn_id        = isset($data->transaction_uid) ? (string) $data->transaction_uid : '';
        $note          = __('PayPlus payment confirmed. Voucher: ', 'payplus-payment-gateway-slim') . $number;

        if ($this->is_authorization_transaction($type)) {
            // Authorization (J5): never payment_complete(); always On Hold.
            if ($txn_id !== '') {
                $order->set_transaction_id($txn_id);
            }
            $order->update_status(
                'on-hold',
                __('PayPlus authorization. Voucher: ', 'payplus-payment-gateway-slim') . $number
            );
        } else {
            $this->apply_successful_charge($order, $txn_id, $note);
        }

        // First successful completion wins (return vs callback race).
        if ($order->get_meta('_payplus_slim_completion_trigger') === '') {
            $order->update_meta_data('_payplus_slim_completion_trigger', sanitize_key($trigger));
        }

        $order->save();
        $this->unlock_order_payment($order_id);

        $this->log_to_source(
            $log_source,
            sprintf(
                'Order completion applied | trigger=%1$s | type=%2$s | voucher=%3$s | status_before=%4$s | status_after=%5$s',
                $trigger,
                $type ?: 'empty',
                $number ?: 'empty',
                $status_before,
                $order->get_status()
            ),
            'info',
            $order_id
        );
    }

    /**
     * Whether the order is already in a paid WooCommerce status.
     * Matches core PayPal: wc_get_is_paid_statuses() (processing / completed by default).
     */
    private function order_is_paid(WC_Order $order): bool
    {
        return $order->has_status(wc_get_is_paid_statuses());
    }

    /**
     * Authorization (J5) responses use Approval/Check; settings charge_method=2 is
     * the fallback when the IPN type field is empty or unexpected.
     */
    private function is_authorization_transaction(string $type): bool
    {
        $type = strtolower(trim($type));
        if (in_array($type, ['approval', 'check'], true)) {
            return true;
        }
        if ($type === 'charge') {
            return false;
        }

        return $this->charge_method === 2;
    }

    /**
     * Whether payment handling for this order is finished.
     * Blocks a second return/callback from re-running completion (e.g. auth On Hold
     * being overwritten by a later Charge-style payment_complete).
     */
    private function order_is_finalized(WC_Order $order): bool
    {
        if ($this->order_is_paid($order)) {
            return true;
        }

        // Any prior successful completion (auth with custom status, etc.).
        if ($order->get_meta('_payplus_slim_completion_trigger') !== '') {
            return true;
        }

        // Legacy / race: authorized on-hold with txn evidence but no trigger meta yet.
        if (
            $order->has_status('on-hold')
            && (
                $order->get_meta('_payplus_slim_transaction_uid') !== ''
                || $order->get_transaction_id() !== ''
            )
        ) {
            return true;
        }

        return false;
    }

    /**
     * Acquire a short-lived payment lock for concurrent return + callback.
     * Uses add_option() so acquisition is atomic at the database level.
     *
     * @return bool True if the order is already locked (caller must abort).
     */
    private function lock_order_payment(int $order_id): bool
    {
        $option = 'payplus_slim_paying_' . $order_id;

        // add_option returns false when the row already exists — atomic under MySQL.
        if (!add_option($option, time(), '', 'no')) {
            $locked_at = (int) get_option($option);
            if ($locked_at && (time() - $locked_at) < (3 * MINUTE_IN_SECONDS)) {
                return true;
            }
            // Stale lock from a crashed request — take it over.
            update_option($option, time());
        }

        return false;
    }

    private function unlock_order_payment(int $order_id): void
    {
        delete_option('payplus_slim_paying_' . $order_id);
    }

    /**
     * Load the order as saved now, not the copy this request cached before taking
     * the payment lock: another request may have completed it in the meantime.
     *
     * @return WC_Order|false
     */
    private function get_fresh_order(int $order_id)
    {
        clean_post_cache($order_id);

        if (
            class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
            && class_exists('\Automattic\WooCommerce\Caches\OrderCache')
            && \Automattic\WooCommerce\Utilities\OrderUtil::orders_cache_usage_is_enabled()
        ) {
            wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($order_id);
        }

        // HPOS data caching keeps order rows in the "orders_data" group; only the data store clears it.
        $data_store = WC_Data_Store::load('order');
        if (method_exists($data_store, 'has_callable') && $data_store->has_callable('clear_cached_data')) {
            $data_store->clear_cached_data([$order_id]);
        }

        return wc_get_order($order_id);
    }

    /**
     * @param array<string, string> $input Sanitized return fields.
     */
    private function get_order_id_from_return(array $input): int
    {
        $more_info = $input['more_info'] ?? '';
        if ($more_info !== '' && is_numeric($more_info)) {
            return absint($more_info);
        }

        return absint($input['success_order_id'] ?? 0);
    }

    /**
     * Parse the PayPlus server callback (JSON body, or form-encoded body).
     *
     * The raw body is read only to verify the PayPlus HMAC signature and never
     * leaves this method: every returned field is sanitized, and nothing raw is
     * logged or stored. Callers must reject the request unless hash_valid.
     *
     * @return array{flat:array<string,string>,stored:string,body_bytes:int,hash_present:bool,hash_valid:bool}
     */
    private function parse_payplus_callback_payload(): array
    {
        $raw     = (string) file_get_contents('php://input');
        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        $flat    = [];
        $stored  = '';

        if (is_array($decoded)) {
            $decoded = map_deep($decoded, static function ($value) {
                return is_string($value) ? sanitize_text_field($value) : $value;
            });
            $stored  = (string) wp_json_encode($decoded);
        }

        if (is_array($decoded) && isset($decoded['transaction']) && is_array($decoded['transaction'])) {
            $txn  = $decoded['transaction'];
            $card = (isset($decoded['data']['card_information']) && is_array($decoded['data']['card_information']))
                ? $decoded['data']['card_information']
                : [];

            $flat = [
                'more_info'        => isset($txn['more_info']) ? (string) $txn['more_info'] : '',
                'status_code'      => isset($txn['status_code']) ? (string) $txn['status_code'] : '',
                'transaction_uid'  => isset($txn['uid']) ? (string) $txn['uid'] : '',
                'page_request_uid' => isset($txn['payment_page_request_uid']) ? (string) $txn['payment_page_request_uid'] : '',
                'type'             => isset($decoded['transaction_type'])
                    ? (string) $decoded['transaction_type']
                    : (isset($txn['type']) ? (string) $txn['type'] : ''),
                'number'           => isset($txn['number']) ? (string) $txn['number'] : '',
                'voucher_num'      => isset($txn['voucher_number']) ? (string) $txn['voucher_number'] : '',
                'approval_num'     => isset($txn['approval_number']) ? (string) $txn['approval_number'] : '',
                'amount'           => isset($txn['amount']) ? (string) $txn['amount'] : '',
                'currency'         => isset($txn['currency']) ? (string) $txn['currency'] : '',
                'four_digits'      => isset($card['four_digits']) ? (string) $card['four_digits'] : '',
                'brand_name'       => isset($card['brand_id']) ? (string) $card['brand_id'] : '',
                'expiry_month'     => isset($card['expiry_month']) ? (string) $card['expiry_month'] : '',
                'expiry_year'      => isset($card['expiry_year']) ? (string) $card['expiry_year'] : '',
            ];
        }

        // Form-encoded callbacks: read fields from the signed body only, never
        // from the query string (it is not covered by the HMAC).
        if (empty($flat) && $raw !== '') {
            $form = [];
            parse_str($raw, $form);
            $keys = ['more_info', 'status_code', 'transaction_uid', 'page_request_uid', 'type', 'number', 'four_digits', 'brand_name', 'amount', 'currency'];
            foreach ($keys as $key) {
                if (isset($form[$key]) && is_scalar($form[$key])) {
                    $flat[$key] = sanitize_text_field((string) $form[$key]);
                }
            }
        }

        $flat = array_merge(array_fill_keys(['more_info', 'status_code', 'transaction_uid', 'page_request_uid', 'type'], ''), $flat);

        $hash = isset($_SERVER['HTTP_HASH']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HASH'])) : '';
        $hash_present = $hash !== '';
        $hash_valid   = false;

        if ($hash_present && $this->secret_key !== '') {
            $expected   = base64_encode(hash_hmac('sha256', $raw, $this->secret_key, true));
            $hash_valid = hash_equals($expected, $hash);
        }

        return [
            'flat'         => $flat,
            'stored'       => $stored,
            'body_bytes'   => strlen($raw),
            'hash_present' => $hash_present,
            'hash_valid'   => $hash_valid,
        ];
    }

    /**
     * Slim always sends the WooCommerce order ID as more_info, and the IPN
     * check requires it, so a callback without one cannot belong to an order.
     *
     * @param array<string, string> $flat
     */
    private function resolve_order_id_from_callback(array $flat): int
    {
        $more_info = $flat['more_info'] ?? '';

        return ($more_info !== '' && is_numeric($more_info)) ? absint($more_info) : 0;
    }

    private function finalize_session(): void
    {
        if (WC()->cart) {
            WC()->cart->empty_cart();
        }
        if (WC()->session) {
            WC()->session->__unset('order_awaiting_payment');
            WC()->session->__unset('payplus_slim_checkout_context');
            $this->invalidate_hosted_session_page();
        }
    }

    // ─── API / Logging ───────────────────────────────────────────────────────────

    /**
     * @param array|string $payload
     * @return array|WP_Error
     */
    private function api_request(string $endpoint, $payload, string $log_source = 'payplus-slim')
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

        $order_id = $this->extract_order_id_from_payload($payload);

        $this->log_to_source($log_source, "→ POST {$endpoint}", 'info', $order_id);
        $this->log_to_source($log_source, "  Payload: {$body}", 'info', $order_id);

        $response = wp_remote_post($url, $args);

        if (is_wp_error($response)) {
            $this->log_to_source($log_source, "  Response [{$endpoint}] error: " . $response->get_error_message(), 'error', $order_id);
        } elseif ($endpoint !== 'PaymentPages/generateLink') {
            $this->log_to_source($log_source, "  Response [{$endpoint}]: " . $this->sanitize_response_for_log(wp_remote_retrieve_body($response)), 'info', $order_id);
        }

        return $response;
    }

    /**
     * PayPlus answers are JSON: log them with every string value sanitized.
     * Anything that is not JSON is logged as plain text only.
     */
    private function sanitize_response_for_log(string $body): string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $decoded = map_deep($decoded, static function ($value) {
                return is_string($value) ? sanitize_text_field($value) : $value;
            });

            return (string) wp_json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return sanitize_text_field($body);
    }

    private function log(string $message, string $level = 'info', ?int $order_id = null): void
    {
        $this->log_to_source('payplus-slim', $message, $level, $order_id);
    }

    private function log_payment(string $message, string $level = 'info', ?int $order_id = null): void
    {
        $this->log_to_source('payplus-slim-payment', $message, $level, $order_id);
    }

    private function log_callback(string $message, string $level = 'info', ?int $order_id = null): void
    {
        $this->log_to_source('payplus-slim-callback', $message, $level, $order_id);
    }

    private function log_to_source(string $source, string $message, string $level = 'info', ?int $order_id = null): void
    {
        if (!$this->logging_enabled) {
            return;
        }

        wc_get_logger()->log($level, $this->prefix_log_message($message, $order_id), ['source' => $source]);
    }

    private function set_log_order_context(?int $order_id): void
    {
        $this->log_order_context = $order_id ?: null;
    }

    /**
     * Every log line passes through here; tags from API answers or request
     * values never reach the log.
     */
    private function prefix_log_message(string $message, ?int $order_id = null): string
    {
        $message = wp_strip_all_tags($message);
        $id      = $order_id ?? $this->log_order_context;
        if (!$id) {
            return $message;
        }

        return sprintf('[order #%d] %s', $id, $message);
    }

    private function payment_response_outcome(string $status_code): string
    {
        if ($status_code === '000') {
            return 'success';
        }

        if ($status_code === '') {
            return 'unknown';
        }

        return 'failed';
    }

    /**
     * @param array<string, scalar|null> $extra
     */
    private function log_payment_page_response(int $order_id, string $trigger, string $outcome, array $fields = []): void
    {
        $snapshot = [];
        foreach ($fields as $key => $value) {
            if ($value !== null && $value !== '') {
                $snapshot[$key] = is_scalar($value) ? (string) $value : wp_json_encode($value);
            }
        }
        $source   = $trigger === 'callback' ? 'payplus-slim-callback' : 'payplus-slim-payment';
        $level    = $outcome === 'failed' ? 'error' : ($outcome === 'success' ? 'info' : 'warning');

        $this->log_to_source(
            $source,
            sprintf(
                'Payment page response | trigger=%1$s | outcome=%2$s | response=%3$s',
                $trigger,
                $outcome,
                wp_json_encode($snapshot)
            ),
            $level,
            $order_id
        );
    }

    /**
     * @param array|string $payload
     */
    private function extract_order_id_from_payload($payload): ?int
    {
        if (is_array($payload) && !empty($payload['more_info']) && is_numeric($payload['more_info'])) {
            return absint($payload['more_info']);
        }

        return $this->log_order_context;
    }

    private function describe_order_for_log(WC_Order $order, string $prefix = ''): string
    {
        $summary = sprintf(
            'status=%1$s | total=%2$s %3$s | payment_method=%4$s',
            $order->get_status(),
            $order->get_total(),
            $order->get_currency(),
            $order->get_payment_method()
        );

        return $prefix ? $prefix . ' | ' . $summary : $summary;
    }

    private function debug_log(string $message): void
    {
        if ($this->logging_enabled) {
            wc_get_logger()->log('info', $this->prefix_log_message($message), ['source' => 'payplus-slim-hosted']);
        }
    }
}
