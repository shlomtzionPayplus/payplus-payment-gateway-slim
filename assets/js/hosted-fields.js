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
    var initialized = false;

    function setupHostedFields() {
        if (initialized) return;
        if (!document.querySelector('#cc') || !document.querySelector('#cvv')) return;

        initialized = true;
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
        initHostedFields();
    }

    async function initHostedFields() {
        if (!hostedData || !hostedData.hosted_fields_uuid) {
            showFieldError(isRtl ? 'שגיאה בטעינת שדות התשלום. רעננ/י את הדף.' : 'Failed to load payment fields. Please refresh.');
            return;
        }

        try {
            await hf.CreatePaymentPage({
                hosted_fields_uuid: hostedData.hosted_fields_uuid,
                page_request_uid: hostedData.page_request_uid,
                origin: hostedData.origin
            });

            hf.InitPaymentPage.then(function () {
                $('#payment-form').css('display', 'flex');
            });
        } catch (err) {
            showFieldError(isRtl ? 'שגיאה באתחול שדות התשלום.' : 'Error initializing payment fields.');
        }
    }

    function bindSdkEvents() {
        hf.Upon('pp_submitProcess', function (e) {
            $('#place_order').prop('disabled', e.detail).addClass('pp-hf-submitting');
        });

        hf.Upon('pp_responseFromServer', function (e) {
            var detail = e.detail;

            if (detail.errors) {
                var errMsg = detail.errors[0].message || detail.results.description || 'Payment error';
                var errField = detail.errors[0].field || '';
                showFieldError(errMsg + (errField ? ' (' + errField + ')' : ''));
                resetButton();
                paymentSubmitted = false;
                return;
            }

            if (detail.data && detail.data.status_code === '000') {
                var orderId = detail.data.more_info;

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
            showFieldError(isRtl ? 'תוקף הדף פג. אנא רעננ/י את הדף.' : 'Page expired. Please refresh.');
            resetButton();
            paymentSubmitted = false;
        });

        hf.Upon('pp_noAttemptedRemaining', function () {
            showFieldError(isRtl ? 'לא נותרו ניסיונות. אנא רעננ/י את הדף.' : 'No attempts remaining. Please refresh.');
            resetButton();
        });
    }

    // Wait for WooCommerce to finish updating checkout (DOM stable) before initializing
    $(document.body).on('updated_checkout', function () {
        setupHostedFields();
    });

    // Intercept WC classic checkout place_order_success event
    $('form.checkout').on('checkout_place_order_success', function (e, result) {
        if (!result || !result.payplus_slim_hosted_fields || !hf) {
            return true;
        }

        result.redirect = '#payplus-hosted-processing';

        $('form.checkout').removeClass('processing').unblock();

        paymentSubmitted = true;
        hf.SubmitPayment();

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
