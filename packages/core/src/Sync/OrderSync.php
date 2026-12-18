<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Contract\ShopGateway;
use AppDezigner\ConnectorCore\Dto\Mapping;
use AppDezigner\ConnectorCore\Dto\OrderData;
use AppDezigner\ConnectorCore\Exception\FunctionalException;
use AppDezigner\ConnectorCore\Mapper\OrderMapper;
use AppDezigner\ConnectorCore\OdooReference;
use AppDezigner\ConnectorCore\SyncSettings;
use Psr\Log\LoggerInterface;

/**
 * Shop order -> sale.order. Can be interrupted at any point and run again without creating a duplicate.
 */
final class OrderSync
{
    public const JOB_TYPE = 'order.export';
    private const MODEL = 'sale.order';
    private const EDITABLE = ['draft', 'sent'];

    public function __construct(
        private readonly ErpGateway $erp,
        private readonly ShopGateway $shop,
        private readonly MappingRepository $mappings,
        private readonly PartnerSync $partners,
        private readonly OrderMapper $mapper,
        private readonly OdooReference $reference,
        private readonly SyncSettings $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function idempotencyKey(int $orderId): string
    {
        return 'order:' . $orderId;
    }

    public function export(int $orderId): void
    {
        $mapping = $this->mappings->findByShopId(MappingRepository::ORDER, $orderId);
        $odooId = $mapping?->odooId;
        if (null === $odooId) {
            $order = $this->shop->getOrder($orderId);
            // Before anything is written: an unmapped tax or product must not leave a partner behind.
            $lines = $this->mapper->lines($order);
            // Found when a previous attempt was cut between the creation and the mapping.
            $odooId = $this->find($order->reference) ?? $this->create($order, $lines);
            $this->alignTotal($odooId, $order, $lines);
            $this->mappings->save(new Mapping(MappingRepository::ORDER, $orderId, $odooId, self::MODEL));
        }
        if ($this->settings->confirmOrders) {
            $this->confirm($odooId);
        }
        $this->logger->info('Order sent to Odoo', ['order_id' => $orderId, 'odoo_order_id' => $odooId]);
    }

    private function find(string $reference): ?int
    {
        $rows = $this->erp->searchRead(self::MODEL, [['client_order_ref', '=', $reference]], ['id'], 1, 'id asc');

        return isset($rows[0]) ? (int) $rows[0]['id'] : null;
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private function create(OrderData $order, array $lines): int
    {
        $pricelistId = $this->reference->pricelistFor($order->currency);
        $partners = $this->partners->sync($order);

        return $this->erp->create(self::MODEL, [
            'partner_id' => $partners['partner'],
            'partner_invoice_id' => $partners['invoice'],
            'partner_shipping_id' => $partners['delivery'],
            'client_order_ref' => $order->reference,
            'date_order' => $order->createdAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'pricelist_id' => $pricelistId ?? false,
            'order_line' => array_map(static fn (array $line): array => [0, 0, $line], $lines),
        ]);
    }

    /**
     * The customer paid the shop's total: Odoo must ask for the same amount.
     *
     * Both round to the cent, but not at the same step. Odoo rounds each line before the tax, the shop rounds
     * each unit, each line or the whole order depending on its settings. No price precision can hide that, so
     * the few cents left are put on a line of their own, without tax. A larger gap is not rounding: the order
     * stays a quotation until someone looks at it.
     *
     * Safe to run again: once aligned, there is no gap left.
     *
     * @param list<array<string, mixed>> $lines
     */
    private function alignTotal(int $odooId, OrderData $order, array $lines): void
    {
        [$state, $total] = $this->read($odooId);
        $gap = round($order->totalIncl - $total, 2);
        if (!in_array($state, self::EDITABLE, true) || abs($gap) < 0.005) {
            return;
        }

        $context = ['order_id' => $order->id, 'odoo_order_id' => $odooId, 'gap' => sprintf('%+.2f', $gap)];
        // At most: one cent per line, plus half a cent (with tax) per unit when prices are rounded to 2 decimals.
        $tolerance = 0.01;
        foreach ($lines as $line) {
            $tolerance += 0.01 + 0.0061 * (float) $line['product_uom_qty'];
        }
        if (abs($gap) > $tolerance) {
            throw new FunctionalException(sprintf(
                'The total is %.2f in the shop but %.2f in Odoo. The order was left as a quotation: correct it in Odoo, then relaunch.',
                $order->totalIncl,
                $total,
            ));
        }

        $rounding = $this->mapper->roundingLine($order, $gap);
        if (null === $rounding) {
            $this->logger->warning('The total differs in Odoo because of rounding. Configure a "Discount" product to let the connector align it', $context);

            return;
        }
        $this->erp->write(self::MODEL, $odooId, ['order_line' => [[0, 0, $rounding]]]);
        [, $total] = $this->read($odooId);
        if (abs($order->totalIncl - $total) >= 0.005) {
            throw new FunctionalException(sprintf('The total is %.2f in the shop but %.2f in Odoo, even after a rounding line.', $order->totalIncl, $total));
        }
        $this->logger->info('Rounding line added so that both totals match', $context);
    }

    /**
     * @return array{string, float} state and total, tax included
     */
    private function read(int $odooId): array
    {
        $rows = $this->erp->searchRead(self::MODEL, [['id', '=', $odooId]], ['state', 'amount_total'], 1);

        return [(string) ($rows[0]['state'] ?? ''), (float) ($rows[0]['amount_total'] ?? 0)];
    }

    private function confirm(int $odooId): void
    {
        if (in_array($this->read($odooId)[0], self::EDITABLE, true)) {
            $this->erp->call(self::MODEL, 'action_confirm', [$odooId]);
        }
    }
}
