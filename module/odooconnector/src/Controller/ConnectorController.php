<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OdooConnector\Controller;

use AppDezigner\ConnectorCore\Sync\Deadline;
use AppDezigner\ConnectorCore\Sync\SyncRunner;
use AppDezigner\OdooClient\Exception\OdooException;
use OdooConnector\ConnectorFactory;
use OdooConnector\Form\ConnectionType;
use OdooConnector\Form\MappingsType;
use OdooConnector\Form\OptionsType;
use OdooConnector\MappingChoices;
use PrestaShop\PrestaShop\Adapter\LegacyContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Back office. Extends Symfony's controller, not PrestaShop's: FrameworkBundleAdminController is deprecated
 * in PrestaShop 9 and its replacement does not exist in PrestaShop 8.
 * Every form carries a CSRF token, every action checks the employee's rights on the tab.
 */
final class ConnectorController extends AbstractController
{
    private const TAB = 'AdminOdooConnector';
    private const DOMAIN = 'Modules.Odooconnector.Admin';
    private const PER_PAGE = 50;
    private const WEB_BUDGET = 25;

    public function __construct(
        private readonly ConnectorFactory $factory,
        private readonly TranslatorInterface $messages,
        private readonly LegacyContext $legacyContext,
    ) {
    }

    public function configurationAction(Request $request): Response
    {
        $this->requireRight('read');

        return $this->configurationPage($request, []);
    }

    public function testAction(Request $request): Response
    {
        $this->requirePost($request, 'read');
        try {
            $checks = $this->factory->connectionTester()->run();
        } catch (OdooException $e) {
            $checks = [['label' => 'Configuration', 'level' => 'danger', 'detail' => $e->getMessage()]];
        }

        return $this->configurationPage($request, $checks);
    }

    public function mappingsAction(Request $request): Response
    {
        $this->requireRight('read');
        $configuration = $this->factory->configuration();
        $choices = new MappingChoices();
        $languageId = (int) $this->legacyContext->getContext()->language->id;

        try {
            $client = $this->factory->client(15);
            $odooTaxes = $choices->odooTaxes($client);
            $odooServices = $choices->odooServices($client);
        } catch (OdooException $e) {
            // Without Odoo's lists, saving the form would erase the mappings: do not show it.
            return $this->page('mappings', ['form' => null, 'error' => $e->getMessage()]);
        }

        $settings = $configuration->settings();
        $records = [
            'tax_rules' => $choices->taxRules(),
            'taxes' => $choices->taxes($languageId),
            'carriers' => $choices->carriers($languageId),
        ];
        $states = $choices->states($languageId);
        $known = static fn (?int $id, array $list): ?int => null !== $id && isset($list[$id]) ? $id : null;

        $data = [
            'zero_tax' => $known($settings->zeroTaxId, $odooTaxes),
            'discount_product' => $known($settings->discountProductId, $odooServices),
            'wrapping_product' => $known($settings->wrappingProductId, $odooServices),
            'export_states' => array_values(array_intersect($configuration->exportStates(), array_keys($states))),
            'shipped_state' => $known($configuration->shippedState(), $states),
        ];
        $saved = [
            'tax_rule_' => ['tax_rules', $settings->taxRules, $odooTaxes],
            'tax_' => ['taxes', $settings->taxes, $odooTaxes],
            'carrier_' => ['carriers', $settings->carriers, $odooServices],
        ];
        foreach ($saved as $prefix => [$type, $map, $list]) {
            foreach (array_keys($records[$type]) as $id) {
                $data[$prefix . $id] = $known($map[$id] ?? null, $list);
            }
        }

        $form = $this->createForm(MappingsType::class, $data, $records + [
            'states' => $states,
            'odoo_taxes' => $odooTaxes,
            'odoo_services' => $odooServices,
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->requireRight('update');
            $values = $form->getData();
            $read = static function (string $prefix, string $type) use ($values, $records): array {
                $map = [];
                foreach (array_keys($records[$type]) as $id) {
                    $map[$id] = (int) ($values[$prefix . $id] ?? 0);
                }

                return $map;
            };
            $configuration->saveMappings(
                $read('tax_rule_', 'tax_rules'),
                $read('tax_', 'taxes'),
                (int) $values['zero_tax'],
                $read('carrier_', 'carriers'),
                (int) $values['discount_product'],
                (int) $values['wrapping_product'],
                array_values(array_map('intval', $values['export_states'])),
                (int) $values['shipped_state'],
            );
            $this->addFlash('success', $this->text('Settings saved.'));

            return $this->redirectToRoute('odooconnector_mappings');
        }

        return $this->page('mappings', ['form' => $form->createView(), 'error' => null]);
    }

    public function activityAction(Request $request): Response
    {
        $this->requireRight('read');
        $status = (string) $request->query->get('status', '');
        $status = in_array($status, ['pending', 'running', 'done', 'failed'], true) ? $status : null;
        $page = max(1, (int) $request->query->get('page', '1'));
        $state = $this->factory->state();

        $channels = [];
        foreach (OptionsType::CHANNEL_LABELS as $channel => $label) {
            $lastRun = (int) $state->get($channel . '.last_run');
            $channels[] = ['name' => $channel, 'label' => $label, 'last_run' => $lastRun > 0 ? $lastRun : null];
        }
        $jobs = array_map(function (array $job): array {
            $job['order_url'] = $job['id_order'] > 0
                ? $this->legacyContext->getContext()->link->getAdminLink('AdminOrders', true, [], ['id_order' => $job['id_order'], 'vieworder' => 1])
                : null;

            return $job;
        }, $this->factory->jobs()->list($status, $page, self::PER_PAGE));

        return $this->page('activity', [
            'channels' => $channels,
            'jobs' => $jobs,
            'counts' => $this->factory->jobs()->counts(),
            'links' => $this->factory->mappings()->counts(),
            'status' => $status,
            'pageNumber' => $page,
            'hasNext' => count($jobs) === self::PER_PAGE,
        ]);
    }

    public function logsAction(Request $request): Response
    {
        $this->requireRight('read');
        $level = (string) $request->query->get('level', '');
        $level = in_array($level, ['error', 'warning', 'info', 'debug'], true) ? $level : null;
        $page = max(1, (int) $request->query->get('page', '1'));
        $logs = $this->factory->logger()->list($level, $page, self::PER_PAGE);

        return $this->page('logs', [
            'logs' => $logs,
            'level' => $level,
            'pageNumber' => $page,
            'hasNext' => count($logs) === self::PER_PAGE,
        ]);
    }

    public function runAction(Request $request): Response
    {
        $this->requirePost($request, 'update');
        $channel = (string) $request->request->get('channel', '');
        if (!in_array($channel, SyncRunner::CHANNELS, true)) {
            throw $this->createNotFoundException();
        }
        try {
            $report = $this->factory->run(Deadline::in(self::WEB_BUDGET), $channel)[0];
            $this->addFlash($report->isSuccess() ? 'success' : 'error', $this->text(OptionsType::CHANNEL_LABELS[$channel]) . ': ' . $report->summary());
        } catch (OdooException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('odooconnector_activity');
    }

    public function relaunchAction(Request $request): Response
    {
        $this->requirePost($request, 'update');
        $jobId = (int) $request->request->get('job', '0');
        $count = $this->factory->jobs()->relaunch($jobId > 0 ? $jobId : null);
        $this->addFlash('success', $this->text('Jobs put back in the queue: %count%. They will run at the next cron.', ['%count%' => $count]));

        return $this->redirectToRoute('odooconnector_activity');
    }

    public function regenerateTokenAction(Request $request): Response
    {
        $this->requirePost($request, 'update');
        $this->factory->configuration()->regenerateCronToken();
        $this->addFlash('success', $this->text('New cron URL generated: update your scheduled task.'));

        return $this->redirectToRoute('odooconnector_configuration');
    }

    /** After switching to another Odoo database, the old ids mean nothing. */
    public function resetAction(Request $request): Response
    {
        $this->requirePost($request, 'delete');
        $this->factory->mappings()->deleteAll();
        $this->factory->state()->deleteAll();
        $this->addFlash('success', $this->text('Links forgotten. The next synchronisation matches records again.'));

        return $this->redirectToRoute('odooconnector_configuration');
    }

    /**
     * @param list<array{label: string, level: string, detail: string}> $checks
     */
    private function configurationPage(Request $request, array $checks): Response
    {
        $configuration = $this->factory->configuration();
        $connection = $this->createForm(ConnectionType::class, [
            'url' => $configuration->url(),
            'database' => $configuration->database(),
            'login' => $configuration->login(),
        ], ['has_key' => $configuration->hasApiKey(), 'action' => $this->generateUrl('odooconnector_configuration')]);

        $settings = $configuration->settings();
        $optionsData = [
            'stock_field' => $settings->stockField,
            'confirm_orders' => $settings->confirmOrders,
            'descriptions' => $settings->syncDescriptions,
            'new_active' => $settings->newProductsActive,
            'debug' => $configuration->isDebug(),
        ];
        foreach ($configuration->intervals() as $channel => $minutes) {
            $optionsData['interval_' . $channel] = $minutes;
        }
        $options = $this->createForm(OptionsType::class, $optionsData, ['action' => $this->generateUrl('odooconnector_configuration')]);

        $connection->handleRequest($request);
        if ($connection->isSubmitted() && $connection->isValid()) {
            $this->requireRight('update');
            $values = $connection->getData();
            $previousDatabase = $configuration->database();
            try {
                $configuration->saveConnection(
                    (string) $values['url'],
                    (string) $values['database'],
                    (string) $values['login'],
                    (string) ($values['api_key'] ?? ''),
                );
                $this->addFlash('success', $this->text('Settings saved.'));
                if ('' !== $previousDatabase && $previousDatabase !== $configuration->database() && [] !== $this->factory->mappings()->counts()) {
                    $this->addFlash('warning', $this->text('The Odoo database changed: use "Forget the links" below unless it is a renamed copy of the same database.'));
                }

                return $this->redirectToRoute('odooconnector_configuration');
            } catch (OdooException $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        $options->handleRequest($request);
        if ($options->isSubmitted() && $options->isValid()) {
            $this->requireRight('update');
            $values = $options->getData();
            $intervals = [];
            foreach (SyncRunner::CHANNELS as $channel) {
                $intervals[$channel] = min(1440, max(0, (int) $values['interval_' . $channel]));
            }
            $configuration->saveOptions(
                (string) $values['stock_field'],
                (bool) $values['confirm_orders'],
                (bool) $values['descriptions'],
                (bool) $values['new_active'],
                (bool) $values['debug'],
                $intervals,
            );
            $this->addFlash('success', $this->text('Settings saved.'));

            return $this->redirectToRoute('odooconnector_configuration');
        }

        return $this->page('configuration', [
            'connection' => $connection->createView(),
            'options' => $options->createView(),
            'checks' => $checks,
            'cronUrl' => $this->legacyContext->getContext()->link->getModuleLink('odooconnector', 'cron', ['token' => $configuration->cronToken()]),
            'cronCommand' => '*/5 * * * * php ' . _PS_ROOT_DIR_ . '/bin/console odooconnector:sync --env=prod',
        ]);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function page(string $name, array $parameters): Response
    {
        return $this->render('@Modules/odooconnector/views/templates/admin/' . $name . '.html.twig', $parameters + [
            'layoutTitle' => $this->text('Odoo Connector'),
            'currentTab' => $name,
            'enableSidebar' => true,
        ]);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function text(string $message, array $parameters = []): string
    {
        return $this->messages->trans($message, $parameters, self::DOMAIN);
    }

    private function requireRight(string $right): void
    {
        if (!$this->isGranted($right, self::TAB)) {
            throw new AccessDeniedHttpException('You do not have the rights for this action.');
        }
    }

    private function requirePost(Request $request, string $right): void
    {
        $this->requireRight($right);
        if (!$this->isCsrfTokenValid('odooconnector', (string) $request->request->get('_csrf_token', ''))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}
