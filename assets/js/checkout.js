/**
 * PayPlus Slim — Classic checkout same-page popup iframe.
 *
 * Intercepts the WooCommerce checkout AJAX response BEFORE WooCommerce
 * processes it. When a popup response is detected, opens the payment iframe
 * overlay on top of the current checkout page.
 */
(function ($) {
    "use strict";

    if (typeof payplusSlim === "undefined") {
        return;
    }

    var pollTimer = null;
    var iframeHeight = payplusSlim.iframeHeight || 600;

    // Intercept WooCommerce's checkout AJAX before it processes the response.
    // $.ajaxPrefilter lets us replace the success callback.
    $.ajaxPrefilter(function (options, originalOptions) {
        if (!options.url || options.url.indexOf("wc-ajax=checkout") === -1) {
            return;
        }

        var originalSuccess = originalOptions.success;

        options.success = function (result) {
            if (
                result &&
                result.result === "success" &&
                result.payplus_slim_popup &&
                result.payplus_slim_payment_url
            ) {
                // Detach WC's beforeunload handler — order is already placed,
                // any navigation from here (polling redirect or iframe postMessage)
                // should proceed without the "Leave site?" dialog.
                $(window).off("beforeunload");
                window.onbeforeunload = null;

                // Re-enable the checkout form so user can retry if they close
                $("form.checkout")
                    .removeClass("processing")
                    .unblock();

                openPopup(
                    result.payplus_slim_payment_url,
                    result.payplus_slim_received_url,
                    result.payplus_slim_order_id
                );
                return; // Don't call originalSuccess — prevents WC redirect
            }

            // Not our response — pass through to WooCommerce
            if (typeof originalSuccess === "function") {
                originalSuccess(result);
            }
        };
    });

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
            })
                .done(function (res) {
                    if (res.success && res.data && res.data.completed) {
                        stopPolling();
                        $(window).off("beforeunload");
                        window.onbeforeunload = null;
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
