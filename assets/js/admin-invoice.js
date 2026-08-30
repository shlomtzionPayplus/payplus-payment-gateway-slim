/**
 * PayPlus Slim — Invoice+ receipt lookup (admin orders list + single order).
 */
(function ($) {
    "use strict";

    var config = window.payplusSlimInvoice || {};
    var i18n = config.i18n || {};

    function lookup(orderIds) {
        if (!orderIds.length || !config.ajaxUrl) {
            return $.Deferred().resolve({ success: true, data: {} }).promise();
        }

        return $.ajax({
            type: "post",
            dataType: "json",
            url: config.ajaxUrl,
            data: {
                action: "payplus_slim_invoice_lookup",
                nonce: config.nonce,
                order_ids: orderIds,
            },
        });
    }

    function resultFor(data, orderId) {
        if (!data || !data.success || !data.data) {
            return { found: false };
        }
        return data.data[String(orderId)] || { found: false };
    }

    function bestUrl(item) {
        if (!item || !item.found) {
            return "";
        }
        return item.original_url || item.copy_url || "";
    }

    function linkHtml(url) {
        var title = i18n.viewReceipt || "View receipt";
        return (
            '<a class="payplus-slim-invoice__link" href="' +
            $("<div>").text(url).html() +
            '" target="_blank" rel="noopener noreferrer" title="' +
            $("<div>").text(title).html() +
            '"><span class="dashicons dashicons-media-document" aria-hidden="true"></span>' +
            '<span class="screen-reader-text">' +
            $("<div>").text(title).html() +
            "</span></a>"
        );
    }

    function fillListCell($cell, item) {
        var url = bestUrl(item);
        if (!url) {
            return;
        }
        $cell.attr("data-cached-url", url);
        $cell.html(linkHtml(url));
    }

    function loadList() {
        var ids = [];
        $(".payplus-slim-invoice[data-order-id]").each(function () {
            var $cell = $(this);
            if ($cell.attr("data-cached-url")) {
                return;
            }
            var id = parseInt($cell.attr("data-order-id"), 10);
            if (id > 0) {
                ids.push(id);
            }
        });

        if (!ids.length) {
            return;
        }

        var chunks = [];
        while (ids.length) {
            chunks.push(ids.splice(0, 50));
        }

        var chain = $.Deferred().resolve().promise();
        chunks.forEach(function (chunk) {
            chain = chain.then(function () {
                return lookup(chunk)
                    .done(function (response) {
                        chunk.forEach(function (id) {
                            var $cell = $(
                                '.payplus-slim-invoice[data-order-id="' + id + '"]'
                            );
                            fillListCell($cell, resultFor(response, id));
                        });
                    })
                    .fail(function () {
                        // Leave existing receipt status text. Do not break the table.
                    });
            });
        });
    }

    function bindSingle() {
        $(document).on("click", ".payplus-slim-invoice-view", function (event) {
            event.preventDefault();
            var $btn = $(this);
            var cached = $btn.attr("data-cached-url") || "";
            var $notice = $btn
                .closest(".payplus-slim-invoice-single")
                .find(".payplus-slim-invoice-single__notice");

            $notice.removeClass("is-error").text("");

            if (cached) {
                window.open(cached, "_blank", "noopener,noreferrer");
                return;
            }

            var orderId = parseInt($btn.attr("data-order-id"), 10);
            if (!orderId) {
                return;
            }

            $btn.prop("disabled", true);
            $notice.text(i18n.lookingUp || "Looking up receipt…");

            lookup([orderId])
                .done(function (response) {
                    var item = resultFor(response, orderId);
                    var url = bestUrl(item);
                    if (url) {
                        $btn.attr("data-cached-url", url);
                        $notice.text("");
                        window.open(url, "_blank", "noopener,noreferrer");
                        return;
                    }
                    $notice
                        .addClass("is-error")
                        .text(
                            i18n.receiptNotAvailable ||
                                "The receipt is not available yet."
                        );
                })
                .fail(function () {
                    $notice
                        .addClass("is-error")
                        .text(
                            i18n.receiptNotAvailable ||
                                "The receipt is not available yet."
                        );
                })
                .always(function () {
                    $btn.prop("disabled", false);
                });
        });
    }

    $(function () {
        try {
            loadList();
            bindSingle();
        } catch (e) {
            // Never break the orders table.
        }
    });
})(jQuery);
