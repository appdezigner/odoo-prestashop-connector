---
title: Configure the module
---

# Configure the module

Everything is in *Advanced Parameters > Odoo Connector*.

## Connection

| Field | Value |
| --- | --- |
| Odoo URL | Final `https://` address, without redirection |
| Database | On Odoo Online, the first part of the address |
| Login | The integration user |
| API key | Stored encrypted; leave empty to keep the current one |

**Test the connection** checks the server, the key and the rights on each model.

![Configuration screen](images/configuration.png)

## Options

| Option | Effect |
| --- | --- |
| Stock to publish | `free_qty` excludes reserved units, `qty_available` is what is on the shelf |
| Orders arrive as | Confirmed sales orders reserve stock. Quotations do not: until you confirm them, Odoo still counts those units as available |
| Update descriptions | Copies the *Sales Description*. An empty one never erases yours |
| Publish new products | When off, new products are created hidden |
| Frequency | Minimum delay between two runs of each flow |

## Mappings

**Tax rules.** One Odoo customer tax per PrestaShop tax rule. They are used both ways: for products coming from Odoo and for orders going there. If the Odoo tax is *included in price*, amounts are converted.

**Specific rates.** When one rule applies several rates, for example for OSS sales in Europe, map each PrestaShop tax separately. The connector compares rates and refuses an order whenever they differ.

**Carriers.** Each carrier becomes a line on the order. Renaming or editing a carrier does not break its mapping.

**Order statuses.** By default, accepted payments send the order and a validated delivery sets "Shipped".

## Scheduled task

```
*/5 * * * * php /path/to/shop/bin/console odooconnector:sync --env=prod
```

Run it as the web server user. The cron URL does the same within 45 seconds per call and continues at the next one.

## Commands

| Command | Effect |
| --- | --- |
| `odooconnector:test` | Connection test |
| `odooconnector:sync` | Whatever is due |
| `odooconnector:sync stock` | One flow, now: `orders`, `categories`, `products`, `stock`, `shipments` |
| `odooconnector:sync products --full` | Reads the whole catalogue again. Use it for the first import and after changing tax mappings |
