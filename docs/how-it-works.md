---
title: How synchronisation works
---

# How synchronisation works

Each piece of data has one master: Odoo for the catalogue, prices, stock and shipments, PrestaShop for customers and orders. Nothing is written in both directions.

## Products

- Matched by reference the first time, then by a link table.
- The URL of a product is set at creation and never changed.
- A product archived or no longer sold in Odoo is hidden, not deleted.
- Merchant choices are kept: a product you hid stays hidden, extra categories stay.
- A product in error is tried again at each run, and logged once.
- A product deleted in PrestaShop comes back when it changes in Odoo. Archive it in Odoo instead.

## Stock

Odoo's quantity minus the units sold in the shop that Odoo does not know about yet, including unpaid orders. Services and consumables are sold without stock.

## Orders

1. When an order reaches a chosen status, a job is written in the shop's database. Odoo is not called.
2. The next cron run creates the customer, the addresses and the sales order. The shop reference is stored in *Customer Reference*.
3. If Odoo is down, the job is retried after 1, 5, 15, 60 and 240 minutes. After the sixth failure, the administrator gets an e-mail.
4. If something needs a decision (unmapped tax, unknown product), the job stops at once with a message and an e-mail. Fix the cause and click **Relaunch**.

### Amounts

The total in Odoo is always what the customer paid.

- PrestaShop and Odoo round at different steps. For example, a lamp at 39.99 with 20% tax costs 33.325 without it: Odoo rounds that to 33.33 before adding the tax. The cent left goes on a "Rounding" line, without tax, on the "Discount" product.
- A gap too large to be rounding means that something else is wrong. The order stays a quotation in Odoo and the job stops with a message. Correct the quotation, then click **Relaunch**.

An order missed by the hook is caught up by the next run. Orders placed before the installation are never sent.

## Customers

Looked up by *Reference* (`PS-<id>`), then by e-mail, before any creation. A contact that already existed in Odoo is linked but not modified by the first order. A guest never modifies an existing contact.

## Shipments

The order becomes "Shipped" when every delivery of the sales order is done. A tracking number added later is also transmitted.

## Limits of version 1.0

- Simple products only, no images: planned for v1.1.
- One shop per Odoo database: customer references would collide.
- Multistore: the default shop only.
- A cancellation in PrestaShop after the order was sent is not passed on to Odoo.
