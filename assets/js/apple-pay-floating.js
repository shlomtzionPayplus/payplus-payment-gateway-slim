/**
 * Apple Pay availability + optional floating shortcut.
 *
 * Availability follows Apple Pay: ApplePaySession.canMakePayments().
 * No user-agent sniffing. When unavailable, hide the payment-list entry.
 *
 * The floating shortcut (when localized) does not bypass WooCommerce. It
 * selects the registered gateway and activates Place Order so checkout
 * validation and order creation remain authoritative.
 */
(() => {
    "use strict";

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

    if (!canMakeApplePayPayments()) {
        if (document.body) {
            document.body.classList.add("payplus-slim-hide-apple-pay-list");
        }
        return;
    }

    if (
        typeof payplusSlimApplePayFloating === "undefined" ||
        document.getElementById("payplus-slim-apple-pay-floating")
    ) {
        return;
    }

    const config = payplusSlimApplePayFloating;
    const button = document.createElement("button");
    button.type = "button";
    button.id = "payplus-slim-apple-pay-floating";
    button.className = "payplus-slim-apple-pay-floating";
    button.setAttribute("aria-label", config.label);
    button.disabled = true;
    button.classList.add("is-checkout-busy");
    button.setAttribute("aria-busy", "true");

    const icon = document.createElement("img");
    icon.src = config.iconUrl;
    icon.alt = "";
    icon.setAttribute("aria-hidden", "true");
    button.appendChild(icon);

    const syncBusy =
        typeof window.payplusSlimBindFloatingWalletBusy === "function"
            ? window.payplusSlimBindFloatingWalletBusy(button)
            : () => {
                  button.disabled = false;
                  button.classList.remove("is-checkout-busy");
                  button.setAttribute("aria-busy", "false");
              };

    const resetButton = () => {
        button.classList.remove("is-processing");
        syncBusy();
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
        if (
            button.disabled ||
            button.classList.contains("is-checkout-busy") ||
            (typeof window.payplusSlimIsCheckoutBusy === "function" &&
                window.payplusSlimIsCheckoutBusy())
        ) {
            return;
        }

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
    syncBusy();

    if (window.jQuery) {
        window.jQuery(document.body).on("checkout_error", resetButton);
    }
})();
