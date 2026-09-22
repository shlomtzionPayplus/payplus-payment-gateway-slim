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
    var confirmInFlight = false;
    var hf = null;
    var mountInProgress = null;
    var sdkInitialized = false;
    var sdkReady = false;
    var amountUpdateRunning = false;
    var amountUpdatePending = false;
    var originalStoreHTML = null;   // snapshot of #payplus-slim-hosted-store before SDK mutates it
    // The SDK is initialized inside the permanent store, never in WC's
    // replaceable payment box. Once initialization settles, the complete DOM
    // can safely move between the store and checkout target.
    var mounting = false;
    var checkoutUpdating = false;
    var regenerating = false;
    var hostedCheckoutPosted = false;
    var regenAfterInitFail = false;
    var hostedSubmitInFlight = false;
    var hostedChargeFailedOnce = false;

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
        confirmInFlight = false;
        hostedSubmitInFlight = false;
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

        // Remove any loading skeleton before the real form arrives.
        hideSkeleton($target);

        if ($iframeHost.length) {
            $target.append($iframeHost);
        } else if (!$target.find('.pp_iframe_h').length) {
            // Not in the store AND not already in the target — it was lost
            // (e.g. an earlier WC DOM replace happened before we could react).
            log('moveToTarget: fields container missing from both store and target!');
        }

        return $target.find('.pp_iframe_h').length > 0;
    }

    // ─── Loading skeleton helpers ───────────────────────────────────────────────

    var skeletonHeight = 0; // last measured form height

    function skeletonFieldBlock() {
        return (
            '<div class="fld-wrapper">' +
                '<div class="pp-hf-skel-bar pp-hf-skel-label"></div>' +
                '<div class="pp-hf-skel-bar pp-hf-skel-input"></div>' +
            '</div>'
        );
    }

    function buildSkeletonHtml($stored) {
        var expirySide = isRtl ? 'right' : 'left';
        var cvvSide = isRtl ? 'left' : 'right';
        var showInvoice = $stored && $stored.find('#invoice-name-wrapper').length &&
            $stored.find('#invoice-name-wrapper').is(':visible');
        var showPhone = $stored && $stored.find('.card-holder-phone-wrapper').length &&
            $stored.find('.card-holder-phone-wrapper').is(':visible');
        var showAmount = $stored && $stored.find('#pp-hf-amount-bar').length > 0;

        var html = (
            '<div class="pp_iframe_h pp-hf-skeleton-wrap">' +
                '<div id="payment-form">' +
                    '<div class="hf-main">' +
                        '<div class="hf-col-4">' +
                            '<div id="hostedTop">' +
                                '<div class="pp-hf-skel-bar pp-hf-skel-header"></div>' +
                            '</div>'
        );

        html += skeletonFieldBlock(); // name
        html += skeletonFieldBlock(); // ID

        if (showInvoice) {
            html += skeletonFieldBlock();
        }
        if (showPhone) {
            html += skeletonFieldBlock();
        }

        html += (
            '<div class="expiries">' +
                '<div class="h-fld-wrapper">' +
                    '<div class="pp-hf-skel-bar pp-hf-skel-label"></div>' +
                    '<div class="pp-hf-skel-bar pp-hf-skel-input"></div>' +
                '</div>' +
                '<div class="expiry-wrapper expireCvvClass ' + expirySide + '">' +
                    '<div class="pp-hf-skel-bar pp-hf-skel-expiry"></div>' +
                '</div>' +
                '<div id="cvv-fld" class="expireCvvClass ' + cvvSide + '">' +
                    '<div class="pp-hf-skel-bar pp-hf-skel-cvv"></div>' +
                '</div>' +
            '</div>' +
            '<div id="payments-wrapper" class="fld-wrapper">' +
                '<div class="pp-hf-skel-bar pp-hf-skel-label"></div>' +
                '<div class="pp-hf-skel-bar pp-hf-skel-input"></div>' +
            '</div>'
        );

        if (showAmount) {
            html += (
                '<div id="pp-hf-amount-bar">' +
                    '<div class="pp-hf-skel-bar pp-hf-skel-amount-label"></div>' +
                    '<div class="pp-hf-skel-bar pp-hf-skel-amount-value"></div>' +
                '</div>'
            );
        }

        if (config.showPoweredBy) {
            html += (
                '<div id="ppLogo">' +
                    '<div class="pp-hf-skel-bar pp-hf-skel-logo"></div>' +
                '</div>'
            );
        }

        html += (
                        '</div>' +
                    '</div>' +
                '</div>' +
            '</div>'
        );

        return html;
    }

    function showSkeleton() {
        var $target = $('.pp-hf-target');
        if (!$target.length) return;

        // By the time this is called, moveToStore() has already run, so the
        // form is in the store — measure it there for a seamless size match.
        var $stored = $('#payplus-slim-hosted-store').find('.pp_iframe_h');
        if ($stored.length) {
            var measured = $stored.outerHeight(true);
            if (measured > 10) skeletonHeight = measured;
        }
        var h = skeletonHeight || 340;

        $target.html(buildSkeletonHtml($stored));
        $target.find('.pp-hf-skeleton-wrap #payment-form').css('min-height', h + 'px');
        log('showSkeleton: displayed (' + h + 'px)');
    }

    function hideSkeleton($container) {
        var $c = $container || $('.pp-hf-target');
        $c.find('.pp-hf-skeleton-wrap').remove();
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

        // Snapshot the pristine PHP-rendered HTML before the SDK mutates it.
        // Used by handleRegenerate to reset the store to a clean state.
        if (!originalStoreHTML) {
            originalStoreHTML = $('#payplus-slim-hosted-store').html();
            log('setupAndMount: stored originalStoreHTML (' + (originalStoreHTML ? originalStoreHTML.length : 0) + ' chars)');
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
        .SetRecaptcha('#recaptcha');

        hf.SetHostedFieldsStyles(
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

        log('createPaymentPage: attempt ' + attempt +
            ' — hosted_fields_uuid=' + data.hosted_fields_uuid +
            ' pruid=' + data.page_request_uid +
            ' | global hostedData pruid=' + (hostedData && hostedData.page_request_uid) +
            ' | #cc exists=' + ($('#cc').length > 0) +
            ' #cvv exists=' + ($('#cvv').length > 0) +
            ' hf-type=' + (typeof hf));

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
            log('createPaymentPage: InitPaymentPage done');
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
                if (!regenAfterInitFail) {
                    regenAfterInitFail = true;
                    handleRegenerate(true);
                    return;
                }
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

    function updateAmountDisplay(amount) {
        var $bar = $('#pp-hf-amount-bar');
        if (!$bar.length) {
            return;
        }
        var $val = $('#pp-hf-amount-value');
        var symbol = $val.data('currency') || '';
        $val.text(symbol + parseFloat(amount).toFixed(2));
    }

    function getAjaxUrl(endpoint) {
        return (config.ajaxUrl || '').toString().replace('%%endpoint%%', endpoint);
    }

    function updateHostedAmount() {
        if (amountUpdateRunning) {
            amountUpdatePending = true;
            return;
        }

        amountUpdateRunning = true;
        return $.ajax({
            type: 'POST',
            url: getAjaxUrl('payplus_slim_update_hosted'),
            dataType: 'json',
            data: {
                nonce: config.confirmNonce
            }
        }).done(function (res) {
            if (res && res.success && res.data && typeof res.data.amount !== 'undefined') {
                // eslint-disable-next-line no-console
                console.log('[PayPlus Hosted] Hosted page amount updated to: ' + res.data.amount);
                updateAmountDisplay(res.data.amount);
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
            url: getAjaxUrl('payplus_slim_regenerate_hosted'),
            dataType: 'json',
            data: {
                nonce: config.confirmNonce
            }
        });
    }

    function moreInfoIsOrderId(value) {
        return value !== null && value !== undefined && /^\d+$/.test(String(value)) && parseInt(value, 10) > 0;
    }

    function waitAndSubmitHostedPayment(orderId, orderKey) {
        if (hostedSubmitInFlight) {
            log('waitAndSubmitHostedPayment: already in flight');
            return;
        }
        hostedSubmitInFlight = true;
        hostedChargeFailedOnce = false;

        var tries = 0;
        var maxTries = 40;

        function failReady() {
            hostedSubmitInFlight = false;
            showFieldError(isRtl ? 'לא ניתן לאשר את עדכון דף התשלום. נסה/י שוב.' : 'Could not confirm the payment page update. Please try again.');
            stopPaymentProcessing();
        }

        function attempt() {
            $.ajax({
                type: 'POST',
                url: getAjaxUrl('payplus_slim_hosted_ready'),
                dataType: 'json',
                data: {
                    nonce: config.confirmNonce,
                    order_id: orderId || '',
                    order_key: orderKey || ''
                }
            }).done(function (res) {
                var data = res && res.data ? res.data : {};
                if (
                    data.can_submit &&
                    data.amount_matches &&
                    moreInfoIsOrderId(data.more_info) &&
                    moreInfoIsOrderId(data.expected_order_id) &&
                    parseInt(data.more_info, 10) === parseInt(data.expected_order_id, 10) &&
                    hf
                ) {
                    log('waitAndSubmitHostedPayment: page verified for order #' + data.expected_order_id);
                    paymentSubmitted = true;
                    showProcessingOverlay();
                    hf.SubmitPayment();
                    hostedSubmitInFlight = false;
                    return;
                }
                tries += 1;
                if (tries >= maxTries) {
                    failReady();
                    return;
                }
                setTimeout(attempt, 250);
            }).fail(function () {
                tries += 1;
                if (tries >= maxTries) {
                    failReady();
                    return;
                }
                setTimeout(attempt, 250);
            });
        }

        attempt();
    }

    // ─── SDK events ─────────────────────────────────────────────────────────────

    function bindSdkEvents() {
        function hostedChargeFailed(detail) {
            if (hostedChargeFailedOnce) {
                return;
            }
            hostedChargeFailedOnce = true;
            var data = detail && detail.data ? detail.data : {};
            var results = detail && detail.results ? detail.results : {};
            var msg = data.status_description || data.description || results.description || detail.message || '';
            if (!msg) {
                msg = isRtl
                    ? 'התשלום נדחה. ייתכן שהכרטיס אינו תומך ב-3D Secure.'
                    : 'Payment was declined. This card may not support 3D Secure.';
            }
            showFieldError(msg);
            stopPaymentProcessing();
            if (sdkInitialized) {
                handleRegenerate(true);
            }
        }

        hf.Upon('pp_submitProcess', function (e) {
            if (e.detail) {
                hostedChargeFailedOnce = false;
                showProcessingOverlay();
                return;
            }
            if (!paymentSubmitted) {
                stopPaymentProcessing();
                return;
            }
            // Charge attempt ended without a success confirm (e.g. 3DS required
            // but the card cannot start a challenge). Do not leave the overlay up.
            window.setTimeout(function () {
                if (
                    !hostedChargeFailedOnce &&
                    paymentSubmitted &&
                    !confirmInFlight &&
                    !document.querySelector('iframe.hsted-Flds--r-secure3ds-iframe')
                ) {
                    hostedChargeFailed({});
                }
            }, 1500);
        });

        hf.Upon('pp_responseFromServer', function (e) {
            var detail = e.detail || {};
            log('pp_responseFromServer', detail);

            if (detail.errors) {
                var errMsg = detail.errors[0].message || (detail.results && detail.results.description) || 'Payment error';
                var errField = detail.errors[0].field || '';
                var errCode = detail.results ? detail.results.error_code : 0;

                // Errors from the Google Pay or Apple Pay iframe are internal
                // to the SDK and don't represent a card-form failure — ignore them
                // so we don't surface a confusing error to the shopper.
                if (errField === 'google-pay' || errField === 'apple-pay') {
                    log('pp_responseFromServer: ignoring wallet iframe error (field=' + errField + ')');
                    return;
                }

                if (errMsg === 'not-authorize-success' || errMsg === 'payment-is-still-in-process') {
                    log('pp_responseFromServer: payment still in process — ' + errMsg);
                    return;
                }

                // block-double-transactions: regenerate the page and re-init
                if (errMsg === 'block-double-transactions' || errCode === 72) {
                    handleRegenerate();
                    return;
                }

                hostedChargeFailed(detail);
                return;
            }

            if (detail.data && detail.data.status_code === '000') {
                // Use order ID from WC's process_payment response, not SDK's more_info
                var orderId = pendingOrderId || detail.data.more_info;

                // SDK may also top-navigate to the return URL (redirect/_top). Guard
                // against duplicate confirms and ignore aborted XHRs so we don't
                // flash "Error verifying payment" during a successful redirect.
                if (confirmInFlight) {
                    log('pp_responseFromServer: confirm already in flight — ignoring duplicate');
                    return;
                }
                confirmInFlight = true;
                hostedChargeFailedOnce = true;

                $.ajax({
                    type: 'POST',
                    url: getAjaxUrl('payplus_slim_confirm_hosted'),
                    dataType: 'json',
                    data: {
                        nonce: config.confirmNonce,
                        order_id: orderId,
                        order_key: pendingOrderKey || '',
                        page_request_uid: detail.data.page_request_uid || hostedData.page_request_uid || '',
                        transaction_uid: detail.data.transaction_uid || ''
                    },
                    success: function (res) {
                        if (res.success && res.data.redirect) {
                            window.location.href = res.data.redirect;
                            return;
                        }
                        confirmInFlight = false;
                        showFieldError(res.data ? res.data.message : 'Payment verification failed.');
                        stopPaymentProcessing();
                    },
                    error: function (xhr, textStatus) {
                        if (
                            textStatus === 'abort' ||
                            document.visibilityState === 'hidden'
                        ) {
                            log('pp_responseFromServer: confirm request ended during redirect (' + textStatus + ') — ignoring');
                            return;
                        }
                        confirmInFlight = false;
                        showFieldError(isRtl ? 'שגיאה באימות התשלום.' : 'Error verifying payment.');
                        stopPaymentProcessing();
                    }
                });
                return;
            }

            hostedChargeFailed(detail);
        });

        hf.Upon('pp_pageExpired', function () {
            handleRegenerate();
        });

        hf.Upon('pp_noAttemptedRemaining', function () {
            handleRegenerate();
        });
    }

    // silent=true suppresses the "Reinitializing…" message; used when a cart
    // change triggers a regen rather than an SDK error.
    function handleRegenerate(silent) {
        if (regenerating) {
            log('handleRegenerate: already running — ignored');
            return;
        }
        regenerating = true;
        log('handleRegenerate: START silent=' + !!silent +
            ' | old pruid=' + (hostedData && hostedData.page_request_uid) +
            ' | old uuid=' + (hostedData && hostedData.hosted_fields_uuid));
        stopPaymentProcessing();
        if (!silent) {
            showFieldError(isRtl ? 'מאתחל שדות תשלום מחדש...' : 'Reinitializing payment fields...');
        }

        regenerateHostedPage().then(function (res) {
            log('handleRegenerate: server response success=' + !!(res && res.success),
                res && res.data ? { new_pruid: res.data.page_request_uid, new_uuid: res.data.hosted_fields_uuid } : res);

            if (res.success && res.data) {
                hostedData = res.data;
                log('handleRegenerate: hostedData updated — new pruid=' + hostedData.page_request_uid +
                    ' new uuid=' + hostedData.hosted_fields_uuid);
                sdkReady = false;
                moveToStore();
                // Show the skeleton if not already up (setupAndMount shows it
                // immediately on cart change; this is a safety net for regen
                // paths triggered by SDK errors rather than cart changes).
                if (!$('.pp-hf-skeleton-wrap').length) {
                    showSkeleton();
                }

                // Restore the store to its pristine PHP-rendered state so the
                // SDK always receives clean spans — not the iframes it injected
                // during the previous InitPaymentPage. This is the only reliable
                // way to reset: the SDK fully replaces/removes spans with iframes
                // and may also rewrite wrapper structures we can't predict.
                var $store = $('#payplus-slim-hosted-store');
                if (originalStoreHTML) {
                    $store.html(originalStoreHTML);
                    log('handleRegenerate: store restored to original clean HTML');
                } else {
                    // Fallback (should never happen): manual span restore.
                    log('handleRegenerate: originalStoreHTML missing — manual restore');
                    if (!$('#cc').length) {
                        var $ccw = $('#cc-wrapper');
                        if ($ccw.length) $ccw.html('<span id="cc" class="form-control fld-frame" data-hosted-fields-identifier="cc"></span>');
                    }
                    if (!$('#cvv').length) {
                        var $cvvw = $('#cvv-wrapper');
                        if ($cvvw.length) $cvvw.html('<span id="cvv" class="fld-frame" data-hosted-fields-identifier="main-form"></span>');
                    }
                    if (!$('#expiry').length) {
                        var $ef = $('.expiry-wrapper-full');
                        if ($ef.length) $ef.last().html('<span id="expiry" class="fld-frame"></span>');
                    }
                    if (!$('#expiryy').length || !$('#expirym').length) {
                        var $es = $('.expiry-wrapper');
                        if ($es.length) {
                            $es.last().html(isRtl
                                ? '<span id="expirym" class="fld-frame"></span><span class="seperator"> / </span><span id="expiryy" class="fld-frame"></span>'
                                : '<span id="expiryy" class="fld-frame"></span><span class="seperator"> / </span><span id="expirym" class="fld-frame"></span>');
                        }
                    }
                }

                // Update the amount display to match the cart total that
                // the regenerated payment page was created with. The snapshot
                // HTML carries the initial total; the regenerated page has the
                // current amount (returned by the server in hostedData.amount).
                if (hostedData.amount) {
                    updateAmountDisplay(hostedData.amount);
                }

                log('handleRegenerate: DOM ready — #cc=' + $('#cc').length +
                    ' #cvv=' + $('#cvv').length);

                try {
                    hf = new PayPlusHostedFieldsDom();
                    log('handleRegenerate: new PayPlusHostedFieldsDom created');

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
                    });
                    log('handleRegenerate: SetMainFields OK');

                    hf.AddField('card_holder_id', '#id-number', '#id-number-wrapper')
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
                    .AddField('notes', '[name=notes]', '.notes-wrapper');
                    log('handleRegenerate: AddFields OK');

                    hf.SetRecaptcha('#recaptcha');
                    log('handleRegenerate: SetRecaptcha OK');

                    hf.SetHostedFieldsStyles(
                        '::placeholder {color: #A2ADB5;} ' +
                        '.hf-inp-name-cc {font-size:1rem !important;text-align:' + direction + '} ' +
                        '.hf-inp-name-cvv {font-size:1rem !important;text-align:' + direction + '} ' +
                        '.hf-inp-name-expiry {text-align:' + direction + ';font-size:1rem}'
                    );
                    log('handleRegenerate: SetHostedFieldsStyles OK');

                    bindSdkEvents();
                    log('handleRegenerate: calling createPaymentPage with pruid=' + hostedData.page_request_uid +
                        ' uuid=' + hostedData.hosted_fields_uuid);
                    mountInProgress = createPaymentPage(hostedData);

                    $('#pp-hf-error').fadeOut();
                    regenerating = false;
                } catch (sdkErr) {
                    log('handleRegenerate: SDK rebuild threw — ' + (sdkErr && sdkErr.message), sdkErr);
                    hideSkeleton();
                    stopPaymentProcessing();
                    regenerating = false;
                    showFieldError(isRtl ? 'שגיאה באתחול מחדש. רעננ/י את הדף.' : 'Reinitialization failed. Please refresh the page.');
                }
            } else {
                hideSkeleton();
                stopPaymentProcessing();
                regenerating = false;
                showFieldError(isRtl ? 'שגיאה באתחול מחדש. רעננ/י את הדף.' : 'Reinitialization failed. Please refresh the page.');
            }
        }).fail(function () {
            hideSkeleton();
            stopPaymentProcessing();
            regenerating = false;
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
    var pendingOrderKey = '';

    // WooCommerce's gateway-specific pre-submit hook runs after checkout
    // validation and immediately before its order AJAX request.
    $('form.checkout').on('checkout_place_order_payplus-slim', function () {
        if (!sdkReady || !hf) {
            showFieldError(isRtl ? 'שדות התשלום עדיין נטענים.' : 'Payment fields are still loading.');
            stopPaymentProcessing();
            return false;
        }

        hostedCheckoutPosted = true;
        showProcessingOverlay();
        return true;
    });

    // Validation, Store/API, or gateway failures return classic checkout to an
    // editable state. WooCommerce emits this for process_payment failures too.
    $(document.body).on('checkout_error', function () {
        var needsFreshPage = paymentSubmitted || hostedCheckoutPosted;
        hostedCheckoutPosted = false;
        if ($('#payplus-hf-processing-overlay').hasClass('is-active')) {
            stopPaymentProcessing();
        }
        // A failed Update/charge leaves the current UUID unusable. Rebuild
        // here so classic-only shops do not need a Blocks visit or refresh.
        if (needsFreshPage && sdkInitialized) {
            handleRegenerate(true);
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
        pendingOrderKey = result.payplus_slim_order_key || '';

        var submit = function () {
            log('checkout_place_order_success: waiting for verified hosted page for order #' + pendingOrderId);
            showProcessingOverlay();
            waitAndSubmitHostedPayment(pendingOrderId, pendingOrderKey);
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
