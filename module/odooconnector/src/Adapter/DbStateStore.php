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

use AppDezigner\ConnectorCore\Contract\StateStore;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class DbStateStore implements StateStore
{
    private const TABLE = _DB_PREFIX_ . 'odooconn_state';

    public function __construct(private readonly Database $database)
    {
    }

    public function get(string $key): ?string
    {
        return $this->database->value(sprintf('SELECT `value` FROM `%s` WHERE `key` = %s', self::TABLE, $this->database->quote($key)));
    }

    public function set(string $key, ?string $value): void
    {
        $this->database->execute(null === $value
            ? sprintf('DELETE FROM `%s` WHERE `key` = %s', self::TABLE, $this->database->quote($key))
            : sprintf('REPLACE INTO `%s` (`key`, `value`) VALUES (%s, %s)', self::TABLE, $this->database->quote($key), $this->database->quote($value)));
    }

    public function deleteAll(): void
    {
        $this->database->execute('DELETE FROM `' . self::TABLE . '`');
    }
}
