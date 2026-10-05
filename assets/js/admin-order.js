/**
 * PayPlus Slim order screen: charge (capture) a J5 authorization.
 */
(function () {
    "use strict";

    var config = window.payplusSlimAdminOrder;
    if (!config) {
        return;
    }

    document.addEventListener("click", function (event) {
        var button = event.target.closest(".payplus-slim-capture__button");
        if (!button) {
            return;
        }

        var box = button.closest(".payplus-slim-capture");
        var input = box.querySelector(".payplus-slim-capture__amount");
        var notice = box.querySelector(".payplus-slim-capture__notice");
        var amount = input.value;

        if (!window.confirm(config.i18n.confirm.replace("%s", amount))) {
            return;
        }

        button.disabled = true;
        input.disabled = true;
        notice.classList.remove("is-error");
        notice.textContent = config.i18n.working;

        var body = new URLSearchParams();
        body.set("action", "payplus_slim_capture_authorization");
        body.set("nonce", config.nonce);
        body.set("order_id", box.getAttribute("data-order-id"));
        body.set("amount", amount);

        window.fetch(config.ajaxUrl, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: body.toString(),
        })
            .then(function (response) { return response.json(); })
            .then(function (response) {
                if (response && response.success) {
                    window.location.reload();
                    return;
                }
                throw new Error(response && response.data && response.data.message ? response.data.message : config.i18n.failed);
            })
            .catch(function (error) {
                notice.classList.add("is-error");
                notice.textContent = error && error.message ? error.message : config.i18n.failed;
                button.disabled = false;
                input.disabled = false;
            });
    });
})();
