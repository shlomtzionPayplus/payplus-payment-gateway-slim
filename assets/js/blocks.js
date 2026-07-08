((registry, settings, element, htmlEntities) => {
    "use strict";

    const { registerPaymentMethod } = registry;
    const { getSetting } = settings;
    const { createElement } = element;
    const { decodeEntities } = htmlEntities;

    const data = getSetting("payplus-slim_data", {});
    const title = decodeEntities(data.title || "Pay with Credit Card (PayPlus)");
    const description = decodeEntities(data.description || "");

    registerPaymentMethod({
        name: "payplus-slim",
        label: createElement(() => title),
        content: createElement(() => (description ? createElement("p", null, description) : null)),
        edit: createElement(() => (description ? createElement("p", null, description) : null)),
        canMakePayment: () => true,
        ariaLabel: title,
        supports: {
            features: data.supports || ["products"],
        },
    });
})(
    window.wc.wcBlocksRegistry,
    window.wc.wcSettings,
    window.wp.element,
    window.wp.htmlEntities
);
