/**
 * Shared checkout-busy sync for floating Apple / Google Pay buttons.
 *
 * Body starts with `payplus-slim-checkout-busy` (PHP). JS only removes it after
 * checkout is positively ready and stays ready for READY_HOLD_MS.
 */
(function (window, document) {
    "use strict";

    var BODY_BUSY_CLASS = "payplus-slim-checkout-busy";
    var READY_HOLD_MS = 1200;
    var wired = false;
    var classicUpdating = false;
    var seenClassicUpdated = false;
    var readyHoldTimer = null;
    var listeners = [];
    var bootTimer = null;

    function canUseBlocksData() {
        return !!(
            window.wp &&
            window.wp.data &&
            typeof window.wp.data.select === "function" &&
            window.wc &&
            window.wc.wcBlocksData
        );
    }

    function isCheckoutPage() {
        var body = document.body;
        if (!body) {
            return false;
        }

        return (
            body.classList.contains("woocommerce-checkout") ||
            body.classList.contains("woocommerce-order-pay") ||
            !!document.querySelector("form.checkout") ||
            !!document.querySelector(
                ".wp-block-woocommerce-checkout, .wc-block-checkout"
            )
        );
    }

    function isBlocksCheckoutPage() {
        return !!document.querySelector(
            ".wp-block-woocommerce-checkout, .wc-block-checkout"
        );
    }

    function isClassicCheckoutPage() {
        return !!document.querySelector("form.checkout");
    }

    function selectStore(key) {
        try {
            return window.wp.data.select(key);
        } catch (e) {
            return null;
        }
    }

    function isBlocksReady() {
        if (!isBlocksCheckoutPage()) {
            return true;
        }

        if (
            document.querySelector(
                ".wc-block-components-express-payment--disabled"
            )
        ) {
            return false;
        }

        if (
            document.querySelector(
                ".wc-block-checkout .wc-block-components-loading-mask, " +
                    ".wc-block-checkout .wc-block-components-spinner, " +
                    ".wc-block-components-totals-wrapper .wc-block-components-spinner, " +
                    ".wc-block-checkout.is-loading, " +
                    ".wp-block-woocommerce-checkout.is-loading"
            )
        ) {
            return false;
        }

        if (!canUseBlocksData()) {
            return false;
        }

        try {
            var stores = window.wc.wcBlocksData;
            var cart = selectStore(stores.CART_STORE_KEY);
            var checkout = selectStore(stores.CHECKOUT_STORE_KEY);
            var payment = selectStore(stores.PAYMENT_STORE_KEY);

            if (!cart || !checkout || !payment) {
                return false;
            }

            if (
                typeof cart.cartIsLoading === "function" &&
                cart.cartIsLoading()
            ) {
                return false;
            }

            if (
                typeof cart.hasFinishedResolution === "function" &&
                !cart.hasFinishedResolution("getCartData")
            ) {
                return false;
            }

            if (typeof cart.getCartTotals === "function") {
                var totals = cart.getCartTotals();
                if (!totals || typeof totals.total_price === "undefined") {
                    return false;
                }
            }

            if (
                typeof checkout.isCalculating === "function" &&
                checkout.isCalculating()
            ) {
                return false;
            }

            if (
                typeof checkout.isProcessing === "function" &&
                checkout.isProcessing()
            ) {
                return false;
            }

            if (
                typeof checkout.isBeforeProcessing === "function" &&
                checkout.isBeforeProcessing()
            ) {
                return false;
            }

            if (
                typeof checkout.isAfterProcessing === "function" &&
                checkout.isAfterProcessing()
            ) {
                return false;
            }

            if (typeof checkout.isIdle === "function" && !checkout.isIdle()) {
                return false;
            }

            if (
                typeof payment.paymentMethodsInitialized === "function" &&
                !payment.paymentMethodsInitialized()
            ) {
                return false;
            }

            if (
                document.querySelector(".wc-block-components-express-payment") &&
                typeof payment.expressPaymentMethodsInitialized ===
                    "function" &&
                !payment.expressPaymentMethodsInitialized()
            ) {
                return false;
            }

            if (
                typeof cart.isCustomerDataUpdating === "function" &&
                cart.isCustomerDataUpdating()
            ) {
                return false;
            }

            if (
                typeof cart.hasPendingItemsOperations === "function" &&
                cart.hasPendingItemsOperations()
            ) {
                return false;
            }
        } catch (e) {
            return false;
        }

        return true;
    }

    function hasClassicPaymentMethods() {
        return !!document.querySelector(
            'form.checkout input[name="payment_method"], ' +
                "#payment .payment_methods li, " +
                ".woocommerce-checkout-payment .payment_methods li"
        );
    }

    function isClassicDomBusy() {
        var form = document.querySelector("form.checkout");
        if (form && form.classList.contains("processing")) {
            return true;
        }

        return !!document.querySelector(
            ".woocommerce-checkout-payment .blockUI, " +
                ".woocommerce-checkout-review-order .blockUI, " +
                "form.checkout .blockUI, " +
                "form.checkout .blockOverlay, " +
                ".woocommerce-checkout-payment.processing"
        );
    }

    function isClassicReady() {
        if (!isClassicCheckoutPage()) {
            return true;
        }

        // Actively refreshing.
        if (classicUpdating || isClassicDomBusy()) {
            return false;
        }

        // Prefer the WooCommerce event, but do not require it — scripts often
        // bind after the first updated_checkout already fired.
        if (seenClassicUpdated && hasClassicPaymentMethods()) {
            return true;
        }

        // Fallback: payment methods are on the page and nothing is blocking.
        return hasClassicPaymentMethods();
    }

    function isCheckoutReady() {
        if (!isCheckoutPage()) {
            return true;
        }

        if (isBlocksCheckoutPage() && !isBlocksReady()) {
            return false;
        }

        if (isClassicCheckoutPage() && !isClassicReady()) {
            return false;
        }

        return true;
    }

    function clearReadyHold() {
        if (readyHoldTimer) {
            window.clearTimeout(readyHoldTimer);
            readyHoldTimer = null;
        }
    }

    function setBodyBusy(busy) {
        if (!document.body) {
            return;
        }
        document.body.classList.toggle(BODY_BUSY_CLASS, !!busy);
    }

    function isBodyBusy() {
        return !!(document.body && document.body.classList.contains(BODY_BUSY_CLASS));
    }

    function notifyListeners(busy) {
        for (var i = 0; i < listeners.length; i++) {
            listeners[i](!!busy);
        }
    }

    function notify() {
        if (!isCheckoutPage()) {
            clearReadyHold();
            setBodyBusy(false);
            notifyListeners(false);
            return;
        }

        if (!isCheckoutReady()) {
            clearReadyHold();
            setBodyBusy(true);
            notifyListeners(true);
            return;
        }

        // Ready now.
        if (!isBodyBusy()) {
            notifyListeners(false);
            return;
        }

        // Still marked busy from PHP / a refresh — require a stable ready window.
        notifyListeners(true);
        if (!readyHoldTimer) {
            readyHoldTimer = window.setTimeout(function () {
                readyHoldTimer = null;
                if (isCheckoutReady()) {
                    setBodyBusy(false);
                    notifyListeners(false);
                } else {
                    notify();
                }
            }, READY_HOLD_MS);
        }
    }

    function ensureWired() {
        if (wired) {
            return;
        }
        wired = true;

        if (isCheckoutPage()) {
            setBodyBusy(true);
        }

        if (isClassicCheckoutPage()) {
            // If the first AJAX refresh already finished before we bound, do not
            // latch forever on a missed updated_checkout event.
            if (!isClassicDomBusy() && hasClassicPaymentMethods()) {
                classicUpdating = false;
                seenClassicUpdated = true;
            } else {
                classicUpdating = true;
                seenClassicUpdated = false;
            }
        }

        if (window.jQuery) {
            window
                .jQuery(document.body)
                .on("update_checkout.payplusSlimWalletBusy", function () {
                    classicUpdating = true;
                    seenClassicUpdated = false;
                    clearReadyHold();
                    setBodyBusy(true);
                    notify();
                })
                .on(
                    "updated_checkout.payplusSlimWalletBusy init_checkout.payplusSlimWalletBusy",
                    function () {
                        classicUpdating = false;
                        seenClassicUpdated = true;
                        notify();
                    }
                );
        }

        if (canUseBlocksData()) {
            window.wp.data.subscribe(notify);
        } else {
            var waitStore = window.setInterval(function () {
                if (canUseBlocksData()) {
                    window.clearInterval(waitStore);
                    window.wp.data.subscribe(notify);
                    notify();
                }
            }, 100);
            window.setTimeout(function () {
                window.clearInterval(waitStore);
            }, 20000);
        }

        if (window.MutationObserver && document.body) {
            var scheduled = null;
            var observer = new MutationObserver(function () {
                if (scheduled) {
                    return;
                }
                scheduled = window.setTimeout(function () {
                    scheduled = null;
                    notify();
                }, 50);
            });
            observer.observe(document.body, {
                subtree: true,
                childList: true,
                attributes: true,
                attributeFilter: [
                    "class",
                    "aria-busy",
                    "aria-disabled",
                    "disabled",
                ],
            });
        }

        var tries = 0;
        bootTimer = window.setInterval(function () {
            tries += 1;

            // Classic fail-safe: if fragments are idle with payment methods but
            // we somehow missed events, stop latching busy.
            if (
                isClassicCheckoutPage() &&
                !isClassicDomBusy() &&
                hasClassicPaymentMethods()
            ) {
                classicUpdating = false;
                seenClassicUpdated = true;
            }

            notify();
            if (tries > 200 || (!isBodyBusy() && isCheckoutReady())) {
                window.clearInterval(bootTimer);
                bootTimer = null;
            }
        }, 100);
    }

    function bindFloatingWalletBusy(button) {
        if (!button) {
            return function () {};
        }

        ensureWired();

        function apply(busy) {
            var processing = button.classList.contains("is-processing");
            var disabled = !!busy || processing;
            button.disabled = disabled;
            button.classList.toggle("is-checkout-busy", !!busy);
            button.setAttribute("aria-busy", disabled ? "true" : "false");
        }

        listeners.push(apply);
        apply(true);
        notify();

        return function syncBusy() {
            apply(
                isBodyBusy() ||
                    !isCheckoutReady() ||
                    button.classList.contains("is-processing")
            );
        };
    }

    window.payplusSlimBindFloatingWalletBusy = bindFloatingWalletBusy;
    window.payplusSlimIsCheckoutBusy = function () {
        return isCheckoutPage() && (isBodyBusy() || !isCheckoutReady());
    };
})(window, document);
