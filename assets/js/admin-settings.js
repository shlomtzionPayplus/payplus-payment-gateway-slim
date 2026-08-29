/**
 * PayPlus Slim admin settings: toggle sections by display mode / environment.
 */
(function ($) {
    "use strict";

    function getDisplayMode() {
        return $("#woocommerce_payplus-slim_display_mode").val() || "redirect";
    }

    function isSandboxEnvironment() {
        return $("#woocommerce_payplus-slim_api_test_mode").val() === "yes";
    }

    function toggleRows($fields, show) {
        $fields.each(function () {
            $(this).closest("tr").toggle(!!show);
        });
    }

    function syncVisibility() {
        var mode = getDisplayMode();
        var isEmbedded = mode === "embedded";
        var isIframe =
            ["inline_iframe", "iframe_page", "popup_iframe"].indexOf(mode) !== -1;
        var isPaymentPage = !isEmbedded;
        var isSandbox = isSandboxEnvironment();

        toggleRows($(".payplus-slim-field-embedded"), isEmbedded);

        toggleRows($(".payplus-slim-field-iframe"), isIframe);
        toggleRows($(".payplus-slim-field-payment-page"), isPaymentPage);

        toggleRows($(".payplus-slim-field-production"), !isSandbox);
        toggleRows($(".payplus-slim-field-sandbox"), isSandbox);

        var googlePayEnabled = $(
            "#woocommerce_payplus-slim_enable_google_pay_button"
        ).is(":checked");
        toggleRows($(".payplus-slim-field-google-pay"), googlePayEnabled);

        var applePayEnabled = $(
            "#woocommerce_payplus-slim_enable_apple_pay_button"
        ).is(":checked");
        toggleRows($(".payplus-slim-field-apple-pay"), applePayEnabled);

        var payingVat =
            $("#woocommerce_payplus-slim_paying_vat").val() || "yes";
        var showFallback = payingVat === "yes" || payingVat === "il_only";
        toggleRows($(".payplus-slim-field-fallback-vat"), showFallback);

        var fallbackEnabled = $(
            "#woocommerce_payplus-slim_fallback_vat_enabled"
        ).is(":checked");
        toggleRows(
            $(".payplus-slim-field-fallback-vat-pct"),
            showFallback && fallbackEnabled
        );

        ensureNoPassVatWarning();
        $(".payplus-slim-vat-no-pass-warning").toggleClass(
            "is-visible",
            payingVat === "no"
        );
        $(".payplus-slim-vat-no-pass-note").toggle(payingVat === "no");

        syncCredentialsTestUi();
        syncSectionCards(isEmbedded);
    }

    var SHOW_ALL_STORAGE_KEY = "payplus_slim_show_all_settings";

    function isShowAllSettings() {
        return $("body").hasClass("payplus-slim-show-all-settings");
    }

    /**
     * Hide empty / mode-specific white section cards.
     * When "Core settings" is on, only core sections stay visible.
     */
    function syncSectionCards(isEmbedded) {
        var showAll = isShowAllSettings();

        $(".payplus-slim-settings-section").each(function () {
            var $section = $(this);

            if (
                $section.hasClass("payplus-slim-settings-section--advanced") &&
                !showAll
            ) {
                $section.hide();
                return;
            }

            if ($section.hasClass("payplus-slim-settings-section--embedded")) {
                $section.toggle(!!isEmbedded);
                return;
            }

            var $rows = $section.find("table.form-table tr");
            if (!$rows.length) {
                $section.show();
                return;
            }

            var anyVisible = $rows.toArray().some(function (row) {
                return $(row).css("display") !== "none";
            });
            $section.toggle(anyVisible);
        });
    }

    /**
     * Side Apple-style switch: default ON = core sections only.
     */
    function initShowAllSettingsToggle() {
        if (!$(".payplus-slim-settings").length) {
            return;
        }

        var i18n = (window.payplusSlimAdmin && window.payplusSlimAdmin.i18n) || {};
        var labelText = i18n.coreSettings || "Core settings";
        var hintOn =
            i18n.coreSettingsHintOn ||
            "On: General, Display Mode, and API Credentials only.";
        var hintOff =
            i18n.coreSettingsHintOff ||
            "Off: General, Display Mode, API Credentials, PayPlus Embedded, Express Checkout, Google Pay & Apple Pay, Orders & Transactions, and Logging.";

        var stored = null;
        try {
            stored = window.localStorage.getItem(SHOW_ALL_STORAGE_KEY);
        } catch (e) {
            stored = null;
        }
        // Storage still tracks "show all"; default is core (ON).
        var coreOn = stored !== "1";

        var $panel = $(
            '<div class="payplus-slim-show-all" role="group">' +
                '<div class="payplus-slim-show-all__text">' +
                '<span class="payplus-slim-show-all__label"></span>' +
                '<span class="payplus-slim-show-all__hint"></span>' +
                "</div>" +
                '<button type="button" class="payplus-slim-switch" role="switch" aria-checked="true">' +
                '<span class="payplus-slim-switch__knob" aria-hidden="true"></span>' +
                "</button>" +
                "</div>"
        );
        $panel.find(".payplus-slim-show-all__label").text(labelText);

        var $toolbar = $(".payplus-slim-settings-toolbar").first();
        if ($toolbar.length) {
            $toolbar.append($panel);
        } else {
            $(".payplus-slim-settings").first().prepend($panel);
        }

        var $switch = $panel.find(".payplus-slim-switch");
        var $hint = $panel.find(".payplus-slim-show-all__hint");

        function apply(core) {
            coreOn = !!core;
            var showAll = !coreOn;
            $("body").toggleClass("payplus-slim-show-all-settings", showAll);
            $switch.attr("aria-checked", coreOn ? "true" : "false");
            $panel.toggleClass("is-on", coreOn);
            $hint.text(coreOn ? hintOn : hintOff);
            try {
                window.localStorage.setItem(
                    SHOW_ALL_STORAGE_KEY,
                    showAll ? "1" : "0"
                );
            } catch (e) {}
            syncVisibility();
        }

        $switch.on("click", function () {
            apply(!coreOn);
        });

        apply(coreOn);
    }

    function ensureNoPassVatWarning() {
        var $select = $("#woocommerce_payplus-slim_paying_vat");
        if (!$select.length || $(".payplus-slim-vat-no-pass-warning").length) {
            return;
        }

        var message =
            (window.payplusSlimAdmin &&
                window.payplusSlimAdmin.i18n &&
                window.payplusSlimAdmin.i18n.noPassVatWarning) ||
            "Do not pass: no VAT will be sent to PayPlus.";

        $select.after(
            $("<p/>", {
                class: "payplus-slim-vat-no-pass-warning description",
                text: message,
            })
        );
    }

    function bindExpressGooglePayInit() {
        var $checkbox = $("#woocommerce_payplus-slim_express_enable_google_pay");
        if (!$checkbox.length || !window.payplusSlimAdmin) {
            return;
        }

        $checkbox.on("change", function (event) {
            event.preventDefault();
            var $self = $(this);
            var checked = $self.prop("checked");
            var $error = $(".error-express-checkout");
            var $loading = $(".loading-express");

            $error.html("");
            if (!checked) {
                return;
            }

            $loading.fadeIn();
            $.ajax({
                type: "post",
                dataType: "json",
                url: window.payplusSlimAdmin.ajaxUrl,
                data: {
                    action: "payplus_slim_express_initialized",
                    method: "google-pay",
                    nonce: window.payplusSlimAdmin.nonce,
                },
                success: function (response) {
                    $loading.fadeOut();
                    if (!response || !response.status) {
                        var description =
                            (response &&
                                response.response_initialized &&
                                response.response_initialized.results &&
                                response.response_initialized.results.description) ||
                            "Express Checkout initialization failed";
                        if (description && typeof description === "object") {
                            description =
                                description.description || JSON.stringify(description);
                        }
                        $error.html("<b>PayPlus error: </b>" + description);
                        $self.prop("checked", false);
                    }
                },
                error: function () {
                    $loading.fadeOut();
                    $error.html(
                        "<b>PayPlus error: </b>Could not reach PayPlus to initialize Google Pay."
                    );
                    $self.prop("checked", false);
                },
            });
        });
    }

    function getActiveCredentialFields() {
        var isSandbox =
            $("#woocommerce_payplus-slim_api_test_mode").val() === "yes";
        if (isSandbox) {
            return {
                env: "sandbox",
                apiKey: $("#woocommerce_payplus-slim_dev_api_key").val() || "",
                secretKey:
                    $("#woocommerce_payplus-slim_dev_secret_key").val() || "",
                pageUid:
                    $("#woocommerce_payplus-slim_dev_payment_page_id").val() ||
                    "",
            };
        }
        return {
            env: "production",
            apiKey: $("#woocommerce_payplus-slim_api_key").val() || "",
            secretKey: $("#woocommerce_payplus-slim_secret_key").val() || "",
            pageUid: $("#woocommerce_payplus-slim_payment_page_id").val() || "",
        };
    }

    function credentialsAreComplete(fields) {
        return !!(
            String(fields.apiKey).trim() &&
            String(fields.secretKey).trim() &&
            String(fields.pageUid).trim()
        );
    }

    function syncCredentialsTestUi() {
        var $wrap = $("#payplus-slim-credentials-test");
        if (!$wrap.length) {
            return;
        }

        var fields = getActiveCredentialFields();
        var complete = credentialsAreComplete(fields);
        var verifiedHash = String($wrap.attr("data-verified-hash") || "");
        var verifiedEnv = String($wrap.attr("data-verified-env") || "");
        var stillLooksVerified =
            verifiedHash !== "" &&
            complete &&
            verifiedEnv !== "" &&
            verifiedEnv === fields.env;

        $wrap.attr("data-env", fields.env);
        $wrap.toggleClass("is-verified", stillLooksVerified);
        $wrap
            .find(".payplus-slim-credentials-test-btn")
            .prop("disabled", !complete)
            .toggle(!stillLooksVerified);
        $wrap
            .find(".payplus-slim-credentials-verified")
            .toggleClass("is-visible", stillLooksVerified);
        $wrap
            .find(".payplus-slim-credentials-retest")
            .toggleClass("is-visible", stillLooksVerified);

        if (!complete) {
            $wrap.removeClass("is-verified");
            $wrap
                .find(".payplus-slim-credentials-verified")
                .removeClass("is-visible");
            $wrap
                .find(".payplus-slim-credentials-retest")
                .removeClass("is-visible");
            $wrap
                .find(".payplus-slim-credentials-test-btn")
                .show()
                .prop("disabled", true);
        }
    }

    function setCredentialsStatus(message, isError) {
        var $status = $(".payplus-slim-credentials-test-status");
        $status.text(message || "");
        $status.toggleClass("is-error", !!isError);
    }

    function runCredentialsTest() {
        var admin = window.payplusSlimAdmin || {};
        var fields = getActiveCredentialFields();
        var $wrap = $("#payplus-slim-credentials-test");
        var $btn = $wrap.find(".payplus-slim-credentials-test-btn");
        var $retest = $wrap.find(".payplus-slim-credentials-retest");

        if (!credentialsAreComplete(fields)) {
            setCredentialsStatus(
                (admin.i18n && admin.i18n.credentialsNeedKeys) ||
                    "Enter API Key, Secret Key, and Payment Page UID first.",
                true
            );
            return;
        }

        $btn.prop("disabled", true);
        $retest.prop("disabled", true);
        setCredentialsStatus(
            (admin.i18n && admin.i18n.credentialsTesting) ||
                "Testing credentials…",
            false
        );

        $.ajax({
            type: "post",
            dataType: "json",
            url: admin.ajaxUrl,
            data: {
                action: "payplus_slim_test_credentials",
                nonce: admin.adminNonce,
                environment: fields.env,
                api_key: fields.apiKey,
                secret_key: fields.secretKey,
                payment_page_uid: fields.pageUid,
                hide_other_charge_methods:
                    $("#woocommerce_payplus-slim_hide_other_charge_methods").val() ||
                    "yes",
            },
            success: function (response) {
                $btn.prop("disabled", false);
                $retest.prop("disabled", false);
                if (!response || !response.success || !response.data) {
                    var err =
                        (response &&
                            response.data &&
                            response.data.message) ||
                        (admin.i18n && admin.i18n.credentialsFailed) ||
                        "Credentials test failed.";
                    setCredentialsStatus(err, true);
                    $wrap.removeClass("is-verified");
                    syncCredentialsTestUi();
                    return;
                }

                $wrap.attr(
                    "data-verified-hash",
                    response.data.verified_hash || "1"
                );
                $wrap.attr("data-verified-env", fields.env);
                $wrap.addClass("is-verified");
                $wrap
                    .find(".payplus-slim-credentials-verified")
                    .addClass("is-visible");
                $wrap
                    .find(".payplus-slim-credentials-retest")
                    .addClass("is-visible");
                $wrap.find(".payplus-slim-credentials-test-btn").hide();
                setCredentialsStatus(response.data.message || "", false);

                if (response.data.payment_page_link) {
                    window.open(response.data.payment_page_link, "_blank");
                }
            },
            error: function (xhr) {
                $btn.prop("disabled", false);
                $retest.prop("disabled", false);
                var err =
                    (xhr.responseJSON &&
                        xhr.responseJSON.data &&
                        xhr.responseJSON.data.message) ||
                    (admin.i18n && admin.i18n.credentialsFailed) ||
                    "Credentials test failed.";
                setCredentialsStatus(err, true);
            },
        });
    }

    function bindCredentialsTest() {
        var $wrap = $("#payplus-slim-credentials-test");
        if (!$wrap.length) {
            return;
        }

        syncCredentialsTestUi();

        $(document.body).on(
            "input change",
            "#woocommerce_payplus-slim_api_test_mode, #woocommerce_payplus-slim_api_key, #woocommerce_payplus-slim_secret_key, #woocommerce_payplus-slim_payment_page_id, #woocommerce_payplus-slim_dev_api_key, #woocommerce_payplus-slim_dev_secret_key, #woocommerce_payplus-slim_dev_payment_page_id",
            function () {
                // Any credential edit invalidates the current Verified state in the UI.
                if (
                    $(this).is(
                        "#woocommerce_payplus-slim_api_key, #woocommerce_payplus-slim_secret_key, #woocommerce_payplus-slim_payment_page_id, #woocommerce_payplus-slim_dev_api_key, #woocommerce_payplus-slim_dev_secret_key, #woocommerce_payplus-slim_dev_payment_page_id"
                    )
                ) {
                    $wrap.attr("data-verified-hash", "");
                    $wrap.attr("data-verified-env", "");
                }
                syncCredentialsTestUi();
                setCredentialsStatus("", false);
            }
        );

        $wrap.on(
            "click",
            ".payplus-slim-credentials-test-btn, .payplus-slim-credentials-retest",
            function (event) {
                event.preventDefault();
                runCredentialsTest();
            }
        );
    }

    /**
     * Floating Save on the inline-end side while dirty and the bottom Save
     * is off-screen (RTL-aware via CSS inset-inline-end).
     */
    function initStickySave() {
        if (!$(".payplus-slim-settings").length) {
            return;
        }

        var $form = $("#mainform");
        var $submitWrap = $form.find("p.submit").first();
        var $original = $submitWrap
            .find(
                ".woocommerce-save-button, button[name='save'], input[name='save']"
            )
            .first();

        if (!$form.length || !$submitWrap.length || !$original.length) {
            return;
        }

        var label =
            $.trim($original.text()) ||
            $original.val() ||
            (window.payplusSlimAdmin &&
                window.payplusSlimAdmin.i18n &&
                window.payplusSlimAdmin.i18n.saveChanges) ||
            "Save changes";

        var $float = $(
            '<div class="payplus-slim-sticky-save" aria-hidden="true">' +
                '<button type="button" class="button button-primary components-button is-primary payplus-slim-sticky-save__btn"></button>' +
                "</div>"
        );
        $float.find("button").text(label);
        $("body").append($float);

        var dirty = false;
        var bottomInView = false;

        function refresh() {
            var show = dirty && !bottomInView;
            $float.toggleClass("is-visible", show);
            $float.attr("aria-hidden", show ? "false" : "true");
        }

        function markDirty() {
            if (dirty) {
                return;
            }
            dirty = true;
            refresh();
        }

        $form.on("change input", "input, textarea, select", function (event) {
            if ($(event.target).closest(".payplus-slim-credentials-test").length) {
                return;
            }
            markDirty();
        });

        // WC enables .woocommerce-save-button when the form becomes dirty.
        if (typeof MutationObserver !== "undefined" && $original[0]) {
            new MutationObserver(function () {
                if (!$original.prop("disabled")) {
                    markDirty();
                }
            }).observe($original[0], {
                attributes: true,
                attributeFilter: ["disabled"],
            });
        }

        if (typeof IntersectionObserver !== "undefined" && $submitWrap[0]) {
            new IntersectionObserver(
                function (entries) {
                    entries.forEach(function (entry) {
                        bottomInView = !!entry.isIntersecting;
                        refresh();
                    });
                },
                {
                    root: null,
                    threshold: 0.2,
                }
            ).observe($submitWrap[0]);
        }

        $float.on("click", ".payplus-slim-sticky-save__btn", function (event) {
            event.preventDefault();
            if ($original.prop("disabled")) {
                $original.prop("disabled", false).removeAttr("disabled");
            }
            $original.trigger("click");
        });
    }

    $(function () {
        if (!$("#woocommerce_payplus-slim_display_mode").length) {
            return;
        }

        syncVisibility();
        bindExpressGooglePayInit();
        bindCredentialsTest();
        initShowAllSettingsToggle();
        initStickySave();
        $(document.body).on(
            "change",
            "#woocommerce_payplus-slim_display_mode, #woocommerce_payplus-slim_api_test_mode, #woocommerce_payplus-slim_enable_google_pay_button, #woocommerce_payplus-slim_enable_apple_pay_button, #woocommerce_payplus-slim_paying_vat, #woocommerce_payplus-slim_fallback_vat_enabled",
            syncVisibility
        );

        // Remember Charge's Successful Order Status so Auth's On Hold default
        // can be reverted when switching back.
        var $status = $("#woocommerce_payplus-slim_successful_order_status");
        var $type = $("#woocommerce_payplus-slim_transaction_type");
        var lastChargeSuccessfulStatus = "processing";

        if ($status.length && $type.length) {
            if (String($type.val()) !== "2") {
                lastChargeSuccessfulStatus = $status.val() || "processing";
            }

            $status.on("change", function () {
                if (String($type.val()) !== "2") {
                    lastChargeSuccessfulStatus = $(this).val() || "processing";
                }
            });

            $type.on("change", function () {
                if (!$status.length) {
                    return;
                }
                if (String($(this).val()) === "2") {
                    lastChargeSuccessfulStatus = $status.val() || "processing";
                    $status.val("on-hold");
                } else {
                    $status.val(lastChargeSuccessfulStatus);
                }
            });
        }
    });
})(jQuery);
