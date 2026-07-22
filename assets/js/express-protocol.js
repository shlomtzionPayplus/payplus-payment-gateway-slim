/**
 * Shared PayPlus OCC Google Pay express protocol (classic + Blocks).
 * Encoding/charge path matches the full PayPlus plugin; placement is Slim/WC.
 */
(function (window) {
    "use strict";

    function isFacebookApp() {
        var ua = navigator.userAgent || navigator.vendor || "";
        return ua.indexOf("FBAN") > -1 || ua.indexOf("FBAV") > -1;
    }

    function formatProductsGoogle(data) {
        var products = data.products || [];
        var arrayItemGoogle = products.map(function (item) {
            return {
                type: "LINE_ITEM",
                label: item.title,
                status: "FINAL",
                price: (Number(item.priceProductWithoutTax) * Number(item.quantity)).toString(),
            };
        });

        return {
            arrayItemGoogle: arrayItemGoogle,
            totalPrice: parseFloat(data.total),
            totalPriceWithoutTax: parseFloat(data.total_without_tax),
            discountPrice: parseFloat(data.discountPrice || 0),
            taxGlobal: parseFloat(data.taxGlobal || 0),
        };
    }

    function resolveAjaxUrl(ajaxUrl, action) {
        var url = (ajaxUrl || "").toString();
        if (url.indexOf("%%endpoint%%") !== -1) {
            return url.replace("%%endpoint%%", action);
        }
        return url;
    }

    function postJson(ajaxUrl, action, nonce, extra) {
        var url = resolveAjaxUrl(ajaxUrl, action);
        var body = new URLSearchParams();
        // Legacy admin-ajax URLs still need action= in the body.
        if (url === (ajaxUrl || "").toString()) {
            body.set("action", action);
        }
        body.set("nonce", nonce);
        if (extra) {
            Object.keys(extra).forEach(function (key) {
                var value = extra[key];
                if (value !== null && typeof value === "object") {
                    // PHP expects nested obj[foo]=bar for contact / vat payloads.
                    Object.keys(value).forEach(function (sub) {
                        body.set(key + "[" + sub + "]", value[sub] == null ? "" : String(value[sub]));
                    });
                } else if (typeof value !== "undefined") {
                    body.set(key, value == null ? "" : String(value));
                }
            });
        }

        return fetch(url, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: body.toString(),
        }).then(function (r) {
            return r.json();
        });
    }

    /**
     * Flatten ProcessPayment payload for admin-ajax (PHP $_POST['obj']).
     */
    function flattenChargeObj(obj) {
        var flat = {};
        Object.keys(obj).forEach(function (key) {
            var value = obj[key];
            if (value !== null && typeof value === "object" && !Array.isArray(value)) {
                Object.keys(value).forEach(function (sub) {
                    var nested = value[sub];
                    if (nested !== null && typeof nested === "object") {
                        flat[key + "[" + sub + "]"] = JSON.stringify(nested);
                    } else {
                        flat[key + "[" + sub + "]"] = nested == null ? "" : String(nested);
                    }
                });
            } else {
                flat[key] = value == null ? "" : String(value);
            }
        });
        return flat;
    }

    function createController(config) {
        var ajaxUrl = config.ajaxUrl;
        var nonce = config.nonce;
        var iframeUrl = config.iframeUrl;
        var getIframe = config.getIframe;
        var onError = config.onError || function () {};
        var onSuccessRedirect = config.onSuccessRedirect || function (url) {
            window.location.href = url;
        };
        var onClick = config.onClick || function () {};
        var onClose = config.onClose || function () {};
        var globalPayingVat = false;
        var bound = false;

        function showError(msg) {
            onError(msg || "");
            var el = document.getElementById("error-api-payplus");
            if (el) {
                el.innerHTML = msg ? "<p>" + msg + "</p>" : "";
            }
        }

        function handleMessage(event) {
            var iframe = getIframe();
            if (!iframe || !iframeUrl) {
                return;
            }

            var domain;
            try {
                domain = new URL(iframeUrl).origin;
            } catch (e) {
                return;
            }

            if (event.origin !== domain) {
                return;
            }

            var paymentData = event.data;
            if (!paymentData || !paymentData.oneClickCheckoutGooglePay) {
                return;
            }

            var action = paymentData.oneClickCheckoutGooglePay;

            if (action === "ProcessPayment") {
                onClick();
                paymentData = paymentData.data && paymentData.data.paymentData;
                if (!paymentData) {
                    showError("Invalid Google Pay response");
                    iframe.contentWindow.postMessage("PAYMENT_ERROR", "*");
                    onClose();
                    return;
                }

                var token =
                    paymentData.paymentMethodData &&
                    paymentData.paymentMethodData.tokenizationData &&
                    paymentData.paymentMethodData.tokenizationData.token;
                if (token && typeof token === "object") {
                    token = JSON.stringify(token);
                }

                var additionalData = {
                    method: "google-pay",
                    token: token,
                    cardInfo: {
                        info:
                            paymentData.paymentMethodData &&
                            paymentData.paymentMethodData.info,
                    },
                    shipping:
                        (paymentData.shippingOptionData &&
                            paymentData.shippingOptionData.id) ||
                        "shipping--1",
                    paying_vat: globalPayingVat,
                    contact: {
                        customer_name:
                            (paymentData.shippingAddress &&
                                paymentData.shippingAddress.name) ||
                            "",
                        email: paymentData.email || "",
                        phone: "",
                        address:
                            (paymentData.shippingAddress &&
                                paymentData.shippingAddress.address1) ||
                            "",
                        city:
                            (paymentData.shippingAddress &&
                                paymentData.shippingAddress.locality) ||
                            "",
                        country_ISO:
                            (paymentData.shippingAddress &&
                                paymentData.shippingAddress.countryCode) ||
                            "",
                    },
                };

                // Nested POST for PHP: obj[token], obj[contact][email], ...
                var chargeUrl = resolveAjaxUrl(ajaxUrl, "payplus_slim_express_charge");
                var body = new URLSearchParams();
                if (chargeUrl === (ajaxUrl || "").toString()) {
                    body.set("action", "payplus_slim_express_charge");
                }
                body.set("nonce", nonce);
                body.set("obj[method]", additionalData.method);
                body.set("obj[token]", additionalData.token || "");
                body.set("obj[shipping]", additionalData.shipping);
                body.set(
                    "obj[paying_vat]",
                    additionalData.paying_vat ? "true" : "false"
                );
                Object.keys(additionalData.contact).forEach(function (k) {
                    body.set(
                        "obj[contact][" + k + "]",
                        additionalData.contact[k] || ""
                    );
                });
                if (additionalData.cardInfo && additionalData.cardInfo.info) {
                    body.set(
                        "obj[cardInfo][info]",
                        JSON.stringify(additionalData.cardInfo.info)
                    );
                }

                fetch(chargeUrl, {
                    method: "POST",
                    credentials: "same-origin",
                    headers: {
                        "Content-Type": "application/x-www-form-urlencoded",
                    },
                    body: body.toString(),
                })
                    .then(function (r) {
                        return r.json();
                    })
                    .then(function (response) {
                        if (response && response.status === true && response.link) {
                            iframe.contentWindow.postMessage("PAYMENT_SUCCESS", "*");
                            setTimeout(function () {
                                onSuccessRedirect(response.link);
                            }, 400);
                            return;
                        }
                        var msg =
                            (response &&
                                response.payment_response &&
                                response.payment_response.results &&
                                response.payment_response.results.description) ||
                            (response &&
                                response.payment_response &&
                                response.payment_response.data &&
                                response.payment_response.data.message) ||
                            "Payment failed";
                        showError(typeof msg === "string" ? msg : JSON.stringify(msg));
                        iframe.contentWindow.postMessage("PAYMENT_ERROR", "*");
                        onClose();
                    })
                    .catch(function (err) {
                        showError(String(err && err.message ? err.message : err));
                        iframe.contentWindow.postMessage("PAYMENT_ERROR", "*");
                        onClose();
                    });
                return;
            }

            if (action === "getCurrentPrice") {
                showError("");
                postJson(ajaxUrl, "payplus_slim_express_cart_total", nonce)
                    .then(function (res) {
                        var data = (res && res.data) || res || {};
                        if (res && res.success === false) {
                            showError((res.data && res.data.message) || "Cart error");
                            return;
                        }
                        if (data.error || !data.total) {
                            showError("Empty shopping cart");
                            return;
                        }
                        if (config.isLocalhost) {
                            showError("You cannot use a local server");
                            return;
                        }

                        var formatted = formatProductsGoogle(data);
                        var shipping = data.shipping || {
                            all: [
                                {
                                    id: -1,
                                    title: "Shipping Delivery",
                                    cost_without_tax: "0",
                                    cost_with_tax: "0",
                                },
                            ],
                        };

                        // OCC looks up cost_with_tax by country and/or shipping.all.
                        if (!shipping.all || !shipping.all.length) {
                            shipping.all = [
                                {
                                    id: -1,
                                    title: "Shipping Delivery",
                                    cost_without_tax: "0",
                                    cost_with_tax: "0",
                                },
                            ];
                        }

                        iframe.contentWindow.postMessage(
                            {
                                startProcess: true,
                                host: window.location.host,
                                totalPriceWithoutTax: formatted.totalPriceWithoutTax,
                                taxProductsAmount: Number(formatted.taxGlobal).toFixed(2),
                                currencyCode: data.currency || config.currency,
                                shipping: shipping,
                                products: formatted.arrayItemGoogle,
                                discount: formatted.discountPrice,
                            },
                            "*"
                        );
                    })
                    .catch(function (err) {
                        showError(String(err && err.message ? err.message : err));
                    });
                return;
            }

            if (action === "getPayingVat") {
                var contact =
                    (paymentData.data && paymentData.data.contact) || {};
                postJson(ajaxUrl, "payplus_slim_express_vat", nonce, {
                    obj: contact,
                })
                    .then(function (res) {
                        var paying =
                            (res && res.data && res.data.paying_vat) ||
                            (res && res.paying_vat) ||
                            false;
                        globalPayingVat = !!paying;
                        iframe.contentWindow.postMessage(
                            { paying_vat_check: !!paying },
                            "*"
                        );
                    })
                    .catch(function (err) {
                        showError(String(err && err.message ? err.message : err));
                    });
                return;
            }

            showError("Server failure, please contact the site administrator");
        }

        return {
            isFacebookApp: isFacebookApp,
            bind: function () {
                if (bound) {
                    return;
                }
                bound = true;
                window.addEventListener("message", handleMessage);
            },
            unbind: function () {
                if (!bound) {
                    return;
                }
                bound = false;
                window.removeEventListener("message", handleMessage);
            },
            showError: showError,
        };
    }

    window.payplusSlimExpressProtocol = {
        isFacebookApp: isFacebookApp,
        createController: createController,
    };
})(window);
