<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OdooConnector\Adapter;

use PrestaShop\PrestaShop\Adapter\LegacyContext;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Completes PrestaShop's context when no page is being served (console, cron URL).
 */
final class ShopContext
{
    public static function prepare(): void
    {
        $context = (new LegacyContext())->getContext();
        $shopId = (int) \Configuration::get('PS_SHOP_DEFAULT');
        \Shop::setContext(\Shop::CONTEXT_SHOP, $shopId);
        if (!$context->shop instanceof \Shop || !$context->shop->id) {
            $context->shop = new \Shop($shopId);
        }
        if (!$context->language instanceof \Language || !$context->language->id) {
            $context->language = new \Language((int) \Configuration::get('PS_LANG_DEFAULT'));
        }
        if (!$context->currency instanceof \Currency || !$context->currency->id) {
            $context->currency = new \Currency((int) \Configuration::get('PS_CURRENCY_DEFAULT'));
        }
        if (!$context->country instanceof \Country || !$context->country->id) {
            $context->country = new \Country((int) \Configuration::get('PS_COUNTRY_DEFAULT'));
        }
        if (!$context->link instanceof \Link) {
            $protocol = \Configuration::get('PS_SSL_ENABLED') ? 'https://' : 'http://';
            $context->link = new \Link($protocol, $protocol);
        }
        if (!$context->employee instanceof \Employee || !$context->employee->id) {
            // PrestaShop signs every stock movement with an employee, and fails without one.
            $employeeId = (new Database())->value(sprintf(
                'SELECT `id_employee` FROM `%semployee` WHERE `active` = 1 ORDER BY `id_profile` = %d DESC, `id_employee` LIMIT 1',
                _DB_PREFIX_,
                (int) _PS_ADMIN_PROFILE_,
            ));
            $context->employee = new \Employee((int) $employeeId);
        }
    }
}
