<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Contract\ShopGateway;
use AppDezigner\ConnectorCore\Contract\StateStore;
use AppDezigner\ConnectorCore\Dto\Mapping;
use AppDezigner\ConnectorCore\Exception\FunctionalException;
use AppDezigner\ConnectorCore\SyncSettings;
use Psr\Log\LoggerInterface;

/**
 * Available quantities, Odoo -> shop. A stock move does not touch the product's write_date,
 * so every mapped product is read; only real differences are written.
 */
final class StockSync
{
    private const POSITION = 'stock.position';

    /** @var array<int, int> */
    private array $unexported = [];

    public function __construct(
        private readonly ErpGateway $erp,
        private readonly ShopGateway $shop,
        private readonly MappingRepository $mappings,
        private readonly StateStore $state,
        private readonly SyncSettings $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function run(SyncReport $report, Deadline $deadline): void
    {
        $position = (int) $this->state->get(self::POSITION);
        while (true) {
            if ($deadline->passed()) {
                $report->complete = false;

                return;
            }
            $page = $this->mappings->page(MappingRepository::PRODUCT, $position, ErpGateway::PAGE_SIZE);
            if ([] !== $page) {
                $this->syncMappings($page, $report);
                $position = $page[count($page) - 1]->shopId;
            }
            $isLast = count($page) < ErpGateway::PAGE_SIZE;
            $this->state->set(self::POSITION, $isLast ? null : (string) $position);
            if ($isLast) {
                return;
            }
        }
    }

    /**
     * @param list<Mapping> $mappings
     */
    public function syncMappings(array $mappings, ?SyncReport $report = null): void
    {
        $report ??= new SyncReport('stock');
        // Read before Odoo: an order exported in between is then subtracted twice for one run, never oversold.
        $this->unexported = $this->shop->unexportedQuantities();

        // "Storable" moved from a product type to a checkbox in Odoo 18.
        $storableField = $this->erp->hasField('product.product', 'is_storable') ? 'is_storable' : 'type';
        $field = $this->settings->stockField;
        $rows = [];
        foreach ($this->erp->searchRead(
            'product.product',
            [['id', 'in', array_map(static fn (Mapping $m): int => $m->odooId, $mappings)]],
            [$field, $storableField],
            ErpGateway::PAGE_SIZE,
            '',
            ['active_test' => false],
        ) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        $failed = new FailedItems($this->state, $this->logger, 'stock.failed');
        foreach ($mappings as $mapping) {
            try {
                $this->apply($mapping, $rows[$mapping->odooId] ?? null, $storableField, $report);
                $failed->remove($mapping->odooId);
            } catch (\Throwable $e) {
                // One product the shop refuses must not freeze the stock of all the others.
                ++$report->failed;
                $failed->add($mapping->odooId, $e, ['product_id' => $mapping->shopId, 'odoo_product_id' => $mapping->odooId]);
            }
        }
        $failed->save();
    }

    /**
     * @param array<string, mixed>|null $row
     */
    private function apply(Mapping $mapping, ?array $row, string $storableField, SyncReport $report): void
    {
        if (!$this->shop->productExists($mapping->shopId)) {
            ++$report->skipped;

            return;
        }
        if (null === $row) {
            throw new FunctionalException(sprintf('Product #%d no longer exists in Odoo.', $mapping->odooId));
        }
        if (true !== $row[$storableField] && 'product' !== $row[$storableField]) {
            $this->shop->sellWithoutStock($mapping->shopId);
            ++$report->skipped;

            return;
        }
        // The epsilon absorbs float noise such as 2.9999999996.
        $quantity = (int) floor((float) $row[$this->settings->stockField] + 0.00001) - ($this->unexported[$mapping->shopId] ?? 0);
        $this->shop->setStock($mapping->shopId, max(0, $quantity)) ? ++$report->updated : ++$report->unchanged;
    }
}
