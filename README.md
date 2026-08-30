# PayPlus Payment Gateway - Slim

WordPress.org listing file: [`readme.txt`](readme.txt)

License: GPLv2 or later — see [`LICENSE.txt`](LICENSE.txt)

## Development

Unminified frontend scripts live beside their `.min.js` builds:

```bash
npx terser assets/js/admin-settings.js -c -m -o assets/js/admin-settings.min.js
npx terser assets/js/admin-invoice.js -c -m -o assets/js/admin-invoice.min.js
```

`assets/js/payplus-hosted-fields.min.js` is the official PayPlus Hosted Fields SDK (compiled). Slim’s own glue is `assets/js/hosted-fields.js`.
