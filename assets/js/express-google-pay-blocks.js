/**
 * Blocks — PayPlus Slim Google Pay as a WooCommerce express payment method.
 * Lands in checkout-express-payment-block via registerExpressPaymentMethod.
 */
((registry, settings, element, i18n) => {
    "use strict";

    const { registerExpressPaymentMethod } = registry;
    const { getSetting } = settings;
    const { createElement, useEffect, useRef } = element;
    const { __ } = i18n;

    const gatewayData = getSetting("payplus-slim-express-google-pay_data", {});
    if (!gatewayData.enabled || !window.payplusSlimExpressProtocol) {
        return;
    }

    if (window.payplusSlimExpressProtocol.isFacebookApp()) {
        return;
    }

    const ExpressContent = (props) => {
        const iframeRef = useRef(null);
        const controllerRef = useRef(null);
        const { onClick, onClose, onError } = props || {};

        useEffect(() => {
            const controller = window.payplusSlimExpressProtocol.createController({
                ajaxUrl: gatewayData.ajaxUrl,
                nonce: gatewayData.nonce,
                iframeUrl: gatewayData.iframeUrl,
                currency: gatewayData.currency,
                isLocalhost: !!gatewayData.isLocalhost,
                getIframe: () => iframeRef.current,
                onClick: typeof onClick === "function" ? onClick : () => {},
                onClose: typeof onClose === "function" ? onClose : () => {},
                onError: function (msg) {
                    if (typeof onError === "function" && msg) {
                        onError(msg);
                    }
                },
            });
            controllerRef.current = controller;
            controller.bind();
            return () => {
                controller.unbind();
            };
        }, [onClick, onClose, onError]);

        return createElement(
            "div",
            { className: "payplus-slim-express-blocks" },
            createElement("iframe", {
                ref: iframeRef,
                id: "payplus-slim-express-google-pay",
                className: "payplus-slim-express-blocks__iframe",
                allow: "payment *",
                sandbox: "allow-forms allow-scripts allow-same-origin allow-popups",
                allowPaymentRequest: true,
                src: gatewayData.iframeUrl,
                title: __("Google Pay", "payplus-payment-gateway-slim"),
                frameBorder: "0",
            })
        );
    };

    registerExpressPaymentMethod({
        name: "payplus-slim-express-google-pay",
        paymentMethodId: "payplus-slim",
        gatewayId: "payplus-slim",
        title: __("Google Pay", "payplus-payment-gateway-slim"),
        description: __(
            "Pay quickly with Google Pay.",
            "payplus-payment-gateway-slim"
        ),
        content: createElement(ExpressContent),
        edit: createElement(ExpressContent),
        // Google Pay availability via isReadyToPay (async Promise).
        canMakePayment: () => {
            if (
                !gatewayData.enabled ||
                window.payplusSlimExpressProtocol.isFacebookApp()
            ) {
                return false;
            }
            if (typeof window.payplusSlimGooglePayCanMakePayment !== "function") {
                return false;
            }
            return window.payplusSlimGooglePayCanMakePayment();
        },
        supports: {
            features: gatewayData.supports || ["products"],
            style: [],
        },
    });
})(
    window.wc.wcBlocksRegistry,
    window.wc.wcSettings,
    window.wp.element,
    window.wp.i18n
);
