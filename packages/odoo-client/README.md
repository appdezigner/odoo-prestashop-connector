# Odoo client for PHP

One small client for Odoo's external API. It uses **JSON-2** on Odoo 19 and later and **JSON-RPC** on Odoo 16 to 18, with the same calls on both.

```bash
composer require appdezigner/odoo-client
```

```php
use AppDezigner\OdooClient\Client;
use AppDezigner\OdooClient\Credentials;

$odoo = new Client(new Credentials('https://mycompany.odoo.com', 'mycompany', 'bot@example.com', $apiKey));

$products = $odoo->searchRead(
    'product.product',
    [['sale_ok', '=', true]],
    ['default_code', 'name', 'lst_price'],
    limit: 50,
    context: ['lang' => 'fr_FR'],
);

$id = $odoo->create('res.partner', ['name' => 'Ada Lovelace']);
$odoo->write('res.partner', [$id], ['city' => 'London']);
$odoo->call('sale.order', 'action_confirm', [42]);
```

## Moving from XML-RPC or JSON-RPC to JSON-2

JSON-2 sends every argument by name. Always pass them that way in `call()` and your code runs on both APIs:

```php
$odoo->call('res.partner', 'name_search', null, ['name' => 'Ada', 'limit' => 5]);
```

## Errors

Every exception extends `OdooException`. `isRetryable()` tells whether the same call can succeed later.

| Exception | Meaning | Retryable |
| --- | --- | --- |
| `ConnectionException` | network, TLS, timeout | yes |
| `ServerException` | 5xx, unexpected answer | yes |
| `AuthenticationException` | wrong login or API key | yes, once fixed |
| `AccessException` | missing rights | no |
| `ValidationException` | Odoo refused the data | no |
| `NotFoundException` | unknown model, method or record | no |
| `ConfigurationException` | invalid settings, unsupported version | no |

## Good to know

- HTTPS only, certificates always checked.
- Any PSR-18 client can replace the built-in cURL one, and any PSR-3 logger can be passed. Only model and method names are logged.
- Field names differ between Odoo versions: `hasField('sale.order.line', 'tax_ids')` tells which one to use.

Part of the [Odoo PrestaShop Connector](https://github.com/appdezigner/odoo-prestashop-connector). MIT licence.
