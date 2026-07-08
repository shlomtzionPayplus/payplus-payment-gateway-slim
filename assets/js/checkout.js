/**
 * PayPlus Slim — Classic checkout same-page popup iframe.
 *
 * Uses WooCommerce's official `checkout_place_order_success` event to intercept
 * the payment response. By modifying result.redirect to a hash fragment, WC's
 * own redirect becomes a no-op (hash change = no navigation). WC already calls
 * detachUnloadEventsOnSubmit() before this event fires, so no beforeunload hack
 * is needed.
 */
(function ($) {
    "use strict";

    if (typeof payplusSlim === "undefined") {
        return;
    }

    var pollTimer = null;
    var iframeHeight = payplusSlim.iframeHeight || 600;

    $("form.checkout").on(
        "checkout_place_order_success",
        function (event, result) {
            if (
                !result ||
                !result.payplus_slim_popup ||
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

            openPopup(
                result.payplus_slim_payment_url,
                result.payplus_slim_received_url,
                result.payplus_slim_order_id
            );
        }
    );

    function openPopup(paymentUrl, orderReceivedUrl, orderId) {
        removePopup();

        var overlay = $(
            '<div id="payplus-slim-popup-overlay"></div>'
        );
        var container = $(
            '<div id="payplus-slim-popup-container"></div>'
        );
        var closeBtn = $(
            '<button type="button" id="payplus-slim-popup-close" aria-label="Close">&times;</button>'
        );
        var iframe = $(
            '<iframe id="payplus-slim-iframe" allowpaymentrequest></iframe>'
        )
            .attr("src", paymentUrl)
            .css("height", iframeHeight + "px");

        container.append(closeBtn, iframe);
        overlay.append(container);
        $("body").append(overlay);

        closeBtn.on("click", function () {
            removePopup();
        });

        overlay.on("click", function (e) {
            if (e.target === overlay[0]) {
                removePopup();
            }
        });

        $(document).on("keydown.payplusSlim", function (e) {
            if (e.key === "Escape") {
                removePopup();
            }
        });

        startPolling(orderId, orderReceivedUrl);
    }

    function startPolling(orderId, orderReceivedUrl) {
        stopPolling();

        pollTimer = setInterval(function () {
            $.get(payplusSlim.ajaxUrl, {
                action: "payplus_slim_check_order",
                order_id: orderId,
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

    function removePopup() {
        stopPolling();
        $("#payplus-slim-popup-overlay").remove();
        $(document).off("keydown.payplusSlim");
    }
})(jQuery);
