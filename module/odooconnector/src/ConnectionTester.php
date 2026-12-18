<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OdooConnector;

use AppDezigner\OdooClient\Client;
use AppDezigner\OdooClient\Exception\OdooException;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Checks, one by one, everything the synchronisation will need from Odoo.
 */
final class ConnectionTester
{
    private const MODELS = [
        'product.product' => 'Products',
        'product.category' => 'Product categories',
        'account.tax' => 'Taxes',
        'res.partner' => 'Contacts',
        'sale.order' => 'Sales orders',
        'stock.picking' => 'Deliveries',
    ];

    public function __construct(private readonly Client $client)
    {
    }

    /**
     * @return list<array{label: string, level: 'success'|'warning'|'danger', detail: string}>
     */
    public function run(): array
    {
        try {
            $version = $this->client->version();
        } catch (OdooException $e) {
            return [self::line('Server', 'danger', $e->getMessage())];
        }
        $checks = [self::line('Server', 'success', sprintf('Odoo %s (%s)', $version->raw, $version->supportsJson2() ? 'JSON-2' : 'JSON-RPC'))];

        try {
            $this->client->call('res.users', 'context_get');
        } catch (OdooException $e) {
            return [...$checks, self::line('Authentication', 'danger', $e->getMessage())];
        }
        $checks[] = self::line('Authentication', 'success', 'OK');

        foreach (self::MODELS as $model => $label) {
            try {
                $this->client->searchRead($model, [], ['id'], 1);
                $checks[] = self::line($label, 'success', 'OK');
            } catch (OdooException $e) {
                $checks[] = self::line($label, 'danger', $e->getMessage());
            }
        }

        try {
            $precision = $this->client->searchRead('decimal.precision', [['name', '=', 'Product Price']], ['digits'], 1);
            if ((int) ($precision[0]['digits'] ?? 2) < 4) {
                $checks[] = self::line('Price precision', 'warning', 'Odoo rounds prices to 2 decimals: order totals can differ by a few cents. Raise "Product Price" to 6 in Settings > Technical > Decimal Accuracy.');
            }
            if (!$this->client->hasField('stock.picking', 'carrier_tracking_ref')) {
                $checks[] = self::line('Tracking number', 'warning', 'Install the "Delivery Costs" app in Odoo to transmit tracking numbers.');
            }
        } catch (OdooException) {
            // Advice only.
        }

        return $checks;
    }

    /**
     * @param 'success'|'warning'|'danger' $level
     *
     * @return array{label: string, level: 'success'|'warning'|'danger', detail: string}
     */
    private static function line(string $label, string $level, string $detail): array
    {
        return ['label' => $label, 'level' => $level, 'detail' => $detail];
    }
}
