/**
 * PayPlus Slim — Apple Pay parent-page bridge.
 *
 * PayPlus payment-page iframes postMessage the storefront; this script starts
 * ApplePaySession on the parent origin (required by Apple) and relays tokens back.
 */
(function (window, document) {
    "use strict";

    var currentScript = document.currentScript;

    function getUrlParameter(name) {
        var query = window.location.search.substring(1);
        var pairs = query.split("&");
        var i;
        var pair;

        for (i = 0; i < pairs.length; i++) {
            pair = pairs[i].split("=");
            if (pair[0] === name) {
                return pair[1] === undefined ? true : decodeURIComponent(pair[1]);
            }
        }

        return false;
    }

    function getScriptUrlParameter(name) {
        if (!currentScript || !currentScript.src) {
            return false;
        }

        var src = currentScript.src;
        var qIndex = src.indexOf("?");
        if (qIndex === -1) {
            return false;
        }

        var pairs = src.substring(qIndex + 1).split("&");
        var i;
        var pair;

        for (i = 0; i < pairs.length; i++) {
            pair = pairs[i].split("=");
            if (pair[0] === name) {
                return pair[1] === undefined ? true : decodeURIComponent(pair[1]);
            }
        }

        return false;
    }

    function getPayPlusIframeId() {
        var fromUrl = getUrlParameter("pp_iframe");
        if (fromUrl && typeof fromUrl === "string") {
            return fromUrl;
        }

        var fromScript = getScriptUrlParameter("pp_iframe");
        if (fromScript && typeof fromScript === "string") {
            return fromScript;
        }

        return null;
    }

    function resolvePayPlusIframe() {
        var iframeId = getPayPlusIframeId();
        var iframe;

        if (iframeId) {
            iframe = document.getElementById(iframeId);
            if (iframe && iframe.tagName === "IFRAME") {
                return iframe;
            }
        }

        iframe = document.getElementById("pp_iframe");
        if (iframe && iframe.tagName === "IFRAME") {
            return iframe;
        }

        var iframes = document.getElementsByTagName("iframe");
        if (iframes.length === 1) {
            return iframes[0];
        }

        return null;
    }

    function setGlobalIframe(iframe) {
        if (iframe && window.pp_iframe !== iframe) {
            window.pp_iframe = iframe;
            window.dispatchEvent(
                new CustomEvent("payplus:iframe-ready", {
                    detail: { iframe: iframe },
                })
            );
        }
    }

    function ensureIframeReady() {
        var iframe = resolvePayPlusIframe();
        if (iframe) {
            setGlobalIframe(iframe);
        }
        return iframe;
    }

    function watchForIframe() {
        ensureIframeReady();

        var attach = function () {
            var root = document.body || document.documentElement;
            if (!root) {
                window.setTimeout(attach, 50);
                return;
            }

            var observer = new MutationObserver(function () {
                if (window.pp_iframe && !document.contains(window.pp_iframe)) {
                    window.pp_iframe = null;
                }
                ensureIframeReady();
            });

            observer.observe(root, { childList: true, subtree: true });
        };

        attach();
    }

    watchForIframe();

    window.addEventListener("message", function (event) {
        var data = event.data;
        var iframe = window.pp_iframe || ensureIframeReady();
        if (!iframe) {
            return;
        }

        var contentWindow = iframe.contentWindow;
        if (!contentWindow) {
            return;
        }

        if (data && data.canMakePaymentsPayPlus === "start") {
            if (!window.ApplePaySession) {
                console.log("ApplePaySession not available on this device/browser");
                return;
            }

            try {
                var session = new ApplePaySession(3, data.data.request);
                window.a_session = session;

                session.onvalidatemerchant = function (validateEvent) {
                    contentWindow.postMessage(
                        {
                            onmerchantPayPlusAppPay: "success",
                            urlValidationAP: validateEvent.validationURL,
                        },
                        "*"
                    );
                };

                session.onpaymentauthorized = function (authEvent) {
                    contentWindow.postMessage(
                        {
                            onpaymentauthorizedPayPlusAppPay: "success",
                            token: authEvent.payment.token.paymentData,
                        },
                        "*"
                    );
                };

                session.oncancel = function () {
                    window.a_session = null;
                    contentWindow.postMessage(
                        { oncancelPayPlusAppPay: "success" },
                        "*"
                    );
                };

                session.begin();
            } catch (error) {
                console.log("ApplePaySession error:", error);
            }
            return;
        }

        if (data && data.returnValidateMerchantPayPlusAppPay === "success") {
            if (
                window.a_session &&
                data.data &&
                data.data.session
            ) {
                window.a_session.completeMerchantValidation(data.data.session);
            }
            return;
        }

        if (data && data.returnRespTransactionPayPlusAppPay === "success") {
            if (!window.a_session || !data.data || !data.data.response) {
                return;
            }

            var ok = data.data.response.status === "success";
            window.a_session.completePayment({
                status: ok
                    ? window.ApplePaySession.STATUS_SUCCESS
                    : window.ApplePaySession.STATUS_FAILURE,
            });
        }
    });

    window.canMakeApplePayPayment = function canMakeApplePayPayment() {
        return !!window.ApplePaySession;
    };
})(window, document);
