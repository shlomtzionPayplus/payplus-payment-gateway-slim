/**
 * PayPlus Slim — WooCommerce Blocks checkout integration.
 *
 * In popup_iframe mode, intercepts checkout success and opens a same-page
 * iframe overlay (portaled to document.body) instead of allowing the redirect.
 */
((registry, settings, element, htmlEntities, data, blocksData) => {
    "use strict";

    const { registerPaymentMethod } = registry;
    const { getSetting } = settings;
    const { createElement, useState, useEffect, useCallback, createPortal } =
        element;
    const { decodeEntities } = htmlEntities;
    const { dispatch } = data;
    const { CHECKOUT_STORE_KEY, PAYMENT_STORE_KEY } = blocksData;

    const gatewayData = getSetting("payplus-slim_data", {});
    const title = decodeEntities(gatewayData.title || "Pay with Credit Card (PayPlus)");
    const description = decodeEntities(gatewayData.description || "");
    const displayMode = gatewayData.displayMode || "redirect";
    const iframeHeight = gatewayData.iframeHeight || 600;
    const ajaxUrl = gatewayData.ajaxUrl || "";
    const pollNonce = gatewayData.pollNonce || "";

    /**
     * Popup overlay — portaled to document.body.
     */
    const PopupOverlay = ({ paymentUrl, orderReceivedUrl, orderId, onClose }) => {
        useEffect(() => {
            if (!orderId) return;

            const interval = setInterval(() => {
                fetch(
                    ajaxUrl +
                        "?action=payplus_slim_check_order&order_id=" +
                        orderId +
                        "&nonce=" +
                        pollNonce
                )
                    .then((r) => r.json())
                    .then((res) => {
                        if (res.success && res.data && res.data.completed) {
                            clearInterval(interval);
                            window.location.href = orderReceivedUrl;
                        }
                    })
                    .catch(() => {});
            }, 3000);

            return () => clearInterval(interval);
        }, [orderId, orderReceivedUrl]);

        useEffect(() => {
            const handler = (e) => {
                if (e.key === "Escape") onClose();
            };
            document.addEventListener("keydown", handler);
            return () => document.removeEventListener("keydown", handler);
        }, [onClose]);

        return createElement(
            "div",
            {
                id: "payplus-slim-popup-overlay",
                onClick: (e) => {
                    if (e.target === e.currentTarget) onClose();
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
                        "aria-label": "Close",
                    },
                    "\u00D7"
                ),
                createElement("iframe", {
                    id: "payplus-slim-iframe",
                    src: paymentUrl,
                    style: { height: iframeHeight + "px" },
                    allowpaymentrequest: "true",
                })
            )
        );
    };

    /**
     * Content component — renders description normally, and opens the popup
     * overlay (portaled to body) when checkout succeeds in popup mode.
     */
    const Content = (props) => {
        const { eventRegistration, emitResponse } = props;
        const { onCheckoutSuccess } = eventRegistration || {};
        const [popupData, setPopupData] = useState(null);

        useEffect(() => {
            if (displayMode !== "popup_iframe" || !onCheckoutSuccess) return;

            const unsubscribe = onCheckoutSuccess((data) => {
                const details =
                    data.processingResponse?.paymentDetails || {};

                if (
                    details.payplus_slim_popup &&
                    details.payplus_slim_payment_url
                ) {
                    setPopupData({
                        paymentUrl: details.payplus_slim_payment_url,
                        orderReceivedUrl:
                            details.payplus_slim_received_url || "",
                        orderId: details.payplus_slim_order_id || 0,
                    });
                }

                // Always return success — redirect_url is already empty from PHP
                return true;
            });

            return unsubscribe;
        }, [onCheckoutSuccess, emitResponse]);

        const closePopup = useCallback(() => {
            setPopupData(null);

            // Reset WC Blocks stores so "Place Order" re-enables and user can retry
            try { dispatch(CHECKOUT_STORE_KEY).__internalSetIdle(); } catch (e) {}
            try { dispatch(PAYMENT_STORE_KEY).__internalSetPaymentIdle(); } catch (e) {}
        }, []);

        return createElement(
            element.Fragment,
            null,
            description ? createElement("p", null, description) : null,
            popupData
                ? createPortal(
                      createElement(PopupOverlay, {
                          paymentUrl: popupData.paymentUrl,
                          orderReceivedUrl: popupData.orderReceivedUrl,
                          orderId: popupData.orderId,
                          onClose: closePopup,
                      }),
                      document.body
                  )
                : null
        );
    };

    const Label = () => title;

    registerPaymentMethod({
        name: "payplus-slim",
        label: createElement(Label, null),
        content: createElement(Content, null),
        edit: createElement(() =>
            description ? createElement("p", null, description) : null
        ),
        canMakePayment: () => true,
        ariaLabel: title,
        supports: {
            features: gatewayData.supports || ["products"],
        },
    });
})(
    window.wc.wcBlocksRegistry,
    window.wc.wcSettings,
    window.wp.element,
    window.wp.htmlEntities,
    window.wp.data,
    window.wc.wcBlocksData
);
