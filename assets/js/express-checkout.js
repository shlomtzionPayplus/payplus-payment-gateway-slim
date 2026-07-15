/**
 * Classic checkout — PayPlus Slim Google Pay Express (OCC).
 */
(function () {
    "use strict";

    var config = window.payplusSlimExpress || {};
    if (!config.enabled || !window.payplusSlimExpressProtocol) {
        return;
    }

    if (window.payplusSlimExpressProtocol.isFacebookApp()) {
        var root = document.getElementById("payplus-slim-express-checkout");
        if (root) {
            root.remove();
        }
        return;
    }

    var controller = window.payplusSlimExpressProtocol.createController({
        ajaxUrl: config.ajaxUrl,
        nonce: config.nonce,
        iframeUrl: config.iframeUrl,
        currency: config.currency,
        isLocalhost: !!config.isLocalhost,
        getIframe: function () {
            return document.getElementById("googlePayButton");
        },
    });

    controller.bind();
})();
