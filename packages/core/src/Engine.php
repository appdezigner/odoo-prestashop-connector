<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore;

use AppDezigner\ConnectorCore\Contract\AdminNotifier;
use AppDezigner\ConnectorCore\Contract\Clock;
use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\ConnectorCore\Contract\JobQueue;
use AppDezigner\ConnectorCore\Contract\Lock;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Contract\ShopGateway;
use AppDezigner\ConnectorCore\Contract\StateStore;
use AppDezigner\ConnectorCore\Log\Redactor;
use AppDezigner\ConnectorCore\Mapper\OrderMapper;
use AppDezigner\ConnectorCore\Mapper\PartnerMapper;
use AppDezigner\ConnectorCore\Mapper\ProductMapper;
use AppDezigner\ConnectorCore\Mapper\TaxResolver;
use AppDezigner\ConnectorCore\Queue\Worker;
use AppDezigner\ConnectorCore\Sync\CategorySync;
use AppDezigner\ConnectorCore\Sync\IncrementalReader;
use AppDezigner\ConnectorCore\Sync\OrderSync;
use AppDezigner\ConnectorCore\Sync\PartnerSync;
use AppDezigner\ConnectorCore\Sync\ProductSync;
use AppDezigner\ConnectorCore\Sync\ShipmentSync;
use AppDezigner\ConnectorCore\Sync\StockSync;
use AppDezigner\ConnectorCore\Sync\SyncRunner;
use Psr\Log\LoggerInterface;

/**
 * Assembles the engine from the contracts a shop module provides.
 */
final class Engine
{
    private readonly SyncRunner $runner;

    public function __construct(
        ErpGateway $erp,
        ShopGateway $shop,
        MappingRepository $mappings,
        JobQueue $queue,
        StateStore $state,
        Lock $lock,
        Clock $clock,
        AdminNotifier $notifier,
        SyncSettings $settings,
        LoggerInterface $logger,
        Redactor $redactor = new Redactor(),
    ) {
        $reference = new OdooReference($erp);
        $reader = new IncrementalReader($erp, $state, $clock);
        $taxes = new TaxResolver($reference, $settings);
        $categories = new CategorySync($erp, $shop, $mappings, $reference);
        $stock = new StockSync($erp, $shop, $mappings, $state, $settings, $logger);
        $products = new ProductSync(
            $erp,
            $shop,
            $mappings,
            $state,
            $reader,
            new ProductMapper($reference, $settings),
            $reference,
            $categories,
            $stock,
            $settings,
            $logger,
        );
        $orders = new OrderSync(
            $erp,
            $shop,
            $mappings,
            new PartnerSync($erp, $mappings, new PartnerMapper($reference), $logger),
            new OrderMapper($erp, $mappings, $taxes, $settings),
            $reference,
            $settings,
            $logger,
        );
        $worker = new Worker(
            $queue,
            [OrderSync::JOB_TYPE => static fn (array $payload) => $orders->export((int) $payload['id_order'])],
            $clock,
            $notifier,
            $redactor,
            $logger,
        );
        $this->runner = new SyncRunner(
            $categories,
            $products,
            $stock,
            new ShipmentSync($erp, $shop, $mappings, $state, $reader, $logger),
            $worker,
            $queue,
            $shop,
            $state,
            $lock,
            $clock,
            $settings,
            $redactor,
            $logger,
        );
    }

    public function runner(): SyncRunner
    {
        return $this->runner;
    }
}
