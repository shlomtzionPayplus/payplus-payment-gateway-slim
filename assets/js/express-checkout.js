/**
 * Classic checkout — PayPlus Slim Google Pay Express (OCC).
 */
(function () {
    "use strict";

    var config = window.payplusSlimExpress || {};
    if (!config.enabled || !window.payplusSlimExpressProtocol) {
        return;
    }

    function removeExpress() {
        var root = document.getElementById("payplus-slim-express-checkout");
        if (root) {
            root.remove();
        }
    }

    if (window.payplusSlimExpressProtocol.isFacebookApp()) {
        removeExpress();
        return;
    }

    var canMake =
        typeof window.payplusSlimGooglePayCanMakePayment === "function"
            ? window.payplusSlimGooglePayCanMakePayment()
            : Promise.resolve(false);

    canMake.then(function (ok) {
        if (!ok) {
            removeExpress();
            return;
        }

        var controller = window.payplusSlimExpressProtocol.createController({
            ajaxUrl: config.ajaxUrl,
            nonce: config.nonce,
            iframeUrl: config.iframeUrl,
            currency: config.currency,
            isLocalhost: !!config.isLocalhost,
            getIframe: function () {
                return document.getElementById("payplus-slim-express-google-pay");
            },
        });

        controller.bind();
    });
})();
