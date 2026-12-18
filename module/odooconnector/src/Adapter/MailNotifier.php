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

use AppDezigner\ConnectorCore\Contract\AdminNotifier;
use AppDezigner\ConnectorCore\Dto\Job;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class MailNotifier implements AdminNotifier
{
    public function jobFailed(Job $job, string $error): void
    {
        $languageId = (int) \Configuration::get('PS_LANG_DEFAULT');
        $order = new \Order((int) ($job->payload['id_order'] ?? 0));
        $reference = \Validate::isLoadedObject($order) ? $order->reference : '#' . $job->id;
        $isFrench = 'fr' === \Language::getIsoById($languageId);

        \Mail::Send(
            $languageId,
            'odooconnector_job_failed',
            sprintf($isFrench ? 'Commande %s non transmise à Odoo' : 'Order %s could not be sent to Odoo', $reference),
            [
                '{order_reference}' => htmlspecialchars($reference),
                '{error}' => htmlspecialchars($error),
                '{error_text}' => $error,
            ],
            (string) \Configuration::get('PS_SHOP_EMAIL'),
            null,
            null,
            null,
            null,
            null,
            _PS_MODULE_DIR_ . 'odooconnector/mails/',
        );
    }
}
