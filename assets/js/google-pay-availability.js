/**
 * Google Pay availability helper.
 *
 * Uses Google's PaymentsClient.isReadyToPay(), with Payment Request API as a
 * fallback. Facebook in-app browsers are always excluded.
 */
(function (window) {
    "use strict";

    var cached = null;
    var inflight = null;
    var PAY_JS = "https://pay.google.com/gp/p/js/pay.js";

    function isFacebookApp() {
        var ua = navigator.userAgent || navigator.vendor || "";
        return ua.indexOf("FBAN") > -1 || ua.indexOf("FBAV") > -1;
    }

    function getConfig() {
        return window.payplusSlimGooglePayAvailability || {};
    }

    function getEnvironment() {
        return getConfig().environment === "TEST" ? "TEST" : "PRODUCTION";
    }

    function loadPayJs() {
        if (
            window.google &&
            window.google.payments &&
            window.google.payments.api &&
            window.google.payments.api.PaymentsClient
        ) {
            return Promise.resolve();
        }

        return new Promise(function (resolve, reject) {
            var existing = document.querySelector(
                'script[data-payplus-slim-google-pay-js="1"]'
            );
            if (existing) {
                existing.addEventListener("load", function () {
                    resolve();
                });
                existing.addEventListener("error", function () {
                    reject(new Error("Google Pay JS failed to load"));
                });
                return;
            }

            var script = document.createElement("script");
            script.src = PAY_JS;
            script.async = true;
            script.setAttribute("data-payplus-slim-google-pay-js", "1");
            script.onload = function () {
                resolve();
            };
            script.onerror = function () {
                reject(new Error("Google Pay JS failed to load"));
            };
            document.head.appendChild(script);
        });
    }

    function isReadyToPayViaGoogle() {
        return loadPayJs().then(function () {
            var client = new window.google.payments.api.PaymentsClient({
                environment: getEnvironment(),
            });

            // Only show when a usable wallet / instrument is present.
            return client.isReadyToPay({
                apiVersion: 2,
                apiVersionMinor: 0,
                allowedPaymentMethods: [
                    {
                        type: "CARD",
                        parameters: {
                            allowedAuthMethods: ["PAN_ONLY", "CRYPTOGRAM_3DS"],
                            allowedCardNetworks: [
                                "AMEX",
                                "DISCOVER",
                                "JCB",
                                "MASTERCARD",
                                "VISA",
                            ],
                        },
                    },
                ],
                existingPaymentMethodRequired: true,
            });
        });
    }

    function canMakePaymentViaPaymentRequest() {
        if (typeof window.PaymentRequest !== "function") {
            return Promise.resolve(false);
        }

        var currency = (getConfig().currency || "USD").toUpperCase();
        var request;

        try {
            request = new window.PaymentRequest(
                [
                    {
                        supportedMethods: "https://google.com/pay",
                        data: {
                            environment: getEnvironment(),
                            apiVersion: 2,
                            apiVersionMinor: 0,
                            allowedPaymentMethods: [
                                {
                                    type: "CARD",
                                    parameters: {
                                        allowedAuthMethods: [
                                            "PAN_ONLY",
                                            "CRYPTOGRAM_3DS",
                                        ],
                                        allowedCardNetworks: [
                                            "AMEX",
                                            "DISCOVER",
                                            "JCB",
                                            "MASTERCARD",
                                            "VISA",
                                        ],
                                    },
                                },
                            ],
                        },
                    },
                ],
                {
                    total: {
                        label: "Total",
                        amount: { currency: currency, value: "0.00" },
                    },
                }
            );
        } catch (e) {
            return Promise.resolve(false);
        }

        return request
            .canMakePayment()
            .then(function (result) {
                return !!result;
            })
            .catch(function () {
                return false;
            });
    }

    function canMakePayment() {
        if (cached !== null) {
            return Promise.resolve(cached);
        }

        if (inflight) {
            return inflight;
        }

        if (isFacebookApp()) {
            cached = false;
            return Promise.resolve(false);
        }

        inflight = isReadyToPayViaGoogle()
            .then(function (response) {
                return !!(response && response.result);
            })
            .catch(function () {
                // Fallback when pay.js is blocked — Payment Request API.
                return canMakePaymentViaPaymentRequest();
            })
            .then(function (ok) {
                cached = !!ok;
                inflight = null;
                return cached;
            });

        return inflight;
    }

    function hideListIfUnavailable() {
        return canMakePayment().then(function (ok) {
            if (!ok && document.body) {
                document.body.classList.add("payplus-slim-hide-google-pay-list");
            }
            return ok;
        });
    }

    window.payplusSlimGooglePayCanMakePayment = canMakePayment;
    window.payplusSlimGooglePayHideListIfUnavailable = hideListIfUnavailable;
})(window);
