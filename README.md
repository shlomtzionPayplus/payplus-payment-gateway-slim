# PayPlus Payment Gateway - Slim

WordPress.org listing file: [`readme.txt`](readme.txt)

License: GPLv2 or later — see [`LICENSE.txt`](LICENSE.txt)

## Development

Unminified frontend scripts live beside their `.min.js` builds:

```bash
npx terser assets/js/admin-settings.js -c -m -o assets/js/admin-settings.min.js
npx terser assets/js/admin-invoice.js -c -m -o assets/js/admin-invoice.min.js
npx terser assets/js/order-pay.js -c -m -o assets/js/order-pay.min.js
```

`assets/js/payplus-hosted-fields.min.js` is the PayPlus Hosted Fields SDK, copied unmodified from [`payplus-hosted-fields`](https://www.npmjs.com/package/payplus-hosted-fields) on npm (currently 1.4.4). To update: `npm pack payplus-hosted-fields@latest`, extract it, copy `package/dist/payplus-hosted-fields.min.js` over this file, and keep the header comment with the new version. Source: [PayPlus-Gateway/PayPlusHostedFields](https://github.com/PayPlus-Gateway/PayPlusHostedFields); build steps: [PayPlus-Gateway/hosted-fields-sample](https://github.com/PayPlus-Gateway/hosted-fields-sample). Slim’s own glue is `assets/js/hosted-fields.js`.
