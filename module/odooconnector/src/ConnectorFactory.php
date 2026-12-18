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

use AppDezigner\ConnectorCore\Contract\Clock;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Engine;
use AppDezigner\ConnectorCore\Log\Redactor;
use AppDezigner\ConnectorCore\OdooGateway;
use AppDezigner\ConnectorCore\Sync\Deadline;
use AppDezigner\ConnectorCore\Sync\OrderSync;
use AppDezigner\ConnectorCore\Sync\SyncReport;
use AppDezigner\ConnectorCore\SystemClock;
use AppDezigner\OdooClient\Client;
use AppDezigner\OdooClient\Exception\ConfigurationException;
use OdooConnector\Adapter\Database;
use OdooConnector\Adapter\DbJobQueue;
use OdooConnector\Adapter\DbLogger;
use OdooConnector\Adapter\DbMappingRepository;
use OdooConnector\Adapter\DbStateStore;
use OdooConnector\Adapter\MailNotifier;
use OdooConnector\Adapter\MySqlLock;
use OdooConnector\Adapter\OrderReader;
use OdooConnector\Adapter\PrestaShopGateway;
use OdooConnector\Adapter\ShopContext;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Builds the connector. Plain PHP on purpose: hooks, the cron URL, the console and the back office
 * run in four different PrestaShop containers, this works the same in all of them.
 */
final class ConnectorFactory
{
    private const LOG_RETENTION_DAYS = 30;

    private readonly Database $database;
    private readonly ModuleConfiguration $configuration;
    private readonly Clock $clock;

    public function __construct()
    {
        $this->database = new Database();
        $this->configuration = new ModuleConfiguration();
        $this->clock = new SystemClock();
    }

    public function configuration(): ModuleConfiguration
    {
        return $this->configuration;
    }

    public function jobs(): DbJobQueue
    {
        return new DbJobQueue($this->database, $this->clock);
    }

    public function mappings(): DbMappingRepository
    {
        return new DbMappingRepository($this->database, $this->clock);
    }

    public function state(): DbStateStore
    {
        return new DbStateStore($this->database);
    }

    public function logger(): DbLogger
    {
        return new DbLogger($this->database, $this->clock, $this->redactor(), $this->configuration->isDebug());
    }

    /**
     * @throws ConfigurationException
     */
    public function client(int $timeout = 60): Client
    {
        return new Client(
            $this->configuration->credentials(),
            new \AppDezigner\OdooClient\Http\CurlHttpClient($timeout),
            $this->logger(),
        );
    }

    public function connectionTester(): ConnectionTester
    {
        return new ConnectionTester($this->client(15));
    }

    /**
     * @throws ConfigurationException
     */
    public function engine(): Engine
    {
        $logger = $this->logger();
        $mappings = $this->mappings();
        $settings = $this->configuration->settings();

        return new Engine(
            new OdooGateway($this->client()),
            new PrestaShopGateway($this->database, $this->configuration, $mappings, new OrderReader($this->database)),
            $mappings,
            $this->jobs(),
            $this->state(),
            new MySqlLock($this->database),
            $this->clock,
            new MailNotifier(),
            $settings,
            $logger,
            $this->redactor(),
        );
    }

    /** Called by the order hooks. */
    public function queueOrder(int $orderId, int $stateId): void
    {
        if ($orderId > 0 && in_array($stateId, $this->configuration->exportStates(), true)
            && null === $this->mappings()->findByShopId(MappingRepository::ORDER, $orderId)
        ) {
            $this->jobs()->enqueue(OrderSync::JOB_TYPE, ['id_order' => $orderId], OrderSync::idempotencyKey($orderId));
        }
    }

    /**
     * Runs one channel, or every channel that is due.
     *
     * @return list<SyncReport>
     *
     * @throws ConfigurationException when the connection is not configured
     */
    public function run(Deadline $deadline, ?string $channel = null, bool $full = false): array
    {
        ShopContext::prepare();
        $runner = $this->engine()->runner();
        $reports = null === $channel ? $runner->runDue($deadline) : [$runner->run($channel, $deadline, $full)];
        $this->purgeLogs();

        return $reports;
    }

    private function purgeLogs(): void
    {
        $today = $this->clock->now()->format('Y-m-d');
        $state = $this->state();
        if ($today !== $state->get('logs.purged_on')) {
            $this->logger()->purge(self::LOG_RETENTION_DAYS);
            $state->set('logs.purged_on', $today);
        }
    }

    private function redactor(): Redactor
    {
        try {
            $credentials = $this->configuration->credentials();

            return new Redactor($credentials->apiKey, $credentials->login);
        } catch (ConfigurationException) {
            return new Redactor();
        }
    }
}
