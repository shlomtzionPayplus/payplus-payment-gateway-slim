<?php
if (!defined('ABSPATH')) exit;

/**
 * Hosted Fields template for PayPlus Slim.
 *
 * Variables available:
 * @var int    $max_installments  Max number of installments.
 * @var string $payplus_slim_direction 'right' for LTR, 'left' for RTL.
 * @var string $payplus_slim_opposite  Opposite of $payplus_slim_direction.
 */

$payplus_slim_locale    = get_locale();
$payplus_slim_direction = $payplus_slim_locale !== 'he_IL' ? 'right' : 'left';
$payplus_slim_opposite  = $payplus_slim_locale !== 'he_IL' ? 'left' : 'right';
?>
<div class="pp_iframe_h">
    <div id="payment-form">
        <div class="hf-main">
            <div class="hf-col-4">
                <div id="hostedTop">
                    <div class="topText"><?php esc_html_e('Credit card', 'payplus-payment-gateway-slim'); ?></div>
                </div>
                <?php if (!empty($embedded_google_pay_enabled)) : ?>
                <div id="googlePayButton"></div>
                <?php endif; ?>
                <?php if (!empty($embedded_apple_pay_enabled)) : ?>
                <div id="applePayButton"></div>
                <?php endif; ?>
                <div id="card-holder-name-wrapper" class="fld-wrapper">
                    <label><?php esc_html_e('Name', 'payplus-payment-gateway-slim'); ?></label>
                    <input type="text" id="card-holder-name" class="forms-control" value="" autocomplete="cc-name" />
                </div>
                <div id="id-number-wrapper" class="fld-wrapper">
                    <label><?php esc_html_e('ID Number', 'payplus-payment-gateway-slim'); ?></label>
                    <input id="id-number" type="number" class="forms-control" value="" />
                </div>
                <div class="fld-wrapper" id="invoice-name-wrapper">
                    <label><?php esc_html_e('Invoice Name', 'payplus-payment-gateway-slim'); ?></label>
                    <input type="text" id="invoice-name" class="forms-control" value="" />
                </div>
                <div class="card-holder-phone-wrapper fld-wrapper">
                    <div class="hf-col-12">
                        <label><?php esc_html_e('Phone', 'payplus-payment-gateway-slim'); ?></label>
                        <div class="hf-row" dir="ltr">
                            <div class="hf-col-3">
                                <select class="form-select card-holder-phone-prefix" aria-label="<?php esc_attr_e('Phone prefix', 'payplus-payment-gateway-slim'); ?>">
                                    <option value="1">+1</option>
                                    <option value="20">+20</option>
                                    <option value="27">+27</option>
                                    <option value="30">+30</option>
                                    <option value="31">+31</option>
                                    <option selected value="972">+972</option>
                                </select>
                            </div>
                            <div class="hf-col-9">
                                <input type="text" id="card-holder-phone" placeholder="999-999-9999" class="form-control card-holder-phone" value="" />
                            </div>
                        </div>
                    </div>
                </div>
                <div class="expiries">
                    <div id="cc-wrapper" class="h-fld-wrapper">
                        <label><?php esc_html_e('Card Number', 'payplus-payment-gateway-slim'); ?></label>
                        <div id="cCard">
                            <span id="cc" class="form-control fld-frame" data-hosted-fields-identifier="cc"></span>
                        </div>
                    </div>
                    <div class="expiry-wrapper-full expireCvvClass <?php echo esc_attr($payplus_slim_opposite); ?>">
                        <span id="expiry" class="fld-frame"></span>
                    </div>
                    <div class="expiry-wrapper expireCvvClass <?php echo esc_attr($payplus_slim_opposite); ?>">
                        <?php if ($payplus_slim_opposite === 'right') : ?>
                            <span id="expiryy" class="fld-frame"></span>
                            <span class="seperator"> / </span>
                            <span id="expirym" class="fld-frame"></span>
                        <?php else : ?>
                            <span id="expirym" class="fld-frame"></span>
                            <span class="seperator"> / </span>
                            <span id="expiryy" class="fld-frame"></span>
                        <?php endif; ?>
                    </div>
                    <div id="cvv-fld" class="expireCvvClass <?php echo esc_attr($payplus_slim_direction); ?>">
                        <div class="hf-row" id="cvv-wrapper">
                            <span id="cvv" class="fld-frame" data-hosted-fields-identifier="main-form"></span>
                        </div>
                    </div>
                </div>
                <div id="payments-wrapper" class="fld-wrapper">
                    <label><?php esc_html_e('Installments', 'payplus-payment-gateway-slim'); ?></label>
                    <select class="form-select" id="payments" aria-label="<?php esc_attr_e('Installments', 'payplus-payment-gateway-slim'); ?>">
                        <?php for ($payplus_slim_i = 1; $payplus_slim_i <= $max_installments; $payplus_slim_i++) : ?>
                            <option value="<?php echo esc_attr($payplus_slim_i); ?>"><?php echo esc_html($payplus_slim_i); ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <?php if (!empty($show_amount)) : ?>
                <div id="pp-hf-amount-bar">
                    <span id="pp-hf-amount-label"><?php esc_html_e('Total', 'payplus-payment-gateway-slim'); ?></span>
                    <span id="pp-hf-amount-value" data-currency="<?php echo esc_attr($currency_symbol); ?>">
                        <?php echo esc_html($currency_symbol . $cart_total); ?>
                    </span>
                </div>
                <?php endif; ?>
                <?php if (!empty($show_powered_by)) : ?>
                <div id="ppLogo">
                    <?php esc_html_e('Powered by', 'payplus-payment-gateway-slim'); ?>
                    <img class="hf-image" src="<?php echo esc_url(PAYPLUS_SLIM_PLUGIN_URL . 'assets/images/payplus-logo-new.png'); ?>" alt="<?php echo esc_attr__('PayPlus', 'payplus-payment-gateway-slim'); ?>" />
                </div>
                <?php endif; ?>
            </div>
            <div class="hf-col-4" style="display: none">
                <div class="hf-row">
                    <div class="hf-col-12 wrapper customer_name-wrapper">
                        <label><?php esc_html_e('Customer name', 'payplus-payment-gateway-slim'); ?></label>
                        <input type="text" name="customer_name" class="form-control" value="" />
                    </div>
                    <div class="hf-col-12 wrapper customer_id-wrapper">
                        <label><?php esc_html_e('Customer ID', 'payplus-payment-gateway-slim'); ?></label>
                        <input type="text" name="customer_id" class="form-control" value="" />
                    </div>
                    <div class="hf-col-12 wrapper phone-wrapper">
                        <label><?php esc_html_e('Phone', 'payplus-payment-gateway-slim'); ?></label>
                        <input type="text" name="phone" class="form-control" value="" />
                    </div>
                    <div class="hf-col-12 wrapper email-wrapper">
                        <label><?php esc_html_e('Email', 'payplus-payment-gateway-slim'); ?></label>
                        <input type="email" name="email" class="form-control" value="" />
                    </div>
                    <div class="hf-col-12 wrapper address-wrapper">
                        <label><?php esc_html_e('Address', 'payplus-payment-gateway-slim'); ?></label>
                        <input type="text" name="address" class="form-control" value="" />
                    </div>
                    <div class="hf-col-12 wrapper country-wrapper">
                        <label><?php esc_html_e('Country', 'payplus-payment-gateway-slim'); ?></label>
                        <input type="text" name="country" class="form-control" value="" />
                    </div>
                    <div class="hf-col-12 wrapper notes-wrapper">
                        <label><?php esc_html_e('Notes', 'payplus-payment-gateway-slim'); ?></label>
                        <input type="text" name="notes" class="form-control" value="" />
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<span id="recaptcha"></span>
