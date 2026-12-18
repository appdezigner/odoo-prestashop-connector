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

use AppDezigner\ConnectorCore\Contract\Lock;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * GET_LOCK belongs to the connection: the server frees it by itself if the process dies.
 */
final class MySqlLock implements Lock
{
    public function __construct(private readonly Database $database)
    {
    }

    public function acquire(string $name): bool
    {
        return '1' === $this->database->value(sprintf('SELECT GET_LOCK(%s, 0)', $this->name($name)));
    }

    public function release(string $name): void
    {
        $this->database->value(sprintf('SELECT RELEASE_LOCK(%s)', $this->name($name)));
    }

    /** Lock names are shared by the whole MySQL server, hence the shop's own prefix. */
    private function name(string $name): string
    {
        return $this->database->quote('odooconn_' . substr(hash('sha256', _DB_NAME_ . '/' . _DB_PREFIX_), 0, 16) . '_' . $name);
    }
}
