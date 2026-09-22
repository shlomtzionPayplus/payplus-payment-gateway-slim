/**
 * PayPlus Slim — WooCommerce Blocks checkout integration.
 *
 * Supports five display modes:
 * - redirect: process_payment returns the PayPlus URL (browser navigates there)
 * - popup_iframe: onCheckoutSuccess opens payment page in a popup overlay
 * - inline_iframe: onCheckoutSuccess renders the payment page in the method box
 * - iframe_page: process_payment redirects to order-pay; receipt renders the iframe
 * - embedded: onCheckoutSuccess submits PayPlus Embedded (hosted fields)
 *
 * Uses WC Blocks official APIs:
 * - onCheckoutSuccess observer to intercept successful payment (popup/inline/embedded)
 * - payment_details from Store API to receive data from process_payment
 * - CHECKOUT_STORE_KEY / PAYMENT_STORE_KEY dispatches to reset state on close
 * - CART_STORE_KEY to invalidate stale cart data
 * - createPortal for rendering overlays outside the component tree
 */
((registry, settings, element, htmlEntities, data, blocksData, i18n) => {
    "use strict";

    const { registerPaymentMethod } = registry;
    const { getSetting } = settings;
    const { createElement, useState, useEffect, useCallback, useRef, createPortal, Fragment } =
        element;
    const { decodeEntities } = htmlEntities;
    const { dispatch } = data;
    const { CHECKOUT_STORE_KEY, PAYMENT_STORE_KEY, CART_STORE_KEY } = blocksData;
    const { __ } = i18n;

    const gatewayData = getSetting("payplus-slim_data", {});
    const title = decodeEntities(
        gatewayData.title ||
            __("Pay with Credit Card (PayPlus)", "payplus-payment-gateway-slim")
    );
    const description = decodeEntities(gatewayData.description || "");
    const displayMode = gatewayData.displayMode || "redirect";
    const iframeHeight = gatewayData.iframeHeight || 600;
    const creditCardLabel = decodeEntities(
        gatewayData.creditCardLabel ||
            __("Credit card", "payplus-payment-gateway-slim")
    );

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
    const poweredByLabel = decodeEntities(
        gatewayData.poweredByLabel ||
            __("Powered by", "payplus-payment-gateway-slim")
    );
    const payplusLogoUrl = gatewayData.payplusLogoUrl || "";
    const ajaxUrl = gatewayData.ajaxUrl || "";
    const pollNonce = gatewayData.pollNonce || "";
    const getAjaxUrl = (endpoint) =>
        (ajaxUrl || "").toString().replace("%%endpoint%%", endpoint);

    const { select, subscribe } = data;

    // Hosted fields config (only present in embedded mode)
    let hostedData = gatewayData.hostedData || null;
    const confirmNonce = gatewayData.confirmNonce || "";
    const maxInstallments = gatewayData.maxInstallments || 1;
    const isRtl = !!gatewayData.isRtl;
    const showHostedAmount = !!gatewayData.showHostedAmount;
    const showPoweredBy = !!gatewayData.showPoweredBy;
    const currencySymbol = decodeEntities(gatewayData.currencySymbol || "");
    const initialHostedAmount = gatewayData.hostedAmount;

    // Set to true when PayPlus returns a server-side payment error so that the
    // NEXT time the Content component mounts (user switched away and back), a
    // fresh hosted page is generated instead of reusing potentially-stale UUIDs.
    let hostedFieldsNeedsRegen = false;

    // ─── Popup Overlay Component ─────────────────────────────────────────────────

    const PopupOverlay = ({ paymentUrl, orderReceivedUrl, orderId, orderKey, onClose }) => {
        useEffect(() => {
            if (!orderId) return;

            const interval = setInterval(() => {
                const url = new URL(getAjaxUrl("payplus_slim_check_order"), window.location.origin);
                url.searchParams.set("order_id", String(orderId));
                url.searchParams.set("order_key", orderKey || "");
                url.searchParams.set("nonce", pollNonce);
                fetch(url.toString(), { credentials: "same-origin" })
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
        }, [orderId, orderKey, orderReceivedUrl]);

        useEffect(() => {
            ensureApplePayBridge();
            const handler = (e) => {
                if (e.key === "Escape") onClose();
            };
            document.addEventListener("keydown", handler);
            document.body.classList.add("payplus-slim-popup-open");
            return () => {
                document.removeEventListener("keydown", handler);
                document.body.classList.remove("payplus-slim-popup-open");
            };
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
                        "aria-label": __("Close", "payplus-payment-gateway-slim"),
                    },
                    "\u00D7"
                ),
                createElement("iframe", {
                    id: "pp_iframe",
                    src: paymentUrl,
                    style: { height: iframeHeight + "px" },
                    allow: "payment *",
                    allowpaymentrequest: "true",
                })
            )
        );
    };

    const InlinePaymentFrame = ({ paymentUrl, orderReceivedUrl, orderId, orderKey }) => {
        useEffect(() => {
            ensureApplePayBridge();
        }, []);

        useEffect(() => {
            if (!orderId) return;

            const interval = setInterval(() => {
                const url = new URL(getAjaxUrl("payplus_slim_check_order"), window.location.origin);
                url.searchParams.set("order_id", String(orderId));
                url.searchParams.set("order_key", orderKey || "");
                url.searchParams.set("nonce", pollNonce);
                fetch(url.toString(), { credentials: "same-origin" })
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
        }, [orderId, orderKey, orderReceivedUrl]);

        return createElement(
            "div",
            {
                className: "payplus-slim-inline-frame",
                style: { display: "block", maxWidth: "none", width: "100%" },
            },
            createElement("iframe", {
                id: "pp_iframe",
                className: "payplus-slim-payment-iframe",
                src: paymentUrl,
                title: __("Secure PayPlus payment", "payplus-payment-gateway-slim"),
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

    const ProcessingOverlay = ({ visible }) => {
        useEffect(() => {
            document.body.classList.toggle("payplus-hf-is-processing", visible);
            return () => document.body.classList.remove("payplus-hf-is-processing");
        }, [visible]);

        if (!visible) return null;

        return createPortal(
            createElement(
                "div",
                {
                    className: "payplus-hf-processing-overlay is-active",
                    role: "status",
                    "aria-live": "polite",
                },
                createElement(
                    "div",
                    { className: "payplus-hf-processing-content" },
                    createElement("span", {
                        className: "payplus-hf-processing-spinner",
                        "aria-hidden": "true",
                    }),
                    createElement(
                        "span",
                        null,
                        __("Payment Processing", "payplus-payment-gateway-slim")
                    )
                )
            ),
            document.body
        );
    };

    // ─── Shared utility functions ───────────────────────────────────────────────

    let hostedAmountUpdateQueue = Promise.resolve();

    function updateAmountDisplay(amount) {
        if (!showHostedAmount || typeof amount === "undefined" || amount === null) {
            return;
        }
        const valueEl = document.getElementById("pp-hf-amount-value");
        if (!valueEl) {
            return;
        }
        const symbol = valueEl.getAttribute("data-currency") || currencySymbol || "";
        valueEl.textContent = symbol + parseFloat(amount).toFixed(2);
    }

    function updateHostedAmount(orderId, orderKey) {
        let body = "nonce=" + encodeURIComponent(confirmNonce);
        if (orderId) {
            body += "&order_id=" + encodeURIComponent(orderId);
            body += "&order_key=" + encodeURIComponent(orderKey || "");
        }

        // Serialize updates so the final order-binding request can never be
        // overtaken by an older cart update still in flight.
        hostedAmountUpdateQueue = hostedAmountUpdateQueue
            .catch(() => null)
            .then(() =>
                fetch(getAjaxUrl("payplus_slim_update_hosted"), {
                    method: "POST",
                    headers: { "Content-Type": "application/x-www-form-urlencoded" },
                    body,
                })
                    .then((r) => r.json())
                    .then((res) => {
                        if (
                            res &&
                            res.success &&
                            res.data &&
                            typeof res.data.amount !== "undefined"
                        ) {
                            updateAmountDisplay(res.data.amount);
                        }
                        return res;
                    })
                    .catch(() => null)
            );

        return hostedAmountUpdateQueue;
    }

    function moreInfoIsOrderId(value) {
        return (
            value !== null &&
            value !== undefined &&
            /^\d+$/.test(String(value)) &&
            parseInt(value, 10) > 0
        );
    }

    function waitAndSubmitHostedPayment(hfInstance, orderId, orderKey) {
        return new Promise((resolve, reject) => {
            let tries = 0;
            const maxTries = 40;

            const attempt = () => {
                fetch(getAjaxUrl("payplus_slim_hosted_ready"), {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/x-www-form-urlencoded",
                    },
                    body:
                        "nonce=" +
                        encodeURIComponent(confirmNonce) +
                        "&order_id=" +
                        encodeURIComponent(orderId || "") +
                        "&order_key=" +
                        encodeURIComponent(orderKey || ""),
                })
                    .then((r) => r.json())
                    .then((res) => {
                        const data = res && res.data ? res.data : {};
                        if (
                            data.can_submit &&
                            data.amount_matches &&
                            moreInfoIsOrderId(data.more_info) &&
                            moreInfoIsOrderId(data.expected_order_id) &&
                            parseInt(data.more_info, 10) ===
                                parseInt(data.expected_order_id, 10) &&
                            hfInstance
                        ) {
                            hfInstance.SubmitPayment();
                            resolve(true);
                            return;
                        }
                        tries += 1;
                        if (tries >= maxTries) {
                            reject(new Error("hosted-not-ready"));
                            return;
                        }
                        window.setTimeout(attempt, 250);
                    })
                    .catch(() => {
                        tries += 1;
                        if (tries >= maxTries) {
                            reject(new Error("hosted-not-ready"));
                            return;
                        }
                        window.setTimeout(attempt, 250);
                    });
            };

            attempt();
        });
    }

    function regenerateHostedPage() {
        return fetch(getAjaxUrl("payplus_slim_regenerate_hosted"), {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: "nonce=" + encodeURIComponent(confirmNonce),
        }).then((r) => r.json());
    }

    function initSdkInstance(hf, direction, expiryPlaceholder) {
        hf.SetMainFields({
            cc: {
                elmSelector: "#cc",
                wrapperElmSelector: "#cc-wrapper",
                config: { placeholder: "1234 1234 1234 1234" },
            },
            expiryy: {
                elmSelector: "#expiryy",
                wrapperElmSelector: ".expiry-wrapper",
            },
            expirym: {
                elmSelector: "#expirym",
                wrapperElmSelector: ".expiry-wrapper",
            },
            expiry: {
                elmSelector: "#expiry",
                wrapperElmSelector: ".expiry-wrapper-full",
                config: { placeholder: expiryPlaceholder },
            },
            cvv: {
                elmSelector: "#cvv",
                wrapperElmSelector: "#cvv-wrapper",
                config: { placeholder: "CVV" },
            },
        })
            .AddField("card_holder_id", "#id-number", "#id-number-wrapper")
            .AddField("payments", "#payments", "#payments-wrapper")
            .AddField("card_holder_name", "#card-holder-name", "#card-holder-name-wrapper")
            .AddField("card_holder_phone", ".card-holder-phone", ".card-holder-phone-wrapper")
            .AddField("card_holder_phone_prefix", ".card-holder-phone-prefix", ".card-holder-phone-prefix-wrapper")
            .AddField("customer_name", "[name=customer_name]", ".customer_name-wrapper")
            .AddField("vat_number", "[name=customer_id]", ".customer_id-wrapper")
            .AddField("phone", "[name=phone]", ".phone-wrapper")
            .AddField("email", "[name=email]", ".email-wrapper")
            .AddField("contact_address", "[name=address]", ".address-wrapper")
            .AddField("contact_country", "[name=country]", ".country-wrapper")
            .AddField("custom_invoice_name", "#invoice-name", "#invoice-name-wrapper")
            .AddField("notes", "[name=notes]", ".notes-wrapper")
            .SetRecaptcha("#recaptcha");

        hf.SetHostedFieldsStyles(
                "::placeholder {color: #A2ADB5;} " +
                    ".hf-inp-name-cc {font-size:1rem !important;text-align:" + direction + "} " +
                    ".hf-inp-name-cvv {font-size:1rem !important;text-align:" + direction + "} " +
                    ".hf-inp-name-expiry {text-align:" + direction + ";font-size:1rem}"
            );
    }

    // ─── Hosted Fields Component ─────────────────────────────────────────────────

    const HostedFieldsForm = ({ onSdkReady, sdkKey }) => {
        const containerRef = useRef(null);
        const sdkInitialized = useRef(false);
        const lastCartTotal = useRef(null);

        const direction = isRtl ? "right" : "left";
        const opposite = isRtl ? "left" : "right";
        const monthLabel = __("Month", "payplus-payment-gateway-slim");
        const yearLabel = __("Year", "payplus-payment-gateway-slim");
        const expiryPlaceholder = isRtl
            ? yearLabel + " / " + monthLabel
            : monthLabel + " / " + yearLabel;

        useEffect(() => {
            if (sdkInitialized.current) return;
            if (!containerRef.current) return;
            if (!hostedData || !hostedData.hosted_fields_uuid) return;
            if (typeof PayPlusHostedFieldsDom === "undefined") return;

            const ccEl = containerRef.current.querySelector("#cc");
            const cvvEl = containerRef.current.querySelector("#cvv");
            if (!ccEl || !cvvEl) return;

            sdkInitialized.current = true;

            const hf = new PayPlusHostedFieldsDom();
            initSdkInstance(hf, direction, expiryPlaceholder);

            let mounted = true;
            let revealTimer = null;

            const revealForm = () => {
                if (!mounted || !containerRef.current) return;

                const form = containerRef.current.querySelector("#payment-form");
                if (form) {
                    form.style.display = "flex";
                    form.style.visibility = "visible";
                }
            };

            const revealIfFramesExist = () => {
                if (!mounted || !containerRef.current) return;

                const hasCardFrame = !!containerRef.current.querySelector("#cc iframe");
                const hasCvvFrame = !!containerRef.current.querySelector("#cvv iframe");

                // Password-manager WebAuthn bridges can throw inside PayPlus's
                // cross-origin iframes and prevent InitPaymentPage from settling.
                // If PayPlus already mounted its fields, do not leave the whole
                // payment form hidden because of that unrelated extension error.
                if (hasCardFrame && hasCvvFrame) {
                    revealForm();
                }
            };

            Promise.resolve(hf.CreatePaymentPage({
                hosted_fields_uuid: hostedData.hosted_fields_uuid,
                page_request_uid: hostedData.page_request_uid,
                origin: hostedData.origin,
            }))
                .then(() => {
                    revealTimer = window.setTimeout(revealIfFramesExist, 2500);

                    return Promise.resolve(hf.InitPaymentPage)
                        .then(revealForm)
                        .catch(revealIfFramesExist);
                })
                .catch(revealIfFramesExist);

            onSdkReady(hf);

            return () => {
                mounted = false;
                if (revealTimer) {
                    window.clearTimeout(revealTimer);
                }
            };
        }, [sdkKey]);

        // Subscribe to cart total changes and update the hosted page amount
        useEffect(() => {
            const unsubscribe = subscribe(() => {
                try {
                    const cartTotals = select(CART_STORE_KEY).getCartTotals();
                    const currentTotal = cartTotals ? cartTotals.total_price : null;
                    if (lastCartTotal.current !== null && lastCartTotal.current !== currentTotal) {
                        console.log("[PayPlus Hosted Blocks] Cart total changed to:", currentTotal);
                        updateHostedAmount();
                    }
                    lastCartTotal.current = currentTotal;
                } catch (e) {}
            });
            return unsubscribe;
        }, []);

        // Seed the amount bar from localized cart total (classic parity).
        useEffect(() => {
            if (
                showHostedAmount &&
                typeof initialHostedAmount !== "undefined" &&
                initialHostedAmount !== null &&
                initialHostedAmount !== ""
            ) {
                updateAmountDisplay(initialHostedAmount);
            }
        }, []);

        // Render the hosted fields HTML structure (mirrors templates/hosted-fields.php)
        const installmentOptions = [];
        for (let i = 1; i <= maxInstallments; i++) {
            installmentOptions.push(
                createElement("option", { key: i, value: i }, i)
            );
        }

        const expiryFields = opposite === "right"
            ? [
                  createElement("span", { key: "yy", id: "expiryy", className: "fld-frame" }),
                  createElement("span", { key: "sep", className: "seperator" }, " / "),
                  createElement("span", { key: "mm", id: "expirym", className: "fld-frame" }),
              ]
            : [
                  createElement("span", { key: "mm", id: "expirym", className: "fld-frame" }),
                  createElement("span", { key: "sep", className: "seperator" }, " / "),
                  createElement("span", { key: "yy", id: "expiryy", className: "fld-frame" }),
              ];

        return createElement(
            "div",
            { ref: containerRef, className: "payplus-hf-blocks" },
            createElement(
                "div",
                { className: "pp_iframe_h" },
                createElement(
                    "div",
                    // Keep the layout measurable while hiding the unprocessed
                    // template. InitPaymentPage reveals it only after PayPlus
                    // has applied its optional-field visibility configuration.
                    { id: "payment-form", style: { visibility: "hidden" } },
                    createElement(
                        "div",
                        { className: "hf-main" },
                        createElement(
                            "div",
                            { className: "hf-col-4" },
                            // Header (same structure as classic template)
                            createElement(
                                "div",
                                { id: "hostedTop" },
                                createElement(
                                    "div",
                                    { className: "topText" },
                                    creditCardLabel
                                )
                            ),
                            // Card holder name
                            createElement(
                                "div",
                                { id: "card-holder-name-wrapper", className: "fld-wrapper" },
                                createElement(
                                    "label",
                                    null,
                                    __("Name", "payplus-payment-gateway-slim")
                                ),
                                createElement("input", {
                                    type: "text",
                                    id: "card-holder-name",
                                    className: "forms-control",
                                    defaultValue: "",
                                    autoComplete: "cc-name",
                                })
                            ),
                            // ID Number
                            createElement(
                                "div",
                                { id: "id-number-wrapper", className: "fld-wrapper" },
                                createElement(
                                    "label",
                                    null,
                                    __("ID Number", "payplus-payment-gateway-slim")
                                ),
                                createElement("input", {
                                    id: "id-number",
                                    type: "number",
                                    className: "forms-control",
                                    defaultValue: "",
                                })
                            ),
                            // Invoice name
                            createElement(
                                "div",
                                { className: "fld-wrapper", id: "invoice-name-wrapper" },
                                createElement(
                                    "label",
                                    null,
                                    __("Invoice Name", "payplus-payment-gateway-slim")
                                ),
                                createElement("input", {
                                    type: "text",
                                    id: "invoice-name",
                                    className: "forms-control",
                                    defaultValue: "",
                                })
                            ),
                            // Phone
                            createElement(
                                "div",
                                { className: "card-holder-phone-wrapper fld-wrapper" },
                                createElement(
                                    "div",
                                    { className: "hf-col-12" },
                                    createElement(
                                        "label",
                                        null,
                                        __("Phone", "payplus-payment-gateway-slim")
                                    ),
                                    createElement(
                                        "div",
                                        { className: "hf-row", dir: "ltr" },
                                        createElement(
                                            "div",
                                            { className: "hf-col-3" },
                                            createElement(
                                                "select",
                                                {
                                                    className: "form-select card-holder-phone-prefix",
                                                    "aria-label": __(
                                                        "Phone prefix",
                                                        "payplus-payment-gateway-slim"
                                                    ),
                                                    defaultValue: "972",
                                                },
                                                createElement("option", { value: "1" }, "+1"),
                                                createElement("option", { value: "20" }, "+20"),
                                                createElement("option", { value: "27" }, "+27"),
                                                createElement("option", { value: "30" }, "+30"),
                                                createElement("option", { value: "31" }, "+31"),
                                                createElement("option", { value: "972" }, "+972")
                                            )
                                        ),
                                        createElement(
                                            "div",
                                            { className: "hf-col-9" },
                                            createElement("input", {
                                                type: "text",
                                                id: "card-holder-phone",
                                                placeholder: "999-999-9999",
                                                className: "form-control card-holder-phone",
                                                defaultValue: "",
                                            })
                                        )
                                    )
                                )
                            ),
                            // Card fields area
                            createElement(
                                "div",
                                { className: "expiries" },
                                // CC
                                createElement(
                                    "div",
                                    { id: "cc-wrapper", className: "h-fld-wrapper" },
                                    createElement(
                                        "label",
                                        null,
                                        __("Card Number", "payplus-payment-gateway-slim")
                                    ),
                                    createElement(
                                        "div",
                                        { id: "cCard" },
                                        createElement("span", {
                                            id: "cc",
                                            className: "form-control fld-frame",
                                            "data-hosted-fields-identifier": "cc",
                                        })
                                    )
                                ),
                                // Expiry full (merged)
                                createElement(
                                    "div",
                                    { className: "expiry-wrapper-full expireCvvClass " + opposite },
                                    createElement("span", { id: "expiry", className: "fld-frame" })
                                ),
                                // Expiry separate
                                createElement(
                                    "div",
                                    { className: "expiry-wrapper expireCvvClass " + opposite },
                                    ...expiryFields
                                ),
                                // CVV
                                createElement(
                                    "div",
                                    { id: "cvv-fld", className: "expireCvvClass " + direction },
                                    createElement(
                                        "div",
                                        { className: "hf-row", id: "cvv-wrapper" },
                                        createElement("span", {
                                            id: "cvv",
                                            className: "fld-frame",
                                            "data-hosted-fields-identifier": "main-form",
                                        })
                                    )
                                )
                            ),
                            // Installments
                            createElement(
                                "div",
                                { id: "payments-wrapper", className: "fld-wrapper" },
                                createElement(
                                    "label",
                                    null,
                                    __("Installments", "payplus-payment-gateway-slim")
                                ),
                                createElement(
                                    "select",
                                    {
                                        className: "form-select",
                                        id: "payments",
                                        "aria-label": __(
                                            "Installments",
                                            "payplus-payment-gateway-slim"
                                        ),
                                    },
                                    ...installmentOptions
                                )
                            ),
                            showHostedAmount &&
                                createElement(
                                    "div",
                                    { id: "pp-hf-amount-bar" },
                                    createElement(
                                        "span",
                                        { id: "pp-hf-amount-label" },
                                        __("Total", "payplus-payment-gateway-slim")
                                    ),
                                    createElement(
                                        "span",
                                        {
                                            id: "pp-hf-amount-value",
                                            "data-currency": currencySymbol,
                                        },
                                        currencySymbol +
                                            (typeof initialHostedAmount !== "undefined" &&
                                            initialHostedAmount !== null &&
                                            initialHostedAmount !== ""
                                                ? parseFloat(initialHostedAmount).toFixed(2)
                                                : "0.00")
                                    )
                                ),
                            showPoweredBy
                                ? createElement(
                                      "div",
                                      { id: "ppLogo" },
                                      poweredByLabel,
                                      createElement("img", {
                                          className: "hf-image",
                                          src: payplusLogoUrl,
                                          alt: "PayPlus",
                                      })
                                  )
                                : null
                        ),
                        // Hidden fields (customer data collected by SDK)
                        createElement(
                            "div",
                            { className: "hf-col-4", style: { display: "none" } },
                            createElement(
                                "div",
                                { className: "hf-row" },
                                createElement("div", { className: "hf-col-12 wrapper customer_name-wrapper" },
                                    createElement("input", { type: "text", name: "customer_name", className: "form-control", defaultValue: "" })
                                ),
                                createElement("div", { className: "hf-col-12 wrapper customer_id-wrapper" },
                                    createElement("input", { type: "text", name: "customer_id", className: "form-control", defaultValue: "" })
                                ),
                                createElement("div", { className: "hf-col-12 wrapper phone-wrapper" },
                                    createElement("input", { type: "text", name: "phone", className: "form-control", defaultValue: "" })
                                ),
                                createElement("div", { className: "hf-col-12 wrapper email-wrapper" },
                                    createElement("input", { type: "email", name: "email", className: "form-control", defaultValue: "" })
                                ),
                                createElement("div", { className: "hf-col-12 wrapper address-wrapper" },
                                    createElement("input", { type: "text", name: "address", className: "form-control", defaultValue: "" })
                                ),
                                createElement("div", { className: "hf-col-12 wrapper country-wrapper" },
                                    createElement("input", { type: "text", name: "country", className: "form-control", defaultValue: "" })
                                ),
                                createElement("div", { className: "hf-col-12 wrapper notes-wrapper" },
                                    createElement("input", { type: "text", name: "notes", className: "form-control", defaultValue: "" })
                                )
                            )
                        )
                    )
                )
            ),
            createElement("span", { id: "recaptcha" }),
            createElement("div", { id: "pp-hf-error", style: { display: "none", color: "#dc3545", marginTop: "8px" } })
        );
    };

    // ─── Content Component ───────────────────────────────────────────────────────

    const Content = (props) => {
        const {
            billing,
            cartData,
            checkoutStatus,
            eventRegistration,
            emitResponse,
            paymentStatus,
            shippingData,
        } = props;
        const {
            onCheckoutSuccess,
            onCheckoutFail,
            onPaymentSetup,
            onShippingRateSelectSuccess,
            onShippingRateSuccess,
        } = eventRegistration || {};
        const [popupData, setPopupData] = useState(null);
        const hfRef = useRef(null);
        const pendingOrderIdRef = useRef(null);
        const pendingOrderKeyRef = useRef("");
        const confirmInFlightRef = useRef(false);
        const hostedChargeFailedRef = useRef(false);
        const hostedChargeAttemptRef = useRef(0);
        const hostedRegenInFlightRef = useRef(false);
        const inlinePaymentOpenRef = useRef(false);
        const inlineCartRevisionRef = useRef("");
        const [error, setError] = useState("");
        const [sdkKey, setSdkKey] = useState(0);
        const [isProcessing, setIsProcessing] = useState(false);
        // True while we are fetching fresh UUIDs after a previous PayPlus error.
        // HostedFieldsForm must not mount until this is false, otherwise the old
        // and new SDK instances race over the same DOM elements.
        const [isRegenerating, setIsRegenerating] = useState(
            () => displayMode === "embedded" && hostedFieldsNeedsRegen
        );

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

        const resetEmbeddedCheckout = useCallback(() => {
            setIsProcessing(false);
            try {
                dispatch(CHECKOUT_STORE_KEY).__internalSetIdle();
            } catch (e) {}
            try {
                dispatch(PAYMENT_STORE_KEY).__internalSetPaymentIdle();
            } catch (e) {}
        }, []);

        const handleRegenerate = useCallback((keepError) => {
            if (hostedRegenInFlightRef.current) {
                return;
            }
            hostedRegenInFlightRef.current = true;
            hostedChargeAttemptRef.current += 1;
            resetEmbeddedCheckout();
            setIsRegenerating(true);
            if (!keepError) {
                setError(
                    __("Reinitializing payment fields...", "payplus-payment-gateway-slim")
                );
            }
            regenerateHostedPage().then((res) => {
                if (res && res.success && res.data) {
                    hostedData = res.data;
                    if (typeof res.data.amount !== "undefined") {
                        updateAmountDisplay(res.data.amount);
                    }
                    confirmInFlightRef.current = false;
                    pendingOrderIdRef.current = null;
                    setSdkKey((k) => k + 1);
                    if (!keepError) {
                        setError("");
                    }
                } else {
                    setError(
                        __(
                            "Reinitialization failed. Please refresh the page.",
                            "payplus-payment-gateway-slim"
                        )
                    );
                }
            }).catch(() => {
                setError(
                    __(
                        "Reinitialization failed. Please refresh the page.",
                        "payplus-payment-gateway-slim"
                    )
                );
            }).finally(() => {
                hostedRegenInFlightRef.current = false;
                setIsRegenerating(false);
            });
        }, [resetEmbeddedCheckout]);

        // If a PayPlus server error occurred during the previous instance of this
        // component (user got an error, switched away, then switched back), the
        // old page_request_uid may be invalidated on PayPlus's server.
        // Fetch fresh UUIDs BEFORE rendering HostedFieldsForm so there is never
        // a concurrent stale-SDK-instance / fresh-SDK-instance race.
        useEffect(() => {
            if (displayMode !== "embedded") return;
            if (!hostedFieldsNeedsRegen) return;
            hostedFieldsNeedsRegen = false;

            setError(__("Reinitializing payment fields...", "payplus-payment-gateway-slim"));

            regenerateHostedPage()
                .then((res) => {
                    if (res && res.success && res.data) {
                        hostedData = res.data;
                        setError("");
                    } else {
                        setError(__(
                            "Reinitialization failed. Please refresh the page.",
                            "payplus-payment-gateway-slim"
                        ));
                    }
                })
                .catch(() => {
                    setError(__(
                        "Reinitialization failed. Please refresh the page.",
                        "payplus-payment-gateway-slim"
                    ));
                })
                .finally(() => {
                    setIsRegenerating(false);
                });
        // eslint-disable-next-line react-hooks/exhaustive-deps
        }, []); // intentionally run only on mount

        const onSdkReady = useCallback((hfInstance) => {
            hfRef.current = hfInstance;

            const hostedChargeFailed = (detail) => {
                if (hostedChargeFailedRef.current) {
                    return;
                }
                hostedChargeFailedRef.current = true;
                const data = detail && detail.data ? detail.data : {};
                const results = detail && detail.results ? detail.results : {};
                const msg =
                    data.status_description ||
                    data.description ||
                    results.description ||
                    detail.message ||
                    __(
                        "Payment was declined. This card may not support 3D Secure.",
                        "payplus-payment-gateway-slim"
                    );
                hostedFieldsNeedsRegen = false;
                setError(msg);
                resetEmbeddedCheckout();
                confirmInFlightRef.current = false;
                pendingOrderIdRef.current = null;
                handleRegenerate(true);
            };

            hfInstance.Upon("pp_submitProcess", (e) => {
                if (e.detail) {
                    hostedChargeAttemptRef.current += 1;
                    hostedChargeFailedRef.current = false;
                    setIsProcessing(true);
                    return;
                }
                const attempt = hostedChargeAttemptRef.current;
                window.setTimeout(() => {
                    if (
                        hostedChargeAttemptRef.current === attempt &&
                        !hostedChargeFailedRef.current &&
                        !confirmInFlightRef.current &&
                        !document.querySelector("iframe.hsted-Flds--r-secure3ds-iframe")
                    ) {
                        hostedChargeFailed({});
                    }
                }, 1500);
            });

            hfInstance.Upon("pp_responseFromServer", (e) => {
                const detail = e.detail || {};

                if (detail.errors) {
                    const errMsg =
                        detail.errors[0].message ||
                        detail.results.description ||
                        __("Payment error", "payplus-payment-gateway-slim");
                    const errCode = detail.results ? detail.results.error_code : 0;

                    if (
                        errMsg === "not-authorize-success" ||
                        errMsg === "payment-is-still-in-process"
                    ) {
                        return;
                    }

                    if (errMsg === "block-double-transactions" || errCode === 72) {
                        handleRegenerate();
                        return;
                    }

                    hostedChargeFailed(detail);
                    return;
                }

                if (detail.data && detail.data.status_code === "000") {
                    // Use order ID from WC response, not SDK's more_info (which is a cart hash)
                    const orderId = pendingOrderIdRef.current || detail.data.more_info;

                    if (confirmInFlightRef.current) {
                        return;
                    }
                    confirmInFlightRef.current = true;
                    hostedChargeFailedRef.current = true;

                    fetch(getAjaxUrl("payplus_slim_confirm_hosted"), {
                        method: "POST",
                        headers: { "Content-Type": "application/x-www-form-urlencoded" },
                        body:
                            "nonce=" +
                            encodeURIComponent(confirmNonce) +
                            "&order_id=" +
                            encodeURIComponent(orderId) +
                            "&order_key=" +
                            encodeURIComponent(pendingOrderKeyRef.current || "") +
                            "&page_request_uid=" +
                            encodeURIComponent(detail.data.page_request_uid || hostedData.page_request_uid || "") +
                            "&transaction_uid=" +
                            encodeURIComponent(detail.data.transaction_uid || ""),
                    })
                        .then((r) => r.json())
                        .then((res) => {
                            if (res.success && res.data.redirect) {
                                window.location.href = res.data.redirect;
                                return;
                            }
                            confirmInFlightRef.current = false;
                            setError(
                                res.data
                                    ? res.data.message
                                    : __(
                                          "Payment verification failed.",
                                          "payplus-payment-gateway-slim"
                                      )
                            );
                            resetEmbeddedCheckout();
                        })
                        .catch(() => {
                            // SDK top-redirect / page unload can abort fetch mid-flight.
                            if (document.visibilityState === "hidden") {
                                return;
                            }
                            confirmInFlightRef.current = false;
                            setError(
                                __(
                                    "Error verifying payment.",
                                    "payplus-payment-gateway-slim"
                                )
                            );
                            resetEmbeddedCheckout();
                        });
                    return;
                }

                hostedChargeFailed(detail);
            });

            hfInstance.Upon("pp_pageExpired", () => {
                handleRegenerate();
            });

            hfInstance.Upon("pp_noAttemptedRemaining", () => {
                handleRegenerate();
            });
        }, [handleRegenerate, resetEmbeddedCheckout]);

        // Blocks has its own checkout event pipeline. Start blocking as soon
        // as its payment setup/processing observer runs, before Store API
        // creates the order.
        useEffect(() => {
            if (displayMode !== "embedded") return;
            if (!onPaymentSetup) return;

            return onPaymentSetup(() => {
                setError("");
                setIsProcessing(true);
                return { type: emitResponse.responseTypes.SUCCESS };
            });
        }, [onPaymentSetup, emitResponse]);

        // Validation or Store API failures must restore Blocks' checkout and
        // payment stores so the shopper can edit fields and try again.
        useEffect(() => {
            if (displayMode !== "embedded" || !onCheckoutFail) return;
            return onCheckoutFail(() => {
                resetEmbeddedCheckout();
                hostedFieldsNeedsRegen = true;
                handleRegenerate();
                return true;
            });
        }, [onCheckoutFail, resetEmbeddedCheckout, handleRegenerate]);

        // Handle onCheckoutSuccess for payment-page and hosted-fields modes.
        useEffect(() => {
            if (!onCheckoutSuccess) return;

            const unsubscribe = onCheckoutSuccess(async (data) => {
                const details =
                    data.processingResponse?.paymentDetails || {};

                // Same-page payment-page modes.
                if (
                    details.payplus_slim_payment_iframe &&
                    details.payplus_slim_payment_url
                ) {
                    const isInline = !!details.payplus_slim_inline;

                    if (!isInline) {
                        try {
                            dispatch(CART_STORE_KEY).setIsCartDataStale(true);
                        } catch (e) {}
                        try {
                            dispatch(CART_STORE_KEY).invalidateResolutionForStore();
                        } catch (e) {}
                    }

                    setPopupData({
                        paymentUrl: details.payplus_slim_payment_url,
                        orderReceivedUrl:
                            details.payplus_slim_received_url || "",
                        orderId: details.payplus_slim_order_id || 0,
                        orderKey: details.payplus_slim_order_key || "",
                        mode: isInline ? "inline" : "popup",
                    });

                    if (isInline) {
                        inlinePaymentOpenRef.current = true;
                        inlineCartRevisionRef.current = cartRevision;
                    }

                    return true;
                }

                // Embedded (hosted fields) mode
                if (details.payplus_slim_hosted_fields && hfRef.current) {
                    setIsProcessing(true);
                    // Store order ID from WC response for confirm call
                    pendingOrderIdRef.current = details.payplus_slim_order_id || null;
                    pendingOrderKeyRef.current = details.payplus_slim_order_key || "";

                    try {
                        dispatch(CART_STORE_KEY).setIsCartDataStale(true);
                    } catch (e) {}

                    // Store API has now created the order. Update the exact
                    // hosted page mounted in this browser with the full order
                    // payload (including more_info=<order ID>) and do not
                    // charge until PayPlus confirms that update.
                    const bound = await updateHostedAmount(
                        pendingOrderIdRef.current,
                        pendingOrderKeyRef.current
                    );
                    if (!bound || !bound.success) {
                        setError(
                            bound && bound.data && bound.data.message
                                ? bound.data.message
                                : __(
                                      "Could not prepare payment. Please try again.",
                                      "payplus-payment-gateway-slim"
                                  )
                        );
                        hostedFieldsNeedsRegen = true;
                        handleRegenerate();
                        return true;
                    }

                    try {
                        await waitAndSubmitHostedPayment(
                            hfRef.current,
                            pendingOrderIdRef.current,
                            pendingOrderKeyRef.current
                        );
                    } catch (e) {
                        setError(
                            __(
                                "Could not confirm the payment page update. Please try again.",
                                "payplus-payment-gateway-slim"
                            )
                        );
                        hostedFieldsNeedsRegen = true;
                        handleRegenerate();
                    }
                    return true;
                }

                if (displayMode === "embedded") {
                    resetEmbeddedCheckout();
                }
                return true;
            });

            return unsubscribe;
        }, [onCheckoutSuccess, emitResponse, resetEmbeddedCheckout, cartRevision]);

        const closePopup = useCallback(() => {
            inlinePaymentOpenRef.current = false;
            setPopupData(null);

            try {
                dispatch(CHECKOUT_STORE_KEY).__internalSetIdle();
            } catch (e) {}
            try {
                dispatch(PAYMENT_STORE_KEY).__internalSetPaymentIdle();
            } catch (e) {}
            try {
                dispatch(CART_STORE_KEY).setIsCartDataStale(true);
            } catch (e) {}
            try {
                dispatch(CART_STORE_KEY).invalidateResolutionForStore();
            } catch (e) {}
        }, []);

        // Wait until WooCommerce has actually committed its success state.
        // Resetting inside onCheckoutSuccess is too early: core writes SUCCESS
        // after observers return and would overwrite our idle state.
        // We only need checkoutStatus.isComplete — the deprecated paymentStatus
        // properties are not needed here and emitted noisy console warnings.
        useEffect(() => {
            if (
                !popupData ||
                popupData.mode !== "inline" ||
                !(checkoutStatus && checkoutStatus.isComplete)
            ) {
                return;
            }

            const timer = window.setTimeout(() => {
                resetEmbeddedCheckout();
            }, 0);

            return () => window.clearTimeout(timer);
        }, [
            popupData,
            checkoutStatus && checkoutStatus.isComplete,
            resetEmbeddedCheckout,
        ]);

        // Blocks unmounts this content when another payment method is selected,
        // so reset during unmount instead of waiting for a prop change that this
        // component will never receive.
        useEffect(() => {
            return () => {
                if (!inlinePaymentOpenRef.current) {
                    return;
                }

                inlinePaymentOpenRef.current = false;
                resetEmbeddedCheckout();
                try {
                    dispatch(CART_STORE_KEY).setIsCartDataStale(true);
                } catch (e) {}
                try {
                    dispatch(CART_STORE_KEY).invalidateResolutionForStore();
                } catch (e) {}
            };
        }, [resetEmbeddedCheckout]);

        // Coupons, cart edits, and other total-changing updates invalidate the
        // order-bound PayPlus page that is currently displayed.
        useEffect(() => {
            if (!inlinePaymentOpenRef.current) {
                return;
            }

            if (
                inlineCartRevisionRef.current &&
                inlineCartRevisionRef.current !== cartRevision
            ) {
                closePopup();
                return;
            }

            inlineCartRevisionRef.current = cartRevision;
        }, [cartRevision, closePopup]);

        // Shipping changes have first-class Checkout Block observers. Clear the
        // order-bound iframe after WooCommerce accepts either a newly selected
        // rate or a newly calculated set of rates.
        useEffect(() => {
            if (displayMode !== "inline_iframe") {
                return;
            }

            const unsubscribers = [];
            [onShippingRateSelectSuccess, onShippingRateSuccess].forEach(
                (registerObserver) => {
                    if (!registerObserver) {
                        return;
                    }
                    unsubscribers.push(
                        registerObserver(() => {
                            if (inlinePaymentOpenRef.current) {
                                closePopup();
                            }
                            return true;
                        })
                    );
                }
            );

            return () => {
                unsubscribers.forEach((unsubscribe) => {
                    if (typeof unsubscribe === "function") {
                        unsubscribe();
                    }
                });
            };
        }, [
            onShippingRateSelectSuccess,
            onShippingRateSuccess,
            closePopup,
        ]);

        // Determine what to render based on display mode
        const children = [];

        if (displayMode === "embedded" && hostedData && !isRegenerating) {
            children.push(
                createElement(HostedFieldsForm, { key: "hf-" + sdkKey, onSdkReady: onSdkReady, sdkKey: sdkKey })
            );
            if (error) {
                children.push(
                    createElement("div", {
                        key: "err",
                        style: { color: "#dc3545", marginTop: "8px", fontSize: "14px" },
                    }, error)
                );
            }
        } else if (displayMode === "embedded" && isRegenerating && error) {
            // Show the "Reinitializing…" message while fetching fresh UUIDs
            children.push(
                createElement("div", {
                    key: "regen",
                    style: { color: "#555", marginTop: "8px", fontSize: "14px" },
                }, error)
            );
        } else if (description) {
            children.push(createElement("p", { key: "desc" }, description));
        }

        if (popupData && popupData.mode === "popup") {
            children.push(
                createPortal(
                    createElement(PopupOverlay, {
                        key: "popup",
                        paymentUrl: popupData.paymentUrl,
                        orderReceivedUrl: popupData.orderReceivedUrl,
                        orderId: popupData.orderId,
                        orderKey: popupData.orderKey || "",
                        onClose: closePopup,
                    }),
                    document.body
                )
            );
        }

        if (popupData && popupData.mode === "inline") {
            children.push(
                createElement(InlinePaymentFrame, {
                    key: "inline-payment-page",
                    paymentUrl: popupData.paymentUrl,
                    orderReceivedUrl: popupData.orderReceivedUrl,
                    orderId: popupData.orderId,
                    orderKey: popupData.orderKey || "",
                })
            );
        }

        if (displayMode === "embedded") {
            children.push(
                createElement(ProcessingOverlay, {
                    key: "processing-overlay",
                    visible: isProcessing,
                })
            );
        }

        return createElement(Fragment, null, ...children);
    };

    const Label = () =>
        createElement(
            "span",
            { className: "payplus-slim-method-label" },
            gatewayData.icon
                ? createElement("img", {
                      src: gatewayData.icon,
                      alt: "",
                      "aria-hidden": "true",
                      className: "payplus-slim-method-icon",
                  })
                : null,
            createElement("span", null, title)
        );

    registerPaymentMethod({
        name: "payplus-slim",
        label: createElement(Label, null),
        content: createElement(Content, null),
        edit: createElement(() =>
            description ? createElement("p", null, description) : null
        ),
        canMakePayment: () => gatewayData.isConfigured !== false,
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
    window.wc.wcBlocksData,
    window.wp.i18n
);
