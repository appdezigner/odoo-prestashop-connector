<?php
/**
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

use OdooConnector\ConnectorFactory;
use OdooConnector\Controller\CronHandler;

class OdooConnectorCronModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $ajax = true;

    public function postProcess(): void
    {
        [$status, $body] = (new CronHandler(new ConnectorFactory()))->handle((string) Tools::getValue('token'));
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** Stock and orders keep flowing while the shop is under maintenance. */
    protected function displayMaintenancePage(): void
    {
    }

    protected function displayRestrictedCountryPage(): void
    {
    }
}
