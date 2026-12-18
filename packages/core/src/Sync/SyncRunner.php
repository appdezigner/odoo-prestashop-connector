<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

use AppDezigner\ConnectorCore\Contract\Clock;
use AppDezigner\ConnectorCore\Contract\JobQueue;
use AppDezigner\ConnectorCore\Contract\Lock;
use AppDezigner\ConnectorCore\Contract\ShopGateway;
use AppDezigner\ConnectorCore\Contract\StateStore;
use AppDezigner\ConnectorCore\Log\Redactor;
use AppDezigner\ConnectorCore\Queue\Worker;
use AppDezigner\ConnectorCore\SyncSettings;
use AppDezigner\OdooClient\Exception\AuthenticationException;
use AppDezigner\OdooClient\Exception\ConfigurationException;
use AppDezigner\OdooClient\Exception\ConnectionException;
use Psr\Log\LoggerInterface;

/**
 * Runs channels: on demand, or those whose interval has elapsed. One cron entry is enough.
 */
final class SyncRunner
{
    public const ORDERS = 'orders';
    public const CATEGORIES = 'categories';
    public const PRODUCTS = 'products';
    public const STOCK = 'stock';
    public const SHIPMENTS = 'shipments';

    /** In running order: orders first, so that the stock read afterwards already counts them. */
    public const CHANNELS = [self::ORDERS, self::CATEGORIES, self::PRODUCTS, self::STOCK, self::SHIPMENTS];

    /** Minutes. */
    public const DEFAULT_INTERVALS = [
        self::ORDERS => 0,
        self::CATEGORIES => 60,
        self::PRODUCTS => 15,
        self::STOCK => 5,
        self::SHIPMENTS => 15,
    ];

    /** Categories are also written by the product channel. */
    private const LOCKS = [self::CATEGORIES => 'catalog', self::PRODUCTS => 'catalog'];

    public function __construct(
        private readonly CategorySync $categories,
        private readonly ProductSync $products,
        private readonly StockSync $stock,
        private readonly ShipmentSync $shipments,
        private readonly Worker $worker,
        private readonly JobQueue $queue,
        private readonly ShopGateway $shop,
        private readonly StateStore $state,
        private readonly Lock $lock,
        private readonly Clock $clock,
        private readonly SyncSettings $settings,
        private readonly Redactor $redactor,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<SyncReport>
     */
    public function runDue(Deadline $deadline): array
    {
        $reports = [];
        foreach (self::CHANNELS as $channel) {
            if ($deadline->passed()) {
                break;
            }
            if (!$this->isDue($channel)) {
                continue;
            }
            $unreachable = false;
            $reports[] = $this->run($channel, $deadline, false, $unreachable);
            if ($unreachable) {
                // Every other channel would wait for the same timeout.
                break;
            }
        }

        return $reports;
    }

    /**
     * @param bool $unreachable set to true when Odoo cannot be used at all
     */
    public function run(string $channel, Deadline $deadline, bool $full = false, bool &$unreachable = false): SyncReport
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown channel "%s". Available: %s.', $channel, implode(', ', self::CHANNELS)));
        }
        $report = new SyncReport($channel);
        $lockName = self::LOCKS[$channel] ?? $channel;
        if (!$this->lock->acquire($lockName)) {
            $report->locked = true;

            return $report;
        }

        $startedAt = $this->clock->now();
        try {
            match ($channel) {
                self::ORDERS => $this->orders($report, $deadline),
                self::CATEGORIES => $this->categories->run($report),
                self::PRODUCTS => $this->products->run($report, $deadline, $full),
                self::STOCK => $this->stock->run($report, $deadline),
                self::SHIPMENTS => $this->shipments->run($report, $deadline, $full),
            };
            // An unfinished run stays due, so the next cron continues it at once.
            if ($report->complete) {
                $this->state->set($channel . '.last_run', (string) $startedAt->getTimestamp());
            }
        } catch (\Throwable $e) {
            $unreachable = $e instanceof ConnectionException || $e instanceof AuthenticationException || $e instanceof ConfigurationException;
            $report->error = $this->redactor->text($e->getMessage());
            $this->logger->error('Synchronisation stopped: ' . $e->getMessage(), ['sync' => $channel, 'exception' => $e::class]);
        } finally {
            $this->lock->release($lockName);
        }

        if ($report->isSuccess() && $report->created + $report->updated + $report->failed > 0) {
            $this->logger->info(ucfirst($channel) . ': ' . $report->summary(), ['sync' => $channel]);
        }

        return $report;
    }

    private function orders(SyncReport $report, Deadline $deadline): void
    {
        foreach ($this->shop->ordersMissingFromQueue() as $orderId) {
            $this->queue->enqueue(OrderSync::JOB_TYPE, ['id_order' => $orderId], OrderSync::idempotencyKey($orderId));
        }
        $this->worker->run($report, $deadline);
    }

    private function isDue(string $channel): bool
    {
        $minutes = $this->settings->intervals[$channel] ?? self::DEFAULT_INTERVALS[$channel];
        $lastRun = (int) $this->state->get($channel . '.last_run');

        // 30 seconds of slack: a cron firing every 5 minutes is never exactly on time.
        return $this->clock->now()->getTimestamp() >= $lastRun + $minutes * 60 - 30;
    }
}
