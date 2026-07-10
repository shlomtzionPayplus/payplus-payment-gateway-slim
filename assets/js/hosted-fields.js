/**
 * PayPlus Slim — Hosted Fields (classic checkout).
 *
 * WooCommerce rebuilds the entire payment box HTML on every checkout AJAX
 * update (`update_order_review` — triggered by address, shipping, or coupon
 * changes). If the hosted-fields markup (#cc, #cvv, ...) lived inside that
 * box, PayPlus's mounted iframes would be destroyed and recreated on every
 * such update — and PayPlus rejects re-initializing the same
 * hosted_fields_uuid, causing 403s and "error initializing hosted field"
 * errors.
 *
 * So the real markup is rendered ONCE (see WC_PayPlus_Slim_Gateway::
 * render_hosted_fields_store()) in a container that WC never touches. This
 * script relocates that container into the payment box's placeholder
 * (`.pp-hf-target`, rebuilt by payment_fields() on every update) right after
 * each checkout update, and moves it back to its safe "home" right before
 * the next update wipes the box. The DOM nodes — and therefore the SDK's
 * mounted iframes — are never destroyed, only relocated. The SDK itself is
 * only ever initialized once.
 */
(function ($) {
    'use strict';

    if (typeof payplusHosted === 'undefined' || typeof PayPlusHostedFieldsDom === 'undefined') {
        return;
    }

    var config = payplusHosted;
    var hostedData = config.hostedResponse;
    var isRtl = !!config.isRtl;
    var direction = isRtl ? 'right' : 'left';
    var monthLabel = isRtl ? 'חודש' : 'Month';
    var yearLabel = isRtl ? 'שנה' : 'Year';
    var expiryPlaceholder = isRtl ? yearLabel + ' / ' + monthLabel : monthLabel + ' / ' + yearLabel;
    var paymentSubmitted = false;
    var hf = null;
    var mountInProgress = null;
    var sdkInitialized = false;
    var firstMount = true;
    var lastKnownTotal = null;
    // True while the SDK is actively creating/loading field iframes for the
    // first time. Relocating the container mid-load can interrupt in-flight
    // iframe requests (the browser aborts + retries them once reattached),
    // which is harmless but noisy in the console/network tab — so we simply
    // defer any pending relocation until that initial load settles.
    var mounting = false;
    var moveToStorePending = false;

    // ─── DOM relocation (see file header) ──────────────────────────────────────

    function moveToStore() {
        if (mounting) {
            moveToStorePending = true;
            return;
        }

        var $iframeHost = $('.pp_iframe_h');
        var $store = $('#payplus-slim-hosted-store');
        if ($iframeHost.length && $store.length && $iframeHost.closest('#payplus-slim-hosted-store').length === 0) {
            $store.append($iframeHost);
        }
    }

    function moveToTarget() {
        var $store = $('#payplus-slim-hosted-store');
        var $iframeHost = $store.find('.pp_iframe_h');
        var $target = $('.pp-hf-target');

        if (!$target.length) {
            return false;
        }

        if ($iframeHost.length) {
            $target.append($iframeHost);
        }

        return $target.find('.pp_iframe_h').length > 0;
    }

    function isReady() {
        return !!(document.querySelector('#cc') && document.querySelector('#cvv'));
    }

    function getCurrentTotalText() {
        var $amount = $('.order-total .woocommerce-Price-amount bdi').first();
        if (!$amount.length) {
            $amount = $('.order-total .woocommerce-Price-amount').first();
        }
        return $amount.length ? $.trim($amount.text()) : null;
    }

    function maybeUpdateAmount() {
        var currentTotal = getCurrentTotalText();

        if (lastKnownTotal !== null && currentTotal !== null && lastKnownTotal !== currentTotal) {
            // eslint-disable-next-line no-console
            console.log('[PayPlus Hosted] Cart total changed: ' + lastKnownTotal + ' -> ' + currentTotal + '. Syncing hosted page amount.');
            updateHostedAmount();
        }

        lastKnownTotal = currentTotal;
    }

    // ─── Mount / init (runs at most once) ──────────────────────────────────────

    function setupAndMount() {
        if (!moveToTarget() || !isReady()) {
            return;
        }

        if (sdkInitialized) {
            // Fields already mounted and alive — just keep the server-side
            // amount in sync with whatever WC just recalculated.
            if (!firstMount) {
                maybeUpdateAmount();
            } else {
                lastKnownTotal = getCurrentTotalText();
            }
            firstMount = false;
            return;
        }

        firstMount = false;
        sdkInitialized = true;
        lastKnownTotal = getCurrentTotalText();

        hf = new PayPlusHostedFieldsDom();

        hf.SetMainFields({
            cc: {
                elmSelector: '#cc',
                wrapperElmSelector: '#cc-wrapper',
                config: { placeholder: '1234 1234 1234 1234' }
            },
            expiryy: {
                elmSelector: '#expiryy',
                wrapperElmSelector: '.expiry-wrapper'
            },
            expirym: {
                elmSelector: '#expirym',
                wrapperElmSelector: '.expiry-wrapper'
            },
            expiry: {
                elmSelector: '#expiry',
                wrapperElmSelector: '.expiry-wrapper-full',
                config: { placeholder: expiryPlaceholder }
            },
            cvv: {
                elmSelector: '#cvv',
                wrapperElmSelector: '#cvv-wrapper',
                config: { placeholder: 'CVV' }
            }
        })
        .AddField('card_holder_id', '#id-number', '#id-number-wrapper')
        .AddField('payments', '#payments', '#payments-wrapper')
        .AddField('card_holder_name', '#card-holder-name', '#card-holder-name-wrapper')
        .AddField('card_holder_phone', '.card-holder-phone', '.card-holder-phone-wrapper')
        .AddField('card_holder_phone_prefix', '.card-holder-phone-prefix', '.card-holder-phone-prefix-wrapper')
        .AddField('customer_name', '[name=customer_name]', '.customer_name-wrapper')
        .AddField('vat_number', '[name=customer_id]', '.customer_id-wrapper')
        .AddField('phone', '[name=phone]', '.phone-wrapper')
        .AddField('email', '[name=email]', '.email-wrapper')
        .AddField('contact_address', '[name=address]', '.address-wrapper')
        .AddField('contact_country', '[name=country]', '.country-wrapper')
        .AddField('custom_invoice_name', '#invoice-name', '#invoice-name-wrapper')
        .AddField('notes', '[name=notes]', '.notes-wrapper')
        .SetRecaptcha('#recaptcha')
        .SetHostedFieldsStyles(
            '::placeholder {color: #A2ADB5;} ' +
            '.hf-inp-name-cc {font-size:1rem !important;text-align:' + direction + '} ' +
            '.hf-inp-name-cvv {font-size:1rem !important;text-align:' + direction + '} ' +
            '.hf-inp-name-expiry {text-align:' + direction + ';font-size:1rem}'
        );

        bindSdkEvents();
        mountInProgress = createPaymentPage(hostedData);
        return mountInProgress;
    }

    function fieldsAreWorking() {
        return $('#cc-wrapper iframe').length > 0 && $('#cvv-wrapper iframe').length > 0;
    }

    function wait(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    // `hf.CreatePaymentPage()` occasionally rejects on a transient API/network
    // hiccup even though the fields end up rendering and working fine a moment
    // later. So on failure we retry once, and only surface a visible error to
    // the shopper if the fields are genuinely still broken afterwards — not on
    // every blip that resolves itself.
    async function createPaymentPage(data, attempt) {
        attempt = attempt || 1;

        if (!data || !data.hosted_fields_uuid) {
            showFieldError(isRtl ? 'שגיאה בטעינת שדות התשלום. רעננ/י את הדף.' : 'Failed to load payment fields. Please refresh.');
            return;
        }

        try {
            mounting = true;
            // Safety net: never block relocation forever if InitPaymentPage
            // doesn't settle for some reason.
            setTimeout(settleMounting, 8000);

            await hf.CreatePaymentPage({
                hosted_fields_uuid: data.hosted_fields_uuid,
                page_request_uid: data.page_request_uid,
                origin: data.origin
            });

            await hf.InitPaymentPage;
            $('#payment-form').css('display', 'flex');
            settleMounting();
        } catch (err) {
            settleMounting();

            if (attempt < 2) {
                await wait(1500);
                return createPaymentPage(data, attempt + 1);
            }

            // Final grace period: the fields sometimes still complete mounting
            // shortly after the promise rejected. Only show the error if they
            // truly never came up.
            await wait(2000);
            if (!fieldsAreWorking()) {
                showFieldError(isRtl ? 'שגיאה באתחול שדות התשלום.' : 'Error initializing payment fields.');
            }
        }
    }

    function settleMounting() {
        mounting = false;
        if (moveToStorePending) {
            moveToStorePending = false;
            moveToStore();
        }
    }

    // ─── Server sync helpers ────────────────────────────────────────────────────

    function updateHostedAmount() {
        return $.ajax({
            type: 'POST',
            url: config.ajaxUrl,
            dataType: 'json',
            data: {
                action: 'payplus_slim_update_hosted',
                nonce: config.confirmNonce
            }
        }).done(function (res) {
            if (res && res.success && res.data && typeof res.data.amount !== 'undefined') {
                // eslint-disable-next-line no-console
                console.log('[PayPlus Hosted] Hosted page amount updated to: ' + res.data.amount);
            }
        }).fail(function () {
            // Silent failure — will be caught at charge time if truly out of sync
        });
    }

    function regenerateHostedPage() {
        return $.ajax({
            type: 'POST',
            url: config.ajaxUrl,
            dataType: 'json',
            data: {
                action: 'payplus_slim_regenerate_hosted',
                nonce: config.confirmNonce
            }
        });
    }

    // ─── SDK events ─────────────────────────────────────────────────────────────

    function bindSdkEvents() {
        hf.Upon('pp_submitProcess', function (e) {
            $('#place_order').prop('disabled', e.detail).addClass('pp-hf-submitting');
        });

        hf.Upon('pp_responseFromServer', function (e) {
            var detail = e.detail;

            if (detail.errors) {
                var errMsg = detail.errors[0].message || detail.results.description || 'Payment error';
                var errField = detail.errors[0].field || '';
                var errCode = detail.results ? detail.results.error_code : 0;

                // block-double-transactions: regenerate the page and re-init
                if (errMsg === 'block-double-transactions' || errCode === 72) {
                    handleRegenerate();
                    return;
                }

                showFieldError(errMsg + (errField ? ' (' + errField + ')' : ''));
                resetButton();
                paymentSubmitted = false;
                return;
            }

            if (detail.data && detail.data.status_code === '000') {
                // Use order ID from WC's process_payment response, not SDK's more_info
                var orderId = pendingOrderId || detail.data.more_info;

                $.ajax({
                    type: 'POST',
                    url: config.ajaxUrl,
                    dataType: 'json',
                    data: {
                        action: 'payplus_slim_confirm_hosted',
                        nonce: config.confirmNonce,
                        order_id: orderId
                    },
                    success: function (res) {
                        if (res.success && res.data.redirect) {
                            window.location.href = res.data.redirect;
                        } else {
                            showFieldError(res.data ? res.data.message : 'Payment verification failed.');
                            resetButton();
                        }
                    },
                    error: function () {
                        showFieldError(isRtl ? 'שגיאה באימות התשלום.' : 'Error verifying payment.');
                        resetButton();
                    }
                });
            }
        });

        hf.Upon('pp_pageExpired', function () {
            handleRegenerate();
        });

        hf.Upon('pp_noAttemptedRemaining', function () {
            handleRegenerate();
        });
    }

    function handleRegenerate() {
        showFieldError(isRtl ? 'מאתחל שדות תשלום מחדש...' : 'Reinitializing payment fields...');
        resetButton();
        paymentSubmitted = false;

        regenerateHostedPage().then(function (res) {
            if (res.success && res.data) {
                hostedData = res.data;

                // Deliberately force fresh iframes for the new page/UUIDs —
                // this only happens on explicit error recovery, not on every
                // checkout update, so recreating these elements is safe here.
                var $ccWrapper = $('#cc-wrapper');
                if ($ccWrapper.length) {
                    $ccWrapper.html('<span id="cc" class="form-control fld-frame" data-hosted-fields-identifier="cc"></span>');
                }
                var $cvvWrapper = $('#cvv-wrapper');
                if ($cvvWrapper.length) {
                    $cvvWrapper.html('<span id="cvv" class="fld-frame" data-hosted-fields-identifier="main-form"></span>');
                }
                var $expiryFull = $('.expiry-wrapper-full');
                if ($expiryFull.length) {
                    $expiryFull.html('<span id="expiry" class="fld-frame"></span>');
                }
                var $expirySep = $('.expiry-wrapper');
                if ($expirySep.length) {
                    if (isRtl) {
                        $expirySep.html('<span id="expirym" class="fld-frame"></span><span class="seperator"> / </span><span id="expiryy" class="fld-frame"></span>');
                    } else {
                        $expirySep.html('<span id="expiryy" class="fld-frame"></span><span class="seperator"> / </span><span id="expirym" class="fld-frame"></span>');
                    }
                }

                hf = new PayPlusHostedFieldsDom();

                hf.SetMainFields({
                    cc: {
                        elmSelector: '#cc',
                        wrapperElmSelector: '#cc-wrapper',
                        config: { placeholder: '1234 1234 1234 1234' }
                    },
                    expiryy: {
                        elmSelector: '#expiryy',
                        wrapperElmSelector: '.expiry-wrapper'
                    },
                    expirym: {
                        elmSelector: '#expirym',
                        wrapperElmSelector: '.expiry-wrapper'
                    },
                    expiry: {
                        elmSelector: '#expiry',
                        wrapperElmSelector: '.expiry-wrapper-full',
                        config: { placeholder: expiryPlaceholder }
                    },
                    cvv: {
                        elmSelector: '#cvv',
                        wrapperElmSelector: '#cvv-wrapper',
                        config: { placeholder: 'CVV' }
                    }
                })
                .AddField('card_holder_id', '#id-number', '#id-number-wrapper')
                .AddField('payments', '#payments', '#payments-wrapper')
                .AddField('card_holder_name', '#card-holder-name', '#card-holder-name-wrapper')
                .AddField('card_holder_phone', '.card-holder-phone', '.card-holder-phone-wrapper')
                .AddField('card_holder_phone_prefix', '.card-holder-phone-prefix', '.card-holder-phone-prefix-wrapper')
                .AddField('customer_name', '[name=customer_name]', '.customer_name-wrapper')
                .AddField('vat_number', '[name=customer_id]', '.customer_id-wrapper')
                .AddField('phone', '[name=phone]', '.phone-wrapper')
                .AddField('email', '[name=email]', '.email-wrapper')
                .AddField('contact_address', '[name=address]', '.address-wrapper')
                .AddField('contact_country', '[name=country]', '.country-wrapper')
                .AddField('custom_invoice_name', '#invoice-name', '#invoice-name-wrapper')
                .AddField('notes', '[name=notes]', '.notes-wrapper')
                .SetRecaptcha('#recaptcha')
                .SetHostedFieldsStyles(
                    '::placeholder {color: #A2ADB5;} ' +
                    '.hf-inp-name-cc {font-size:1rem !important;text-align:' + direction + '} ' +
                    '.hf-inp-name-cvv {font-size:1rem !important;text-align:' + direction + '} ' +
                    '.hf-inp-name-expiry {text-align:' + direction + ';font-size:1rem}'
                );

                bindSdkEvents();
                mountInProgress = createPaymentPage(hostedData);

                $('#pp-hf-error').fadeOut();
            } else {
                showFieldError(isRtl ? 'שגיאה באתחול מחדש. רעננ/י את הדף.' : 'Reinitialization failed. Please refresh the page.');
            }
        }).fail(function () {
            showFieldError(isRtl ? 'שגיאה באתחול מחדש. רעננ/י את הדף.' : 'Reinitialization failed. Please refresh the page.');
        });
    }

    // ─── WooCommerce checkout lifecycle hooks ──────────────────────────────────

    // Fires BEFORE WC's AJAX replaces the payment box HTML — pull the
    // persistent fields container back to its safe home first.
    $(document.body).on('update_checkout', moveToStore);

    // Fires AFTER WC finishes rebuilding the payment box (including first
    // load) — relocate the fields back into place and mount the SDK if this
    // is the first time.
    $(document.body).on('updated_checkout', function () {
        setupAndMount();
    });

    // Also (re)mount when the user switches to this payment method, in case
    // no checkout update accompanied the switch.
    $(document.body).on('payment_method_selected', function () {
        if ($('input[name="payment_method"]:checked').val() === 'payplus-slim') {
            setupAndMount();
        }
    });

    // ─── Place order interception ───────────────────────────────────────────────

    // Store order ID from WC response (set by process_payment)
    var pendingOrderId = null;

    // Intercept WC classic checkout place_order_success.
    //
    // IMPORTANT: WC's checkout.js only takes the "success" branch (and skips the
    // "throw Invalid response" branch that shows the generic checkout error) when
    // this handler's return value is !== false. So we must return a truthy value.
    // To avoid a real page navigation, we rewrite result.redirect to a same-page
    // hash — WC's `window.location = result.redirect` then just updates the hash
    // fragment instead of reloading, keeping the SDK's iframes alive so we can
    // finish the charge and redirect for real only once it succeeds.
    $('form.checkout').on('checkout_place_order_success', function (e, result) {
        if (!result || !result.payplus_slim_hosted_fields) {
            return true;
        }

        result.redirect = '#payplus-hosted-processing';
        $('form.checkout').removeClass('processing').unblock();

        if (!hf) {
            showFieldError(isRtl ? 'שדות התשלום לא אותחלו. רעננ/י את הדף.' : 'Payment fields not initialized. Please refresh the page.');
            return true;
        }

        // Store the order ID from WC's response (reliable, unlike SDK's more_info)
        pendingOrderId = result.payplus_slim_order_id || null;

        var submit = function () {
            paymentSubmitted = true;
            hf.SubmitPayment();
        };

        if (mountInProgress && typeof mountInProgress.then === 'function') {
            mountInProgress.then(submit);
        } else {
            submit();
        }

        return true;
    });

    function showFieldError(msg) {
        var $err = $('#pp-hf-error');
        $err.text(msg).show();
        setTimeout(function () { $err.fadeOut(); }, 8000);
    }

    function resetButton() {
        $('#place_order').prop('disabled', false).removeClass('pp-hf-submitting');
    }

})(jQuery);
