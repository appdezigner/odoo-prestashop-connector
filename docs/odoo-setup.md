---
title: Prepare Odoo
---

# Prepare Odoo

## Apps

Install *Sales* and *Inventory*. Tracking numbers also need *Delivery Costs*.

## A dedicated user

Create a user named, for example, "PrestaShop Integration", with only:

- Sales: *User: All Documents*
- Inventory: *User*
- *Contact Creation* (extra rights)

Log in as this user, open its preferences, *Account Security*, *New API Key*. Copy the key: Odoo shows it once. Recent versions ask for an expiry date; note it, because orders wait in the queue once the key has expired.

## Products used by the connector

Create these as *services*:

- one per delivery method, or a single "Delivery" product;
- "Discount", which receives vouchers as negative lines, and rounding cents. Set its invoicing policy to *Ordered quantities*, or these lines would be missing from the invoices;
- "Gift wrapping", if the shop offers it.

## Price precision

Odoo rounds prices to 2 decimals by default, which increases the rounding line of shops whose round prices include tax. In developer mode, set *Settings > Technical > Decimal Accuracy > Product Price* to 6.

## Other currencies

An Odoo order takes its currency from a pricelist. If the shop sells in a currency other than the company's, create a pricelist in that currency.
