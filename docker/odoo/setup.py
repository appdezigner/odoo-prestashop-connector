"""Runs in `odoo shell`: creates the integration user, its API key and the reference data used by the tests.

Prints one line starting with CONNECTOR_SETUP= followed by JSON.
"""
import json

company = env.company
france = env.ref("base.fr")
company.country_id = france
if "account_fiscal_country_id" in company._fields:
    company.account_fiscal_country_id = france
eur = env.ref("base.EUR")
eur.active = True
if company.currency_id != eur:
    company.currency_id = eur
pricelists = env["product.pricelist"].with_context(active_test=False).search([])
pricelists.write({"currency_id": eur.id})

# Two decimals shift the totals of shops whose prices are round with tax included.
env["decimal.precision"].search([("name", "=", "Product Price")]).digits = 6

tax_group = env["account.tax.group"].search([("country_id", "=", france.id)], limit=1) or env["account.tax.group"].create(
    {"name": "VAT", "country_id": france.id}
)


def tax(name, amount):
    found = env["account.tax"].search([("name", "=", name), ("type_tax_use", "=", "sale")], limit=1)
    return found or env["account.tax"].create({
        "name": name, "amount": amount, "amount_type": "percent", "type_tax_use": "sale",
        "country_id": france.id, "tax_group_id": tax_group.id,
    })


def service(code, name):
    found = env["product.product"].search([("default_code", "=", code)], limit=1)
    return found or env["product.product"].create({
        "name": name, "type": "service", "list_price": 0.0, "taxes_id": [(5, 0, 0)],
        "invoice_policy": "order", "sale_ok": False, "default_code": code,
    })


login = "prestashop-integration"
user = env["res.users"].search([("login", "=", login)])
if not user:
    groups = [
        env.ref("base.group_user").id,
        env.ref("base.group_partner_manager").id,
        env.ref("sales_team.group_sale_salesman_all_leads").id,
        env.ref("stock.group_stock_user").id,
    ]
    field = "group_ids" if "group_ids" in env["res.users"]._fields else "groups_id"
    user = env["res.users"].with_context(no_reset_password=True).create(
        {"name": "PrestaShop Integration", "login": login, field: [(6, 0, groups)]}
    )

apikeys = env["res.users.apikeys"].with_user(user).sudo()
try:
    key = apikeys._generate("rpc", "PrestaShop connector", None)
except TypeError:  # no expiration date before Odoo 18
    key = apikeys._generate("rpc", "PrestaShop connector")

result = {
    "database": env.cr.dbname,
    "login": login,
    "api_key": key,
    "tax_20": tax("TVA 20% (connector)", 20.0).id,
    "tax_10": tax("TVA 10% (connector)", 10.0).id,
    "tax_5": tax("TVA 5.5% (connector)", 5.5).id,
    "delivery_product": service("SHIPPING", "Livraison").id,
    "discount_product": service("DISCOUNT", "Remise").id,
    "wrapping_product": service("WRAPPING", "Emballage cadeau").id,
}
env.cr.commit()
print("CONNECTOR_SETUP=" + json.dumps(result))
