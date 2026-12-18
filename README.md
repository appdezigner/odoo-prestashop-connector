# Odoo PrestaShop Connector

Free, open source PrestaShop module that synchronises catalogue, stock, customers, orders and shipments with Odoo. Nothing to install in Odoo, so it also works with Odoo Online.

[![CI](https://github.com/appdezigner/odoo-prestashop-connector/actions/workflows/ci.yml/badge.svg)](https://github.com/appdezigner/odoo-prestashop-connector/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![PrestaShop 8.1 to 9.x](https://img.shields.io/badge/PrestaShop-8.1%20to%209.x-df0067)
![Odoo 16 to 20](https://img.shields.io/badge/Odoo-16%20to%2020-714b67)

## Features

| Flow | Direction | When |
| --- | --- | --- |
| Categories | Odoo → PrestaShop | every hour |
| Simple products, sale price, names and descriptions in every shop language | Odoo → PrestaShop | every 15 min, changes only |
| Available stock | Odoo → PrestaShop | every 5 min |
| Customers, invoice and delivery addresses | PrestaShop → Odoo | with the order |
| Paid orders, as quotations or confirmed sales orders | PrestaShop → Odoo | at the next cron run |
| "Shipped" status and tracking number | Odoo → PrestaShop | every 15 min |

- **No lost or duplicate order.** Checkout only writes a row in a queue. Jobs are retried after 1, 5, 15, 60 and 240 minutes, and every creation first looks for an existing record.
- **No wrong VAT.** An order whose tax is not mapped, or whose rate differs from the mapped Odoo tax, stops with a clear message.
- **Same total on both sides.** Rounding cents go on their own line. A larger gap leaves the order as a quotation and alerts you, instead of confirming a wrong amount.
- **No overselling between two runs.** Units sold in the shop that Odoo does not know about yet are subtracted from the stock Odoo reports.

### Compatibility

| Component | Versions | |
| --- | --- | --- |
| PrestaShop | 8.1, 8.2, 9.x | |
| Odoo | 16, 17, 18 | JSON-RPC |
| Odoo | 19, 20 | JSON-2 |
| PHP | 8.1 to 8.4 | |
| Odoo editions | Community, Enterprise, Online, Odoo.sh | |

The right API is chosen automatically. JSON-RPC is deprecated since Odoo 19; the connector already uses its replacement there.

## Installation

1. Download `odooconnector.zip` from the [latest release](https://github.com/appdezigner/odoo-prestashop-connector/releases/latest) and upload it in *Modules > Module Manager*.
2. In Odoo, create a dedicated user with the *Sales* (all documents), *Inventory* (user) and *Contact creation* rights, then generate an API key in its preferences, *Account Security* tab.
3. In *Advanced Parameters > Odoo Connector*, enter the URL, database, login and key, save, and click **Test the connection**.

Then fill in the **Mappings** tab, import the catalogue, and schedule the module:

```bash
php bin/console odooconnector:sync products --full --env=prod

# crontab: one entry is enough, each run only does what is due
*/5 * * * * php /var/www/html/bin/console odooconnector:sync --env=prod
```

No command line? Use the cron URL shown in the configuration page.

## Configuration

The [documentation](https://appdezigner.github.io/odoo-prestashop-connector/) covers every setting. The essentials:

- **Tax rules**: PrestaShop tax rule ↔ Odoo customer tax. Required.
- **Carriers**: PrestaShop carrier ↔ Odoo delivery product. Required for paid deliveries.
- **Discounts**: the Odoo product that carries vouchers, as negative lines, and rounding cents.
- **Statuses**: which PrestaShop statuses send the order, and which one is set when Odoo validates the delivery.

Countries, currencies and languages are matched automatically by ISO code.

![Mappings screen](docs/images/mappings.png)

## FAQ

**Does it work with Odoo Online?** Yes. The module only calls Odoo's external API. Check that your Odoo plan includes it.

**My shop already has a catalogue. Will products be duplicated?** No. Products are matched by reference (*Internal Reference* in Odoo) before anything is created. Products without a reference in Odoo are ignored.

**What about products with combinations?** They are planned for v1.1 and skipped for now. An order containing one is still sent if the combination's reference exists in Odoo.

**Is it fast?** Odoo is read in pages of 200 records and unchanged products are never rewritten. The end-to-end tests import 1,000 products on every run.

**Why is there a "Rounding" line on some orders?** PrestaShop and Odoo do not round at the same step, so the same order can differ by a cent. The connector puts that difference on its own line, so that the Odoo total is exactly what the customer paid. To keep it small, raise *Settings > Technical > Decimal Accuracy > Product Price* to 6.

## Contributing

`docker/dev.sh` starts PrestaShop and Odoo with the module installed and configured. See [CONTRIBUTING.md](CONTRIBUTING.md).

The Odoo client lives in [`packages/odoo-client`](packages/odoo-client) and can be used alone in any PHP project.

## Professional support & custom integrations

Invoices and payment reconciliation, B2B pricelists, multi-warehouse, multi-company, history import or business-specific mappings: these are available as custom work from the authors. See [appdezigner.com/ecommerce-connector/odoo-connector](https://www.appdezigner.com/ecommerce-connector/odoo-connector).
