<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OdooConnector\Install;

use OdooConnector\Adapter\Database;
use OdooConnector\ModuleConfiguration;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class Installer
{
    private const HOOKS = ['actionValidateOrder', 'actionOrderStatusPostUpdate'];

    public function __construct(private readonly \Module $module)
    {
    }

    public function install(): bool
    {
        $this->runSql('install');
        (new ModuleConfiguration())->installDefaults();

        return (bool) $this->module->registerHook(self::HOOKS);
    }

    public function uninstall(): bool
    {
        $this->runSql('uninstall');
        (new ModuleConfiguration())->deleteAll();

        return true;
    }

    private function runSql(string $file): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sql/' . $file . '.sql');
        $sql = strtr($sql, ['PREFIX_' => _DB_PREFIX_, 'ENGINE_TYPE' => _MYSQL_ENGINE_]);
        $database = new Database();
        foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', $sql) ?: [])) as $statement) {
            $database->execute(rtrim($statement, ';'));
        }
    }
}
