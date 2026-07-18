/**
 * PayPlus Slim admin settings: toggle sections by display mode / environment.
 */
(function ($) {
    "use strict";

    function getDisplayMode() {
        return $("#woocommerce_payplus-slim_display_mode").val() || "redirect";
    }

    function isSandboxEnvironment() {
        return $("#woocommerce_payplus-slim_api_test_mode").val() === "yes";
    }

    function toggleRows($fields, show) {
        $fields.each(function () {
            $(this).closest("tr").toggle(!!show);
        });
    }

    function syncVisibility() {
        var mode = getDisplayMode();
        var isEmbedded = mode === "embedded";
        var isIframe =
            ["inline_iframe", "iframe_page", "popup_iframe"].indexOf(mode) !== -1;
        var isPaymentPage = !isEmbedded;
        var isSandbox = isSandboxEnvironment();

        toggleRows($(".payplus-slim-field-embedded"), isEmbedded);
        toggleRows($(".payplus-slim-section-embedded"), isEmbedded);

        toggleRows($(".payplus-slim-field-iframe"), isIframe);
        toggleRows($(".payplus-slim-field-payment-page"), isPaymentPage);

        toggleRows($(".payplus-slim-field-production"), !isSandbox);
        toggleRows($(".payplus-slim-field-sandbox"), isSandbox);

        var googlePayEnabled = $(
            "#woocommerce_payplus-slim_enable_google_pay_button"
        ).is(":checked");
        toggleRows($(".payplus-slim-field-google-pay"), googlePayEnabled);

        var applePayEnabled = $(
            "#woocommerce_payplus-slim_enable_apple_pay_button"
        ).is(":checked");
        toggleRows($(".payplus-slim-field-apple-pay"), applePayEnabled);

        var payingVat =
            $("#woocommerce_payplus-slim_paying_vat").val() || "yes";
        var showFallback = payingVat === "yes" || payingVat === "il_only";
        toggleRows($(".payplus-slim-field-fallback-vat"), showFallback);

        var fallbackEnabled = $(
            "#woocommerce_payplus-slim_fallback_vat_enabled"
        ).is(":checked");
        toggleRows(
            $(".payplus-slim-field-fallback-vat-pct"),
            showFallback && fallbackEnabled
        );

        ensureNoPassVatWarning();
        $(".payplus-slim-vat-no-pass-warning").toggleClass(
            "is-visible",
            payingVat === "no"
        );
        $(".payplus-slim-vat-no-pass-note").toggle(payingVat === "no");
    }

    function ensureNoPassVatWarning() {
        var $select = $("#woocommerce_payplus-slim_paying_vat");
        if (!$select.length || $(".payplus-slim-vat-no-pass-warning").length) {
            return;
        }

        var message =
            (window.payplusSlimAdmin &&
                window.payplusSlimAdmin.i18n &&
                window.payplusSlimAdmin.i18n.noPassVatWarning) ||
            "Do not pass: no VAT will be sent to PayPlus.";

        $select.after(
            $("<p/>", {
                class: "payplus-slim-vat-no-pass-warning description",
                text: message,
            })
        );
    }

    function bindExpressGooglePayInit() {
        var $checkbox = $("#woocommerce_payplus-slim_express_enable_google_pay");
        if (!$checkbox.length || !window.payplusSlimAdmin) {
            return;
        }

        $checkbox.on("change", function (event) {
            event.preventDefault();
            var $self = $(this);
            var checked = $self.prop("checked");
            var $error = $(".error-express-checkout");
            var $loading = $(".loading-express");

            $error.html("");
            if (!checked) {
                return;
            }

            $loading.fadeIn();
            $.ajax({
                type: "post",
                dataType: "json",
                url: window.payplusSlimAdmin.ajaxUrl,
                data: {
                    action: "payplus_slim_express_initialized",
                    method: "google-pay",
                    nonce: window.payplusSlimAdmin.nonce,
                },
                success: function (response) {
                    $loading.fadeOut();
                    if (!response || !response.status) {
                        var description =
                            (response &&
                                response.response_initialized &&
                                response.response_initialized.results &&
                                response.response_initialized.results.description) ||
                            "Express Checkout initialization failed";
                        if (description && typeof description === "object") {
                            description =
                                description.description || JSON.stringify(description);
                        }
                        $error.html("<b>PayPlus error: </b>" + description);
                        $self.prop("checked", false);
                    }
                },
                error: function () {
                    $loading.fadeOut();
                    $error.html(
                        "<b>PayPlus error: </b>Could not reach PayPlus to initialize Google Pay."
                    );
                    $self.prop("checked", false);
                },
            });
        });
    }

    $(function () {
        if (!$("#woocommerce_payplus-slim_display_mode").length) {
            return;
        }

        syncVisibility();
        bindExpressGooglePayInit();
        $(document.body).on(
            "change",
            "#woocommerce_payplus-slim_display_mode, #woocommerce_payplus-slim_api_test_mode, #woocommerce_payplus-slim_enable_google_pay_button, #woocommerce_payplus-slim_enable_apple_pay_button, #woocommerce_payplus-slim_paying_vat, #woocommerce_payplus-slim_fallback_vat_enabled",
            syncVisibility
        );

        // Remember Charge's Successful Order Status so Auth's On Hold default
        // can be reverted when switching back.
        var $status = $("#woocommerce_payplus-slim_successful_order_status");
        var $type = $("#woocommerce_payplus-slim_transaction_type");
        var lastChargeSuccessfulStatus = "processing";

        if ($status.length && $type.length) {
            if (String($type.val()) !== "2") {
                lastChargeSuccessfulStatus = $status.val() || "processing";
            }

            $status.on("change", function () {
                if (String($type.val()) !== "2") {
                    lastChargeSuccessfulStatus = $(this).val() || "processing";
                }
            });

            $type.on("change", function () {
                if (!$status.length) {
                    return;
                }
                if (String($(this).val()) === "2") {
                    lastChargeSuccessfulStatus = $status.val() || "processing";
                    $status.val("on-hold");
                } else {
                    $status.val(lastChargeSuccessfulStatus);
                }
            });
        }
    });
})(jQuery);
