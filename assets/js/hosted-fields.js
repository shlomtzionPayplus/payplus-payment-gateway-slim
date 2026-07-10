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
    var sdkReady = false;
    var amountUpdateRunning = false;
    var amountUpdatePending = false;
    // The SDK is initialized inside the permanent store, never in WC's
    // replaceable payment box. Once initialization settles, the complete DOM
    // can safely move between the store and checkout target.
    var mounting = false;
    var checkoutUpdating = false;

    function log() {
        // eslint-disable-next-line no-console
        if (window.console && console.log) {
            var args = ['[PayPlus Hosted]'].concat(Array.prototype.slice.call(arguments));
            console.log.apply(console, args);
        }
    }

    function ensureProcessingOverlay() {
        var $overlay = $('#payplus-hf-processing-overlay');
        if ($overlay.length) {
            return $overlay;
        }

        var label = isRtl ? 'תשלום מתבצע' : 'Payment Processing';
        $overlay = $(
            '<div id="payplus-hf-processing-overlay" class="payplus-hf-processing-overlay" role="status" aria-live="polite" aria-hidden="true">' +
                '<div class="payplus-hf-processing-content">' +
                    '<span class="payplus-hf-processing-spinner" aria-hidden="true"></span>' +
                    '<span>' + label + '</span>' +
                '</div>' +
            '</div>'
        );
        $('body').append($overlay);
        return $overlay;
    }

    function showProcessingOverlay() {
        ensureProcessingOverlay().attr('aria-hidden', 'false').addClass('is-active');
        $('body').addClass('payplus-hf-is-processing');
        $('#place_order').prop('disabled', true).addClass('pp-hf-submitting');
    }

    function hideProcessingOverlay() {
        $('#payplus-hf-processing-overlay').attr('aria-hidden', 'true').removeClass('is-active');
        $('body').removeClass('payplus-hf-is-processing');
    }

    function stopPaymentProcessing() {
        paymentSubmitted = false;
        hideProcessingOverlay();
        resetButton();
    }

    // ─── DOM relocation (see file header) ──────────────────────────────────────

    // Once mounted, move the complete iframe tree out synchronously before WC
    // replaces the payment box. During first initialization it is already in
    // this permanent store, so checkout updates cannot destroy or re-parent it.
    function moveToStore() {
        var $iframeHost = $('.pp_iframe_h');
        var $store = $('#payplus-slim-hosted-store');

        if (!$iframeHost.length || !$store.length) {
            log('moveToStore: nothing to move (iframeHost=' + $iframeHost.length + ', store=' + $store.length + ')');
            return;
        }

        if ($iframeHost.closest('#payplus-slim-hosted-store').length === 0) {
            log('moveToStore: relocating completed fields container back to safe store');
            $store.append($iframeHost);
        }
    }

    function moveToTarget() {
        var $store = $('#payplus-slim-hosted-store');
        var $iframeHost = $store.find('.pp_iframe_h');
        var $target = $('.pp-hf-target');

        if (!$target.length) {
            log('moveToTarget: no .pp-hf-target on page');
            return false;
        }

        if ($iframeHost.length) {
            $target.append($iframeHost);
        } else if (!$target.find('.pp_iframe_h').length) {
            // Not in the store AND not already in the target — it was lost
            // (e.g. an earlier WC DOM replace happened before we could react).
            log('moveToTarget: fields container missing from both store and target!');
        }

        return $target.find('.pp_iframe_h').length > 0;
    }

    function isReady() {
        return !!(document.querySelector('#cc') && document.querySelector('#cvv'));
    }

    // ─── Mount / init (runs at most once) ──────────────────────────────────────

    function setupAndMount(syncAmount) {
        log('setupAndMount: updated_checkout fired (sdkInitialized=' + sdkInitialized + ', sdkReady=' + sdkReady + ')');

        if (sdkInitialized && !sdkReady) {
            log('setupAndMount: SDK still initializing safely in persistent store');
            return;
        }

        if (sdkInitialized) {
            var moved = moveToTarget();
            if (!moved || !fieldsAreWorking()) {
                log('setupAndMount: mounted fields unavailable (moveToTarget=' + moved + ')');
                return;
            }

            // Every completed WooCommerce checkout refresh is authoritative.
            // Sync even when the formatted total text looks unchanged: taxes,
            // shipping/items, or discounts may have changed independently.
            if (syncAmount) {
                log('setupAndMount: checkout refreshed; syncing active hosted page');
                updateHostedAmount();
            }
            return;
        }

        // Initialize against the markup while it remains inside the permanent,
        // off-screen store. Do not put it into WC's replaceable target until
        // PayPlus has finished creating all iframe fields.
        var $storeHost = $('#payplus-slim-hosted-store').find('.pp_iframe_h');
        var ready = $storeHost.length > 0 && isReady();
        if (!ready) {
            log('setupAndMount: persistent store markup is not ready');
            return;
        }

        log('setupAndMount: first mount — initializing SDK in persistent store');
        sdkInitialized = true;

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
            log('createPaymentPage: missing hosted_fields_uuid, cannot mount');
            showFieldError(isRtl ? 'שגיאה בטעינת שדות התשלום. רעננ/י את הדף.' : 'Failed to load payment fields. Please refresh.');
            return;
        }

        log('createPaymentPage: attempt ' + attempt + ' — hosted_fields_uuid=' + data.hosted_fields_uuid + ' pruid=' + data.page_request_uid);

        try {
            mounting = true;

            await hf.CreatePaymentPage({
                hosted_fields_uuid: data.hosted_fields_uuid,
                page_request_uid: data.page_request_uid,
                origin: data.origin
            });

            await hf.InitPaymentPage;
            mounting = false;
            sdkReady = true;
            if (checkoutUpdating) {
                log('createPaymentPage: SDK ready; waiting for current checkout refresh to finish');
            } else {
                moveToTarget();
                $('#payment-form').css('display', 'flex');
            }
            log('createPaymentPage: mounted OK (attempt ' + attempt + ')');
        } catch (err) {
            mounting = false;
            log('createPaymentPage: attempt ' + attempt + ' failed', err);

            if (attempt < 2) {
                await wait(1500);
                return createPaymentPage(data, attempt + 1);
            }

            // Final grace period: the fields sometimes still complete mounting
            // shortly after the promise rejected. Only show the error if they
            // truly never came up.
            await wait(2000);
            if (!fieldsAreWorking()) {
                log('createPaymentPage: fields still not working after retries — showing error');
                showFieldError(isRtl ? 'שגיאה באתחול שדות התשלום.' : 'Error initializing payment fields.');
            } else {
                sdkReady = true;
                if (!checkoutUpdating) {
                    moveToTarget();
                    $('#payment-form').css('display', 'flex');
                }
                log('createPaymentPage: fields recovered after retry delay');
            }
        }
    }

    // ─── Server sync helpers ────────────────────────────────────────────────────

    function updateHostedAmount() {
        if (amountUpdateRunning) {
            amountUpdatePending = true;
            return;
        }

        amountUpdateRunning = true;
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
            log('updateHostedAmount: request failed; final order sync will retry');
        }).always(function () {
            amountUpdateRunning = false;
            if (amountUpdatePending) {
                amountUpdatePending = false;
                updateHostedAmount();
            }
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
            if (e.detail) {
                showProcessingOverlay();
            } else if (!paymentSubmitted) {
                stopPaymentProcessing();
            }
        });

        hf.Upon('pp_responseFromServer', function (e) {
            var detail = e.detail;
            log('pp_responseFromServer', detail);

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
                stopPaymentProcessing();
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
                        order_id: orderId,
                        page_request_uid: detail.data.page_request_uid || hostedData.page_request_uid || '',
                        transaction_uid: detail.data.transaction_uid || ''
                    },
                    success: function (res) {
                        if (res.success && res.data.redirect) {
                            window.location.href = res.data.redirect;
                        } else {
                            showFieldError(res.data ? res.data.message : 'Payment verification failed.');
                            stopPaymentProcessing();
                        }
                    },
                    error: function () {
                        showFieldError(isRtl ? 'שגיאה באימות התשלום.' : 'Error verifying payment.');
                        stopPaymentProcessing();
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
        log('handleRegenerate: requesting a fresh hosted page');
        stopPaymentProcessing();
        showFieldError(isRtl ? 'מאתחל שדות תשלום מחדש...' : 'Reinitializing payment fields...');

        regenerateHostedPage().then(function (res) {
            if (res.success && res.data) {
                hostedData = res.data;
                sdkReady = false;
                moveToStore();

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
                stopPaymentProcessing();
                showFieldError(isRtl ? 'שגיאה באתחול מחדש. רעננ/י את הדף.' : 'Reinitialization failed. Please refresh the page.');
            }
        }).fail(function () {
            stopPaymentProcessing();
            showFieldError(isRtl ? 'שגיאה באתחול מחדש. רעננ/י את הדף.' : 'Reinitialization failed. Please refresh the page.');
        });
    }

    // ─── WooCommerce checkout lifecycle hooks ──────────────────────────────────

    // Fires BEFORE WC's AJAX replaces the payment box HTML — pull the
    // persistent fields container back to its safe home first.
    $(document.body).on('update_checkout', function () {
        checkoutUpdating = true;
        log('update_checkout fired');
        moveToStore();
    });

    // Fires AFTER WC finishes rebuilding the payment box (including first
    // load) — relocate the fields back into place and mount the SDK if this
    // is the first time.
    $(document.body).on('updated_checkout', function () {
        checkoutUpdating = false;
        setupAndMount(true);
    });

    // Also (re)mount when the user switches to this payment method, in case
    // no checkout update accompanied the switch.
    $(document.body).on('payment_method_selected', function () {
        var selected = $('input[name="payment_method"]:checked').val();
        log('payment_method_selected: ' + selected);
        if (selected === 'payplus-slim') {
            setupAndMount(false);
        }
    });

    // ─── Place order interception ───────────────────────────────────────────────

    // Store order ID from WC response (set by process_payment)
    var pendingOrderId = null;

    // WooCommerce's gateway-specific pre-submit hook runs after checkout
    // validation and immediately before its order AJAX request.
    $('form.checkout').on('checkout_place_order_payplus-slim', function () {
        if (!sdkReady || !hf) {
            showFieldError(isRtl ? 'שדות התשלום עדיין נטענים.' : 'Payment fields are still loading.');
            stopPaymentProcessing();
            return false;
        }

        showProcessingOverlay();
        return true;
    });

    // Validation, Store/API, or gateway failures return classic checkout to an
    // editable state. WooCommerce emits this for process_payment failures too.
    $(document.body).on('checkout_error', function () {
        if ($('#payplus-hf-processing-overlay').hasClass('is-active')) {
            stopPaymentProcessing();
        }
    });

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

        log('checkout_place_order_success: order #' + result.payplus_slim_order_id + ' (hf=' + !!hf + ', sdkInitialized=' + sdkInitialized + ')');

        showProcessingOverlay();
        result.redirect = '#payplus-hosted-processing';
        $('form.checkout').removeClass('processing').unblock();

        if (!hf) {
            log('checkout_place_order_success: SDK never initialized — fields container was likely lost');
            showFieldError(isRtl ? 'שדות התשלום לא אותחלו. רעננ/י את הדף.' : 'Payment fields not initialized. Please refresh the page.');
            stopPaymentProcessing();
            return true;
        }

        // Store the order ID from WC's response (reliable, unlike SDK's more_info)
        pendingOrderId = result.payplus_slim_order_id || null;

        var submit = function () {
            log('checkout_place_order_success: submitting payment for order #' + pendingOrderId);
            paymentSubmitted = true;
            showProcessingOverlay();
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
        $('form.checkout').removeClass('processing').unblock();
    }

})(jQuery);
