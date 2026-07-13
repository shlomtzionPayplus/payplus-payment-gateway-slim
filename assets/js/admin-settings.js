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
    }

    $(function () {
        if (!$("#woocommerce_payplus-slim_display_mode").length) {
            return;
        }

        syncVisibility();
        $(document.body).on(
            "change",
            "#woocommerce_payplus-slim_display_mode, #woocommerce_payplus-slim_api_test_mode, #woocommerce_payplus-slim_enable_google_pay_button, #woocommerce_payplus-slim_enable_apple_pay_button",
            syncVisibility
        );
    });
})(jQuery);
