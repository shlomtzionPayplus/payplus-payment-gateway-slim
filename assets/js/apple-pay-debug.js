/**
 * PayPlus Slim — Apple Pay parent-page debug helper.
 *
 * Enable with ?payplus_ap_debug=1 (or localStorage payplus_ap_debug=1).
 * Inspect via Mac Safari → Develop → [Simulator|iPhone].
 */
(() => {
    "use strict";

    const params = new URLSearchParams(window.location.search);
    const enabled =
        params.get("payplus_ap_debug") === "1" ||
        window.localStorage.getItem("payplus_ap_debug") === "1" ||
        !!(window.payplusSlimApplePayBridge && window.payplusSlimApplePayBridge.debug);

    if (!enabled) {
        return;
    }

    const tag = "[PayPlus ApplePay debug]";
    let lastIframeSignature = "";

    const snapshot = () => ({
        href: window.location.href,
        protocol: window.location.protocol,
        host: window.location.host,
        isSecureContext: window.isSecureContext,
        hasApplePaySession: typeof window.ApplePaySession !== "undefined",
        canMakePayments:
            typeof window.ApplePaySession !== "undefined" &&
            typeof window.ApplePaySession.canMakePayments === "function"
                ? window.ApplePaySession.canMakePayments()
                : null,
        supportsVersion3:
            typeof window.ApplePaySession !== "undefined" &&
            typeof window.ApplePaySession.supportsVersion === "function"
                ? window.ApplePaySession.supportsVersion(3)
                : null,
        supportsVersion14:
            typeof window.ApplePaySession !== "undefined" &&
            typeof window.ApplePaySession.supportsVersion === "function"
                ? window.ApplePaySession.supportsVersion(14)
                : null,
        bridgeLoaded: typeof window.canMakeApplePayPayment === "function",
        userAgent: navigator.userAgent,
    });

    const describeIframe = (iframe) => {
        if (!iframe) {
            return null;
        }
        return {
            id: iframe.id || "",
            src: iframe.getAttribute("src") || "",
            allow: iframe.getAttribute("allow") || "",
            allowpaymentrequest: iframe.hasAttribute("allowpaymentrequest"),
            sandbox: iframe.getAttribute("sandbox") || "",
        };
    };

    const isLocalishHost = (host) =>
        /(^localhost$|\.test$|\.local$|\.localhost$|^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.))/i.test(
            host
        );

    console.info(tag, "enabled", snapshot());
    if (isLocalishHost(window.location.host)) {
        console.warn(
            tag,
            "Local/dev hostname detected (" +
                window.location.host +
                "). Apple merchant validation usually fails unless this exact host is registered with Apple/PayPlus. Session can still be created, then the sheet dies during validation."
        );
    }

    const logIframes = () => {
        const iframes = Array.from(document.querySelectorAll("iframe")).map(
            (iframe) => describeIframe(iframe)
        );
        const signature = JSON.stringify(iframes);
        if (signature === lastIframeSignature) {
            return;
        }
        lastIframeSignature = signature;
        console.info(tag, "iframes", iframes);
    };

    logIframes();

    const observer = new MutationObserver(() => logIframes());
    if (document.documentElement) {
        observer.observe(document.documentElement, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ["allow", "allowpaymentrequest", "src", "sandbox"],
        });
    }

    const classifyMessage = (data) => {
        if (data.canMakePaymentsPayPlus) {
            return "1) iframe asked parent to start ApplePaySession (" + data.canMakePaymentsPayPlus + ")";
        }
        if (data.onmerchantPayPlusAppPay || data.returnValidateMerchantPayPlusAppPay) {
            return "2) merchant validation exchange";
        }
        if (data.onpaymentauthorizedPayPlusAppPay) {
            return "3) payment authorized";
        }
        if (data.oncancelPayPlusAppPay || data.returnRespTransactionPayPlusAppPay) {
            return "4) cancel / transaction response";
        }
        return "other Apple/PayPlus message";
    };

    window.addEventListener("message", (event) => {
        const data = event.data;
        if (!data || typeof data !== "object") {
            return;
        }

        const keys = Object.keys(data);
        const interesting = keys.some((key) =>
            /apple|payplus|canMakePayments|merchant|paymentauthorized|cancel|Validate|token/i.test(
                key
            )
        );
        if (!interesting) {
            return;
        }

        console.info(tag, classifyMessage(data), {
            origin: event.origin,
            keys,
            data,
            iframe: describeIframe(
                window.pp_iframe || document.getElementById("pp_iframe")
            ),
            snapshot: snapshot(),
        });
    });

    const instrumentSession = (session) => {
        const originalBegin = session.begin && session.begin.bind(session);
        if (originalBegin) {
            session.begin = function beginDebug() {
                console.info(tag, "session.begin() called — sheet should appear now");
                try {
                    return originalBegin();
                } catch (error) {
                    console.error(tag, "session.begin() FAILED", error);
                    throw error;
                }
            };
        }

        const originalCompleteMerchantValidation =
            session.completeMerchantValidation &&
            session.completeMerchantValidation.bind(session);
        if (originalCompleteMerchantValidation) {
            session.completeMerchantValidation = function completeMerchantValidationDebug(
                merchantSession
            ) {
                console.info(tag, "session.completeMerchantValidation()", {
                    hasMerchantSession: !!merchantSession,
                    merchantSessionPreview:
                        typeof merchantSession === "string"
                            ? merchantSession.slice(0, 180)
                            : merchantSession,
                });
                try {
                    return originalCompleteMerchantValidation(merchantSession);
                } catch (error) {
                    console.error(
                        tag,
                        "session.completeMerchantValidation() FAILED",
                        error
                    );
                    throw error;
                }
            };
        }

        const wrapHandler = (name) => {
            let current = session[name];
            Object.defineProperty(session, name, {
                configurable: true,
                enumerable: true,
                get() {
                    return current;
                },
                set(handler) {
                    console.info(tag, "handler assigned:", name);
                    current =
                        typeof handler === "function"
                            ? function wrappedHandler(event) {
                                  console.info(tag, name + " fired", event || null);
                                  return handler.call(this, event);
                              }
                            : handler;
                },
            });
        };

        ["onvalidatemerchant", "onpaymentauthorized", "oncancel"].forEach(wrapHandler);
        return session;
    };

    if (typeof window.ApplePaySession === "function") {
        const OriginalSession = window.ApplePaySession;
        const WrappedSession = function ApplePaySessionDebug(...args) {
            console.info(tag, "new ApplePaySession()", {
                version: args[0],
                request: args[1],
                snapshot: snapshot(),
            });
            try {
                const session = instrumentSession(new OriginalSession(...args));
                console.info(tag, "ApplePaySession created OK");
                window.setTimeout(() => {
                    if (!window.a_session) {
                        console.warn(
                            tag,
                            "No window.a_session after create — bridge may not have stored the session"
                        );
                    }
                }, 0);
                return session;
            } catch (error) {
                console.error(tag, "ApplePaySession constructor FAILED", error);
                throw error;
            }
        };
        WrappedSession.prototype = OriginalSession.prototype;
        Object.keys(OriginalSession).forEach((key) => {
            try {
                WrappedSession[key] = OriginalSession[key];
            } catch (error) {}
        });
        [
            "canMakePayments",
            "canMakePaymentsWithActiveCard",
            "supportsVersion",
            "STATUS_SUCCESS",
            "STATUS_FAILURE",
        ].forEach((key) => {
            if (key in OriginalSession) {
                WrappedSession[key] = OriginalSession[key];
            }
        });
        window.ApplePaySession = WrappedSession;
        console.info(tag, "wrapped ApplePaySession constructor");
    } else {
        console.warn(
            tag,
            "ApplePaySession is undefined — sheet cannot open on this page/context"
        );
    }

    window.payplusSlimApplePayDebugDump = () => {
        logIframes();
        return snapshot();
    };
})();
