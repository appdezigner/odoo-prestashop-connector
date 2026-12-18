<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Contract\ShopGateway;
use AppDezigner\ConnectorCore\Contract\StateStore;
use AppDezigner\OdooClient\Exception\OdooException;
use Psr\Log\LoggerInterface;

/**
 * Validated deliveries, Odoo -> "shipped" status and tracking number in the shop.
 */
final class ShipmentSync
{
    private const MODEL = 'stock.picking';
    private const CURSOR = 'shipments.cursor';
    private const OUTGOING = [['picking_type_id.code', '=', 'outgoing'], ['sale_id', '!=', false]];

    public function __construct(
        private readonly ErpGateway $erp,
        private readonly ShopGateway $shop,
        private readonly MappingRepository $mappings,
        private readonly StateStore $state,
        private readonly IncrementalReader $reader,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function run(SyncReport $report, Deadline $deadline, bool $full = false): void
    {
        if ($full) {
            $this->reader->reset(self::CURSOR);
        }
        $failed = new FailedItems($this->state, $this->logger, 'shipments.failed');
        $this->syncSales($failed->ids(), $failed, $report);

        $report->complete = $this->reader->read(
            self::CURSOR,
            self::MODEL,
            // Cancelled ones count: cancelling the last backorder completes the shipment.
            [...self::OUTGOING, ['state', 'in', ['done', 'cancel']]],
            ['sale_id'],
            fn (array $rows) => $this->syncSales(array_map(static fn (array $row): int => (int) $row['sale_id'][0], $rows), $failed, $report),
            $deadline,
        );
    }

    /**
     * @param int[] $saleIds
     */
    private function syncSales(array $saleIds, FailedItems $failed, SyncReport $report): void
    {
        /** @var array<int, int> $orders sale.order id => shop order id */
        $orders = [];
        foreach (array_unique($saleIds) as $saleId) {
            $mapping = $this->mappings->findByOdooId(MappingRepository::ORDER, $saleId);
            if (null !== $mapping) {
                $orders[$saleId] = $mapping->shopId;
            } else {
                $failed->remove($saleId);
            }
        }
        if ([] === $orders) {
            $failed->save();

            return;
        }

        // The field comes with Odoo's "stock_delivery" app ("delivery" in Odoo 16).
        $hasTracking = $this->erp->hasField(self::MODEL, 'carrier_tracking_ref');
        $bySale = [];
        foreach ($this->erp->searchReadAll(
            self::MODEL,
            [...self::OUTGOING, ['sale_id', 'in', array_keys($orders)], ['state', '!=', 'cancel']],
            ['sale_id', 'state', 'date_done', ...($hasTracking ? ['carrier_tracking_ref'] : [])],
        ) as $row) {
            $bySale[(int) $row['sale_id'][0]][] = $row;
        }

        foreach ($bySale as $saleId => $pickings) {
            if ([] !== array_filter($pickings, static fn (array $row): bool => 'done' !== $row['state'])) {
                // Partial delivery: the order is shipped once everything has left.
                ++$report->skipped;
                $failed->remove($saleId);
                continue;
            }
            usort($pickings, static fn (array $a, array $b): int => [$a['date_done'], $a['id']] <=> [$b['date_done'], $b['id']]);
            $tracking = null;
            foreach ($pickings as $row) {
                $tracking = trim((string) (($row['carrier_tracking_ref'] ?? false) ?: '')) ?: $tracking;
            }
            try {
                if ($this->shop->applyShipment($orders[$saleId], $tracking)) {
                    ++$report->updated;
                    $this->logger->info('Order marked as shipped', ['order_id' => $orders[$saleId], 'tracking' => $tracking]);
                } else {
                    ++$report->unchanged;
                }
                $failed->remove($saleId);
            } catch (OdooException $e) {
                throw $e;
            } catch (\Throwable $e) {
                ++$report->failed;
                $failed->add($saleId, $e, ['order_id' => $orders[$saleId]]);
            }
        }
        $failed->save();
    }
}
