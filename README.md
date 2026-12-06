# MasterKasa for WooCommerce

Ukrainian fiscal receipts (PRRO) for WooCommerce orders and refunds through the
[MasterKit Kasa](https://kasa.masterkit.ua) service.

The plugin itself is in [`masterkasa/`](masterkasa/) — that folder is what ships to
the WordPress.org plugin directory. User documentation, external services and FAQ
are in [`masterkasa/readme.txt`](masterkasa/readme.txt).

## Requirements

WordPress 7.0+, WooCommerce 11.2+, PHP 7.4+.

## Development

```bash
composer install && npm install
bin/check.sh                 # php -l, PHPCS (WooCommerce-Core, PHPCompatibilityWP), PHPStan, PHPUnit
npx wp-env start             # local site http://localhost:8888 (admin / password)
bin/integration.sh           # checks on the local site (recreates the plugin tables)
bin/e2e-mock.sh              # browser scenario against the Kasa mock (tests/mock-kasa)
bin/build-zip.sh             # dist/masterkasa-<version>.zip with release checks
npx wp-env stop
```

Browser tests use `playwright-core`; set `CHROME_HEADLESS_SHELL` to a Chromium
headless shell binary.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).
