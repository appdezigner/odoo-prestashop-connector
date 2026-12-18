<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';

use OdooConnector\ConnectorFactory;
use OdooConnector\Install\Installer;

class OdooConnector extends Module
{
    public function __construct()
    {
        $this->name = 'odooconnector';
        $this->tab = 'administration';
        $this->version = '1.0.1';
        $this->author = 'AppDezigner';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '8.1.0', 'max' => '9.99.99'];
        $this->tabs = [
            [
                'class_name' => 'AdminOdooConnector',
                'route_name' => 'odooconnector_configuration',
                'parent_class_name' => 'AdminAdvancedParameters',
                'name' => 'Odoo Connector',
                'visible' => true,
            ],
        ];

        parent::__construct();

        $this->displayName = $this->trans('Odoo Connector', [], 'Modules.Odooconnector.Admin');
        $this->description = $this->trans('Synchronises catalogue, stock, customers, orders and shipments with Odoo 16 to 20. Nothing to install in Odoo.', [], 'Modules.Odooconnector.Admin');
        $this->confirmUninstall = $this->trans('The links between PrestaShop and Odoo records and the job queue will be deleted. Continue?', [], 'Modules.Odooconnector.Admin');
    }

    public function isUsingNewTranslationSystem(): bool
    {
        return true;
    }

    public function install(): bool
    {
        return parent::install() && (new Installer($this))->install();
    }

    public function uninstall(): bool
    {
        return (new Installer($this))->uninstall() && parent::uninstall();
    }

    public function getContent(): void
    {
        Tools::redirectAdmin($this->context->link->getAdminLink('AdminOdooConnector', true, ['route' => 'odooconnector_configuration']));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookActionValidateOrder(array $params): void
    {
        $order = $params['order'] ?? null;
        $state = $params['orderStatus'] ?? null;
        if ($order instanceof Order && $state instanceof OrderState) {
            $this->queueOrder((int) $order->id, (int) $state->id);
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookActionOrderStatusPostUpdate(array $params): void
    {
        $state = $params['newOrderStatus'] ?? null;
        if ($state instanceof OrderState) {
            $this->queueOrder((int) ($params['id_order'] ?? 0), (int) $state->id);
        }
    }

    /**
     * Only writes a row: Odoo is never called during checkout, and a failure here never breaks an order.
     * An order missed for any reason is caught up by the next cron run.
     */
    private function queueOrder(int $orderId, int $stateId): void
    {
        try {
            (new ConnectorFactory())->queueOrder($orderId, $stateId);
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Odoo Connector: ' . $e->getMessage(), 3, null, 'Order', $orderId);
        }
    }
}
