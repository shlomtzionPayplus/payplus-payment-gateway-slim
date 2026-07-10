/**
 * Floating shortcut for the Google Pay payment-page gateway.
 *
 * The shortcut does not bypass WooCommerce. It selects the registered gateway
 * and activates the normal Place Order button so checkout validation and order
 * creation remain authoritative.
 */
(() => {
    "use strict";

    if (
        typeof payplusSlimGooglePayFloating === "undefined" ||
        document.getElementById("payplus-slim-google-pay-floating")
    ) {
        return;
    }

    const config = payplusSlimGooglePayFloating;
    const button = document.createElement("button");
    button.type = "button";
    button.id = "payplus-slim-google-pay-floating";
    button.className = "payplus-slim-google-pay-floating";
    button.setAttribute("aria-label", config.label);

    const icon = document.createElement("img");
    icon.src = config.iconUrl;
    icon.alt = "";
    icon.setAttribute("aria-hidden", "true");
    button.appendChild(icon);

    const text = document.createElement("span");
    text.textContent = config.label;
    button.appendChild(text);

    const resetButton = () => {
        button.disabled = false;
        button.classList.remove("is-processing");
    };

    const submitClassicCheckout = () => {
        const radio = document.querySelector(
            'form.checkout input[name="payment_method"][value="' +
                config.gatewayId +
                '"]'
        );
        const placeOrder = document.getElementById("place_order");

        if (!radio || !placeOrder) return false;

        if (!radio.checked) {
            radio.checked = true;
            if (window.jQuery) {
                window.jQuery(radio).trigger("change");
            } else {
                radio.dispatchEvent(new Event("change", { bubbles: true }));
            }
        }

        window.setTimeout(() => placeOrder.click(), 50);
        return true;
    };

    const submitBlocksCheckout = () => {
        const radio =
            document.querySelector(
                'input[type="radio"][value="' + config.gatewayId + '"]'
            ) ||
            document.querySelector(
                'input[id*="' + config.gatewayId + '"]'
            );
        const placeOrder = document.querySelector(
            ".wc-block-components-checkout-place-order-button"
        );

        if (!radio || !placeOrder) return false;

        if (!radio.checked) {
            radio.click();
        }

        window.setTimeout(() => placeOrder.click(), 100);
        return true;
    };

    button.addEventListener("click", () => {
        button.disabled = true;
        button.classList.add("is-processing");

        if (!submitClassicCheckout() && !submitBlocksCheckout()) {
            resetButton();
            const paymentArea = document.querySelector(
                ".woocommerce-checkout-payment, .wc-block-checkout__payment-method"
            );
            if (paymentArea) {
                paymentArea.scrollIntoView({ behavior: "smooth", block: "center" });
            }
            return;
        }

        window.setTimeout(resetButton, 3000);
    });

    document.body.appendChild(button);

    if (window.jQuery) {
        window.jQuery(document.body).on("checkout_error", resetButton);
    }
})();
