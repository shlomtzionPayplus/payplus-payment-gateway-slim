/**
 * PayPlus Slim order-pay page: popup close handling and order status polling.
 * PayPlus return navigation happens inside the iframe, so the top-level page
 * polls the order and redirects once the callback has completed it.
 */
(function () {
    "use strict";

    var config = window.payplusSlimOrderPay;
    if (!config || !config.pollUrl) {
        return;
    }

    var timer = null;

    function stopPolling() {
        if (timer) {
            window.clearInterval(timer);
            timer = null;
        }
    }

    function closePopup() {
        var overlay = document.getElementById("payplus-slim-popup-overlay");
        if (overlay) {
            overlay.remove();
        }
        stopPolling();
    }

    var closeBtn = document.getElementById("payplus-slim-popup-close");
    if (closeBtn) {
        closeBtn.addEventListener("click", function () {
            closePopup();
            window.location.href = config.checkoutUrl;
        });
    }

    timer = window.setInterval(function () {
        var url = new URL(config.pollUrl, window.location.origin);
        url.searchParams.set("order_id", String(config.orderId));
        url.searchParams.set("order_key", config.orderKey);
        url.searchParams.set("nonce", config.pollNonce);

        window.fetch(url.toString(), { credentials: "same-origin" })
            .then(function (response) { return response.json(); })
            .then(function (response) {
                if (response.success && response.data && response.data.completed) {
                    closePopup();
                    window.location.assign(config.orderReceivedUrl);
                }
            })
            .catch(function () {});
    }, 3000);
})();
