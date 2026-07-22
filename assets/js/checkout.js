/**
 * PayPlus Slim — Classic checkout popup/inline payment-page iframe modes.
 *
 * Redirect and iframe_page are handled by process_payment (PayPlus URL or
 * order-pay). Popup/inline return payment_details; this script intercepts
 * checkout_place_order_success, sets result.redirect to a hash (no navigation),
 * and opens the iframe. WC already calls detachUnloadEventsOnSubmit() before
 * this event fires.
 */
(function ($, i18n) {
    "use strict";

    if (typeof payplusSlim === "undefined") {
        return;
    }

    var pollTimer = null;
    var paymentFrameOpen = false;
    var iframeHeight = payplusSlim.iframeHeight || 600;
    var __ = i18n.__;

    function getAjaxUrl(endpoint) {
        return (payplusSlim.ajaxUrl || "").toString().replace("%%endpoint%%", endpoint);
    }

    $("form.checkout").on(
        "checkout_place_order_success",
        function (event, result) {
            if (
                !result ||
                !result.payplus_slim_payment_iframe ||
                !result.payplus_slim_payment_url
            ) {
                return; // Not ours — let WC proceed normally
            }

            // Replace redirect with a hash fragment — WC will do
            // window.location = '#payplus-slim-processing' which is a no-op.
            result.redirect = "#payplus-slim-processing";

            // Unblock the form so user can change payment method after closing
            setTimeout(function () {
                $("form.checkout")
                    .removeClass("processing")
                    .unblock();
            }, 100);

            openPaymentFrame(
                result.payplus_slim_payment_url,
                result.payplus_slim_received_url,
                result.payplus_slim_order_id,
                result.payplus_slim_order_key || "",
                result.payplus_slim_popup ? "popup" : "inline",
                result.payplus_slim_gateway_id || "payplus-slim"
            );
        }
    );

    function openPaymentFrame(paymentUrl, orderReceivedUrl, orderId, orderKey, mode, gatewayId) {
        ensureApplePayBridge();

        if (mode === "inline") {
            openInline(paymentUrl, orderReceivedUrl, orderId, orderKey, gatewayId);
            return;
        }

        openPopup(paymentUrl, orderReceivedUrl, orderId, orderKey);
    }

    function ensureApplePayBridge() {
        if (window.canMakeApplePayPayment || document.getElementById("payplus-slim-apple-pay-bridge")) {
            return;
        }

        var scriptUrl =
            (payplusSlim && payplusSlim.applePayScriptUrl) ||
            (window.payplusSlimApplePayBridge &&
                window.payplusSlimApplePayBridge.scriptUrl);

        if (!scriptUrl) {
            return;
        }

        var script = document.createElement("script");
        script.id = "payplus-slim-apple-pay-bridge";
        script.src = scriptUrl;
        script.async = true;
        document.head.appendChild(script);
    }

    function createIframe(paymentUrl) {
        return $(
            '<iframe class="payplus-slim-payment-iframe" allow="payment *" allowpaymentrequest></iframe>'
        )
            .attr("id", "pp_iframe")
            .attr("src", paymentUrl)
            .attr(
                "title",
                __("Secure PayPlus payment", "payplus-payment-gateway-slim")
            )
            .css({
                border: 0,
                display: "block",
                height: iframeHeight + "px",
                maxWidth: "none",
                width: "100%",
            });
    }

    function openInline(paymentUrl, orderReceivedUrl, orderId, orderKey, gatewayId) {
        removePaymentFrames();

        if (
            gatewayId !== "payplus-slim" &&
            gatewayId !== "payplus-slim-google-pay" &&
            gatewayId !== "payplus-slim-apple-pay"
        ) {
            gatewayId = "payplus-slim";
        }

        var paymentBox = $(
            "li.payment_method_" +
                gatewayId +
                " .payment_box.payment_method_" +
                gatewayId
        ).first();

        if (!paymentBox.length) {
            paymentBox = $(".payment_box.payment_method_" + gatewayId).first();
        }

        if (!paymentBox.length) {
            window.location.href = paymentUrl;
            return;
        }

        paymentBox
            .show()
            .append(
                $('<div class="payplus-slim-inline-frame"></div>').append(
                    createIframe(paymentUrl)
                )
            );

        paymentFrameOpen = true;
        startPolling(orderId, orderKey, orderReceivedUrl);
    }

    function openPopup(paymentUrl, orderReceivedUrl, orderId, orderKey) {
        removePaymentFrames();

        var overlay = $(
            '<div id="payplus-slim-popup-overlay"></div>'
        );
        var container = $(
            '<div id="payplus-slim-popup-container"></div>'
        );
        var closeBtn = $(
            '<button type="button" id="payplus-slim-popup-close">&times;</button>'
        ).attr("aria-label", __("Close", "payplus-payment-gateway-slim"));
        var iframe = createIframe(paymentUrl);

        container.append(closeBtn, iframe);
        overlay.append(container);
        $("body").addClass("payplus-slim-popup-open").append(overlay);
        paymentFrameOpen = true;

        closeBtn.on("click", function () {
            removePaymentFrames();
        });

        overlay.on("click", function (e) {
            if (e.target === overlay[0]) {
                removePaymentFrames();
            }
        });

        $(document).on("keydown.payplusSlim", function (e) {
            if (e.key === "Escape") {
                removePaymentFrames();
            }
        });

        startPolling(orderId, orderKey, orderReceivedUrl);
    }

    function startPolling(orderId, orderKey, orderReceivedUrl) {
        stopPolling();

        pollTimer = setInterval(function () {
            $.get(getAjaxUrl("payplus_slim_check_order"), {
                order_id: orderId,
                order_key: orderKey || "",
                nonce: payplusSlim.pollNonce,
            }).done(function (res) {
                if (res.success && res.data && res.data.completed) {
                    stopPolling();
                    window.location.href = orderReceivedUrl;
                }
            });
        }, 3000);
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    function removePaymentFrames() {
        var wasOpen = paymentFrameOpen;
        paymentFrameOpen = false;
        stopPolling();
        $("body").removeClass("payplus-slim-popup-open");
        $("#payplus-slim-popup-overlay").remove();
        $(".payplus-slim-inline-frame").remove();
        $(document).off("keydown.payplusSlim");
        return wasOpen;
    }

    function resetCheckoutAfterPaymentFrame() {
        if (!removePaymentFrames()) {
            return;
        }

        $("form.checkout")
            .removeClass("processing")
            .unblock();
        $("#place_order")
            .prop("disabled", false)
            .removeClass("disabled");
    }

    $(document.body).on(
        "change.payplusSlim",
        "input[name='payment_method']",
        resetCheckoutAfterPaymentFrame
    );

    // WooCommerce fires update_checkout before recalculating/replacing checkout
    // fragments for shipping, coupons, gift cards, addresses, and totals.
    // A generated PayPlus page belongs to the previous order snapshot and must
    // be closed before that refresh begins.
    $(document.body).on(
        "update_checkout.payplusSlim applied_coupon.payplusSlim removed_coupon.payplusSlim",
        resetCheckoutAfterPaymentFrame
    );
})(jQuery, window.wp.i18n);
