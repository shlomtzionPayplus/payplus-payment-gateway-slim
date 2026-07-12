/**
 * PayPlus Slim admin settings: toggle sections by display mode.
 */
(function ($) {
    "use strict";

    function getDisplayMode() {
        return $("#woocommerce_payplus-slim_display_mode").val() || "redirect";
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

        toggleRows($(".payplus-slim-field-embedded"), isEmbedded);
        toggleRows($(".payplus-slim-section-embedded"), isEmbedded);

        toggleRows($(".payplus-slim-field-iframe"), isIframe);
        toggleRows($(".payplus-slim-field-payment-page"), isPaymentPage);
    }

    $(function () {
        if (!$("#woocommerce_payplus-slim_display_mode").length) {
            return;
        }

        syncVisibility();
        $(document.body).on(
            "change",
            "#woocommerce_payplus-slim_display_mode",
            syncVisibility
        );
    });
})(jQuery);
