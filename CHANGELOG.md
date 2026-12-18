# Changelog

## 1.0.1

- Package metadata: website, documentation and support links. No functional change.

## 1.0.0

First version.

- Odoo → PrestaShop: categories, simple products, sale price, available stock.
- PrestaShop → Odoo: customers, addresses and orders, as quotations or confirmed sales orders.
- Odoo → PrestaShop: shipped status and tracking number.
- The order total in Odoo always matches the amount paid: rounding cents go on their own line, larger gaps stop the order.
- Back office: connection test, mappings, job queue with relaunch, log.
- Odoo 16 to 18 through JSON-RPC, Odoo 19 and 20 through JSON-2.
