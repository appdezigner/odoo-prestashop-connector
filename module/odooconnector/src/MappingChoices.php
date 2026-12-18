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

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Both sides of the mapping screen.
 */
final class MappingChoices
{
    /**
     * @return array<int, string> id_tax_rules_group => name
     */
    public function taxRules(): array
    {
        return self::column(\TaxRulesGroup::getTaxRulesGroups(true), 'id_tax_rules_group', 'name');
    }

    /**
     * @return array<int, string> id_tax => name
     */
    public function taxes(int $languageId): array
    {
        return self::column(\Tax::getTaxes($languageId, true), 'id_tax', 'name');
    }

    /**
     * @return array<int, string> id_reference => name; the reference survives carrier edits, the id does not
     */
    public function carriers(int $languageId): array
    {
        return self::column(
            \Carrier::getCarriers($languageId, false, false, false, null, \Carrier::ALL_CARRIERS),
            'id_reference',
            'name',
        );
    }

    /**
     * @return array<int, string> id_order_state => name
     */
    public function states(int $languageId): array
    {
        return self::column(\OrderState::getOrderStates($languageId), 'id_order_state', 'name');
    }

    /**
     * @return array<int, string> account.tax id => name
     */
    public function odooTaxes(Client $client): array
    {
        $rows = $client->searchRead('account.tax', [['type_tax_use', '=', 'sale']], ['name', 'amount', 'amount_type'], 500, 'sequence, id');
        foreach ($rows as &$row) {
            $row['name'] = 'percent' === $row['amount_type'] ? sprintf('%s (%s%%)', $row['name'], (float) $row['amount']) : $row['name'];
        }

        return self::column($rows, 'id', 'name');
    }

    /**
     * Delivery, discount and wrapping are service products in Odoo.
     *
     * @return array<int, string> product.product id => name
     */
    public function odooServices(Client $client): array
    {
        $rows = $client->searchRead('product.product', [['type', '=', 'service']], ['display_name'], 500, 'id');

        return self::column($rows, 'id', 'display_name');
    }

    /**
     * @param array<array-key, array<string, mixed>> $rows
     *
     * @return array<int, string>
     */
    private static function column(array $rows, string $id, string $label): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row[$id]] = (string) $row[$label];
        }

        return $result;
    }
}
