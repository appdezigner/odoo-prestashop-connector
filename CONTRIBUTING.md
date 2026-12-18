# Contributing

## Setup

You need PHP 8.1+, Composer and Docker.

```bash
composer install
docker/dev.sh                                                      # PrestaShop 9 + Odoo 19
ODOO_VERSION=17.0 PRESTASHOP_TAG=8.1.7-8.1-apache docker/dev.sh    # other versions
docker/dev.sh update                                               # after a change in the module
docker/dev.sh stop                                                 # delete everything
```

## Layout

| Folder | Role |
| --- | --- |
| `packages/odoo-client` | Odoo API client: JSON-2 and JSON-RPC behind one interface |
| `packages/core` | Synchronisation engine. Knows neither PrestaShop nor HTTP, only the interfaces in `src/Contract` |
| `module/odooconnector` | PrestaShop module: storage, hooks, back office, console, cron |
| `docker` | Development environment and end-to-end tests |
| `docs` | GitHub Pages site |

## Before a pull request

```bash
composer test      # unit and contract tests
composer stan      # PHPStan, level 8
composer cs:fix    # code style
php bin/build.php
php bin/validate.php  # structure, headers and forbidden calls, as the PrestaShop validator checks them
docker/e2e.sh
```

## Rules

- Each piece of data has one master. Never write a field in both directions.
- Every write to Odoo must be safe to repeat: look for the record first.
- When in doubt about a tax or a product, throw a `FunctionalException` with a message a merchant understands.
- Field names change between Odoo versions: use `hasField()`, not version numbers.
- No personal data in logs. `Redactor` helps, it is not an excuse.

## Release

1. Update `$this->version` in `odooconnector.php` and `CHANGELOG.md`.
2. Build the zip, run `php bin/validate.php`, then submit the zip to the [PrestaShop validator](https://validator.prestashop.com/).
3. Push a `v1.x.y` tag: the release workflow builds the zip and attaches it.

`odoo-client` is mirrored to its own repository for Packagist when the `ODOO_CLIENT_REPOSITORY` variable and the `ODOO_CLIENT_TOKEN` secret are set.
