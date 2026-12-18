---
title: Troubleshooting
---

# Troubleshooting

| Message | Cause and solution |
| --- | --- |
| No Odoo tax is mapped to "…" | Fill in *Mappings*, then relaunch the job |
| "…" was charged at 19% but the mapped Odoo tax is at 20% | The tax rule has several rates: use *Specific rates* |
| No PrestaShop tax rule is mapped to the Odoo customer tax #… | The tax of this Odoo product is not used in *Mappings* |
| No Odoo delivery product is mapped to the carrier "…" | New carrier: map it, then relaunch |
| Product "…" does not exist in Odoo | Create it in Odoo with the same reference, or run the product sync |
| The price is in USD in Odoo but the shop default currency is EUR | Prices are not converted: both must use the same currency |
| The total is … in the shop but … in Odoo. The order was left as a quotation | The gap is too large to be rounding. Compare the lines, correct the quotation in Odoo, then relaunch |
| The total differs in Odoo because of rounding | Choose a "Discount" product in *Mappings*: it carries the rounding line |
| Product "…" costs … with tax, not … | Usually an ecotax with another tax than its product. Use the same tax rule for both in PrestaShop |
| Odoo cannot be reached: SSL certificate problem | The server's certificate is expired, self-signed or incomplete. It cannot be ignored |
| Unexpected response from Odoo. The address redirects elsewhere | Enter the final address, often with or without `www` |
| The stored API key cannot be decrypted | The shop was moved with new secret keys: enter the API key again |
| already running in another process | Normal during a long import. The lock disappears with the process |

## Nothing happens

Look at *Activity*: "Never" in the last run column means that the scheduled task does not run. Start it by hand and read its output.
