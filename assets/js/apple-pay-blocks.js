/**
 * Apple Pay payment-page option for WooCommerce Blocks.
 *
 * This is not native express checkout. WooCommerce creates the order through
 * the normal gateway lifecycle, then the existing PayPlus payment page opens
 * with Apple Pay as its only charge method.
 */
((registry, settings, element, i18n, data, blocksData) => {
    "use strict";

    const { registerPaymentMethod } = registry;
    const { getSetting } = settings;
    const { createElement, Fragment, useCallback, useEffect, useRef, useState, createPortal } =
        element;
    const { __ } = i18n;
    const { dispatch } = data;
    const { CHECKOUT_STORE_KEY, PAYMENT_STORE_KEY, CART_STORE_KEY } = blocksData;
    const gatewayData = getSetting("payplus-slim-apple-pay_data", {});
    const title =
        gatewayData.title ||
        __("Pay with Apple Pay", "payplus-payment-gateway-slim");
    const description = gatewayData.description || "";
    const displayMode = gatewayData.displayMode || "redirect";
    const iframeHeight = gatewayData.iframeHeight || 600;

    // Show only when the browser reports Apple Pay is usable.
    const canMakeApplePayPayments = () => {
        try {
            return !!(
                window.ApplePaySession &&
                typeof window.ApplePaySession.canMakePayments === "function" &&
                window.ApplePaySession.canMakePayments()
            );
        } catch (e) {
            return false;
        }
    };

    const ensureApplePayBridge = () => {
        if (
            window.canMakeApplePayPayment ||
            document.getElementById("payplus-slim-apple-pay-bridge")
        ) {
            return;
        }

        const scriptUrl =
            gatewayData.applePayScriptUrl ||
            (window.payplusSlimApplePayBridge &&
                window.payplusSlimApplePayBridge.scriptUrl);

        if (!scriptUrl) {
            return;
        }

        const script = document.createElement("script");
        script.id = "payplus-slim-apple-pay-bridge";
        script.src = scriptUrl;
        script.async = true;
        document.head.appendChild(script);
    };

    const getAjaxUrl = (endpoint) =>
        (gatewayData.ajaxUrl || "").toString().replace("%%endpoint%%", endpoint);

    const pollForCompletion = (orderId, orderKey, orderReceivedUrl) => {
        if (!orderId) return () => {};

        const interval = window.setInterval(() => {
            const url = new URL(getAjaxUrl("payplus_slim_check_order"), window.location.origin);
            url.searchParams.set("order_id", String(orderId));
            url.searchParams.set("order_key", orderKey || "");
            url.searchParams.set("nonce", gatewayData.pollNonce || "");

            window
                .fetch(url.toString(), { credentials: "same-origin" })
                .then((response) => response.json())
                .then((response) => {
                    if (response.success && response.data && response.data.completed) {
                        window.clearInterval(interval);
                        window.location.assign(orderReceivedUrl);
                    }
                })
                .catch(() => {});
        }, 3000);

        return () => window.clearInterval(interval);
    };

    const PaymentIframe = ({ paymentUrl, orderReceivedUrl, orderId, orderKey, className }) => {
        useEffect(() => {
            ensureApplePayBridge();
        }, []);

        useEffect(
            () => pollForCompletion(orderId, orderKey, orderReceivedUrl),
            [orderId, orderKey, orderReceivedUrl]
        );

        return createElement(
            "div",
            { className },
            createElement("iframe", {
                id: "pp_iframe",
                className: "payplus-slim-payment-iframe",
                src: paymentUrl,
                title: __("Secure Apple Pay payment", "payplus-payment-gateway-slim"),
                style: {
                    border: 0,
                    display: "block",
                    height: iframeHeight + "px",
                    maxWidth: "none",
                    width: "100%",
                },
                allow: "payment *",
                allowpaymentrequest: "true",
            })
        );
    };

    const PopupOverlay = ({ paymentUrl, orderReceivedUrl, orderId, orderKey, onClose }) => {
        useEffect(() => {
            const onKeyDown = (event) => {
                if (event.key === "Escape") onClose();
            };
            document.addEventListener("keydown", onKeyDown);
            document.body.classList.add("payplus-slim-popup-open");
            return () => {
                document.removeEventListener("keydown", onKeyDown);
                document.body.classList.remove("payplus-slim-popup-open");
            };
        }, [onClose]);

        return createElement(
            "div",
            {
                id: "payplus-slim-popup-overlay",
                onClick: (event) => {
                    if (event.target === event.currentTarget) onClose();
                },
            },
            createElement(
                "div",
                { id: "payplus-slim-popup-container" },
                createElement(
                    "button",
                    {
                        type: "button",
                        id: "payplus-slim-popup-close",
                        onClick: onClose,
                        "aria-label": __("Close", "payplus-payment-gateway-slim"),
                    },
                    "\u00D7"
                ),
                createElement(PaymentIframe, {
                    paymentUrl,
                    orderReceivedUrl,
                    orderId,
                    orderKey,
                    className: "payplus-slim-apple-pay-popup-frame",
                })
            )
        );
    };

    const Content = (props) => {
        const {
            billing,
            cartData,
            checkoutStatus,
            eventRegistration,
            paymentStatus,
            shippingData,
        } = props;
        const {
            onCheckoutSuccess,
            onShippingRateSelectSuccess,
            onShippingRateSuccess,
        } = eventRegistration || {};
        const [frame, setFrame] = useState(null);
        const frameOpenRef = useRef(false);
        const inlineOpenRef = useRef(false);
        const inlineRevisionRef = useRef("");

        const cartRevision = JSON.stringify({
            coupons: (billing && billing.appliedCoupons) || [],
            fees: (cartData && cartData.cartFees) || [],
            items: ((cartData && cartData.cartItems) || []).map((item) => ({
                key: item.key,
                quantity: item.quantity,
            })),
            selectedRates: (shippingData && shippingData.selectedRates) || [],
            total: billing && billing.cartTotal,
        });

        const resetCheckout = useCallback(() => {
            try {
                dispatch(CHECKOUT_STORE_KEY).__internalSetIdle();
            } catch (error) {}
            try {
                dispatch(PAYMENT_STORE_KEY).__internalSetPaymentIdle();
            } catch (error) {}
        }, []);

        const closeFrame = useCallback(() => {
            frameOpenRef.current = false;
            inlineOpenRef.current = false;
            setFrame(null);
            resetCheckout();
            try {
                dispatch(CART_STORE_KEY).setIsCartDataStale(true);
            } catch (error) {}
            try {
                dispatch(CART_STORE_KEY).invalidateResolutionForStore();
            } catch (error) {}
        }, [resetCheckout]);

        useEffect(() => {
            if (!onCheckoutSuccess) return;

            return onCheckoutSuccess((response) => {
                const details =
                    response.processingResponse?.paymentDetails || {};

                if (
                    !details.payplus_slim_payment_iframe ||
                    !details.payplus_slim_payment_url
                ) {
                    return true;
                }

                const isInline = !!details.payplus_slim_inline;
                frameOpenRef.current = true;
                setFrame({
                    paymentUrl: details.payplus_slim_payment_url,
                    orderReceivedUrl: details.payplus_slim_received_url || "",
                    orderId: details.payplus_slim_order_id || 0,
                    orderKey: details.payplus_slim_order_key || "",
                    mode: isInline ? "inline" : "popup",
                });

                if (isInline) {
                    inlineOpenRef.current = true;
                    inlineRevisionRef.current = cartRevision;
                }

                return true;
            });
        }, [onCheckoutSuccess, cartRevision]);

        useEffect(() => {
            if (
                !frame ||
                frame.mode !== "inline" ||
                !(checkoutStatus && checkoutStatus.isComplete)
            ) {
                return;
            }

            const timer = window.setTimeout(resetCheckout, 0);
            return () => window.clearTimeout(timer);
        }, [
            frame,
            checkoutStatus && checkoutStatus.isComplete,
            resetCheckout,
        ]);

        useEffect(
            () => () => {
                if (frameOpenRef.current) {
                    frameOpenRef.current = false;
                    inlineOpenRef.current = false;
                    resetCheckout();
                }
            },
            [resetCheckout]
        );

        useEffect(() => {
            if (
                inlineOpenRef.current &&
                inlineRevisionRef.current &&
                inlineRevisionRef.current !== cartRevision
            ) {
                closeFrame();
            }
        }, [cartRevision, closeFrame]);

        useEffect(() => {
            if (displayMode !== "inline_iframe") return;

            const unsubscribers = [];
            [onShippingRateSelectSuccess, onShippingRateSuccess].forEach(
                (registerObserver) => {
                    if (!registerObserver) return;
                    unsubscribers.push(
                        registerObserver(() => {
                            if (inlineOpenRef.current) closeFrame();
                            return true;
                        })
                    );
                }
            );

            return () =>
                unsubscribers.forEach((unsubscribe) => {
                    if (typeof unsubscribe === "function") unsubscribe();
                });
        }, [
            onShippingRateSelectSuccess,
            onShippingRateSuccess,
            closeFrame,
        ]);

        const children = [];
        if (description) {
            children.push(createElement("p", { key: "description" }, description));
        }

        if (frame && frame.mode === "popup") {
            children.push(
                createPortal(
                    createElement(PopupOverlay, {
                        ...frame,
                        key: "popup",
                        onClose: closeFrame,
                    }),
                    document.body
                )
            );
        }

        if (frame && frame.mode === "inline") {
            children.push(
                createElement(PaymentIframe, {
                    ...frame,
                    key: "inline",
                    className: "payplus-slim-inline-frame",
                })
            );
        }

        return createElement(Fragment, null, ...children);
    };

    const Label = () =>
        createElement(
            "span",
            { className: "payplus-slim-apple-pay-label" },
            createElement("img", {
                src: gatewayData.applePayIconUrl || "",
                alt: "",
                "aria-hidden": "true",
            }),
            createElement("span", null, title)
        );

    registerPaymentMethod({
        name: "payplus-slim-apple-pay",
        label: createElement(Label, null),
        content: createElement(Content, null),
        edit: createElement(() =>
            description ? createElement("p", null, description) : null
        ),
        canMakePayment: () =>
            gatewayData.isConfigured !== false && canMakeApplePayPayments(),
        ariaLabel: title,
        supports: {
            features: gatewayData.supports || ["products"],
        },
    });
})(
    window.wc.wcBlocksRegistry,
    window.wc.wcSettings,
    window.wp.element,
    window.wp.i18n,
    window.wp.data,
    window.wc.wcBlocksData
);
