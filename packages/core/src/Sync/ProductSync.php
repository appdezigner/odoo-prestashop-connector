<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Contract\ShopGateway;
use AppDezigner\ConnectorCore\Contract\StateStore;
use AppDezigner\ConnectorCore\Dto\Mapping;
use AppDezigner\ConnectorCore\Exception\FunctionalException;
use AppDezigner\ConnectorCore\Mapper\Hasher;
use AppDezigner\ConnectorCore\Mapper\ProductMapper;
use AppDezigner\ConnectorCore\OdooReference;
use AppDezigner\ConnectorCore\SyncSettings;
use AppDezigner\OdooClient\Exception\OdooException;
use Psr\Log\LoggerInterface;

/**
 * Simple products, Odoo -> shop. Mappings point to product.product, the model used by stock and order lines.
 */
final class ProductSync
{
    private const MODEL = 'product.product';
    /** Hash of a product hidden because it was archived in Odoo: it is shown again when it comes back. */
    private const DISABLED = 'disabled';

    /**
     * Both models are watched: depending on the version, a change on one does not always touch the other.
     */
    private const CURSORS = [
        'products.cursor' => ['product.template', 'id'],
        'products.variant_cursor' => [self::MODEL, 'product_tmpl_id'],
    ];

    private bool $categoriesRefreshed = false;

    public function __construct(
        private readonly ErpGateway $erp,
        private readonly ShopGateway $shop,
        private readonly MappingRepository $mappings,
        private readonly StateStore $state,
        private readonly IncrementalReader $reader,
        private readonly ProductMapper $mapper,
        private readonly OdooReference $reference,
        private readonly CategorySync $categories,
        private readonly StockSync $stock,
        private readonly SyncSettings $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param bool $full read the whole Odoo catalogue again instead of the latest changes
     */
    public function run(SyncReport $report, Deadline $deadline, bool $full = false): void
    {
        $this->categoriesRefreshed = false;
        if ($full) {
            foreach (array_keys(self::CURSORS) as $key) {
                $this->reader->reset($key);
            }
        }

        $failed = new FailedItems($this->state, $this->logger, 'products.failed');
        /** @var array<int, true> $seen templates already handled during this run */
        $seen = [];
        $sync = function (array $templateIds) use (&$seen, $failed, $report): void {
            $todo = array_values(array_filter(array_unique($templateIds), static fn (int $id): bool => !isset($seen[$id])));
            foreach (array_chunk($todo, ErpGateway::PAGE_SIZE) as $chunk) {
                $this->syncTemplates($chunk, $failed, $report);
                $seen += array_fill_keys($chunk, true);
            }
            $failed->save();
        };

        $sync($failed->ids());
        foreach (self::CURSORS as $key => [$model, $field]) {
            $complete = $this->reader->read(
                $key,
                $model,
                [],
                [$field],
                static fn (array $rows) => $sync(array_map(
                    static fn (array $row): int => (int) (is_array($row[$field]) ? $row[$field][0] : $row[$field]),
                    $rows,
                )),
                $deadline,
                // Archived products matter too: they must disappear from the shop.
                ['active_test' => false],
            );
            if (!$complete) {
                $report->complete = false;

                return;
            }
        }
    }

    /**
     * @param list<int> $templateIds
     */
    private function syncTemplates(array $templateIds, FailedItems $failed, SyncReport $report): void
    {
        $locales = $this->shop->locales();
        $domain = [['product_tmpl_id', 'in', $templateIds]];
        $context = ['active_test' => false];

        $byTemplate = array_fill_keys($templateIds, []);
        foreach ($this->erp->searchReadAll(self::MODEL, $domain, ProductMapper::FIELDS, $context + $this->reference->langContext($locales[0])) as $row) {
            $byTemplate[(int) $row['product_tmpl_id'][0]][] = $row;
        }
        $translations = [];
        foreach (array_slice($locales, 1) as $locale) {
            foreach ($this->erp->searchReadAll(self::MODEL, $domain, ProductMapper::TRANSLATED_FIELDS, $context + $this->reference->langContext($locale)) as $row) {
                $translations[(int) $row['id']][$locale] = $row;
            }
        }

        $new = [];
        foreach ($byTemplate as $templateId => $variants) {
            $active = array_values(array_filter($variants, static fn (array $row): bool => (bool) $row['active']));
            if (count($active) > 1) {
                // Combinations are planned for v1.1.
                ++$report->skipped;
                $failed->remove($templateId);
                continue;
            }
            $hasFailed = false;
            foreach ($variants as $row) {
                $id = (int) $row['id'];
                try {
                    if (!$row['active'] || !$row['sale_ok']) {
                        $this->withdraw($id, $report);
                        continue;
                    }
                    $mapping = $this->publish($row, [$locales[0] => $row] + ($translations[$id] ?? []), $report);
                    if (null !== $mapping) {
                        $new[] = $mapping;
                    }
                } catch (OdooException $e) {
                    // Odoo itself is in trouble: stop here, the cursor has not moved.
                    throw $e;
                } catch (\Throwable $e) {
                    $hasFailed = true;
                    ++$report->failed;
                    $failed->add($templateId, $e, ['odoo_product_id' => $id, 'reference' => $row['default_code'] ?: null]);
                }
            }
            if (!$hasFailed) {
                $failed->remove($templateId);
            }
        }

        // A product that just appeared would otherwise stay at zero until the next stock run.
        if ([] !== $new) {
            $this->stock->syncMappings($new);
        }
    }

    /**
     * @param array<string, mixed>                $row
     * @param array<string, array<string, mixed>> $translations
     *
     * @return Mapping|null the mapping when it is new
     */
    private function publish(array $row, array $translations, SyncReport $report): ?Mapping
    {
        $odooId = (int) $row['id'];
        $reference = trim((string) ($row['default_code'] ?: ''));
        if ('' === $reference) {
            // Without a reference nothing protects from duplicates; this also skips Odoo's own service products.
            ++$report->skipped;
            $this->logger->debug('Product without internal reference ignored', ['odoo_product_id' => $odooId]);

            return null;
        }

        $mapping = $this->mappings->findByOdooId(MappingRepository::PRODUCT, $odooId);
        if (null !== $mapping && !$this->shop->productExists($mapping->shopId)) {
            $this->mappings->delete($mapping);
            $mapping = null;
        }

        $product = $this->mapper->map($row, $translations, $this->categoryFor($row), $this->shop->defaultCurrency());
        $hash = Hasher::hash($product);
        if (null !== $mapping && $mapping->hash === $hash) {
            ++$report->unchanged;

            return null;
        }

        $shopId = $mapping?->shopId;
        $wasDisabled = self::DISABLED === $mapping?->hash;
        if (null === $mapping) {
            $shopId = $this->shop->findProductByReference($reference);
            $other = null === $shopId ? null : $this->mappings->findByShopId(MappingRepository::PRODUCT, $shopId);
            if (self::DISABLED === $other?->hash) {
                // Archived in Odoo, then created again with the same reference.
                $this->mappings->delete($other);
                $wasDisabled = true;
            } elseif (null !== $other) {
                throw new FunctionalException(sprintf('Reference "%s" is used by two Odoo products (#%d and #%d).', $reference, $other->odooId, $odooId));
            }
        }

        $active = match (true) {
            null === $shopId => $this->settings->newProductsActive,
            $wasDisabled => true,
            default => null,
        };
        $isNew = null === $shopId;
        $shopId = $this->shop->saveProduct($shopId, $product->withActive($active));
        $saved = new Mapping(MappingRepository::PRODUCT, $shopId, $odooId, self::MODEL, $hash);
        $this->mappings->save($saved);
        $isNew ? ++$report->created : ++$report->updated;

        return null === $mapping ? $saved : null;
    }

    /** Archived or no longer sold: hide the product, keep its page and history. */
    private function withdraw(int $odooId, SyncReport $report): void
    {
        $mapping = $this->mappings->findByOdooId(MappingRepository::PRODUCT, $odooId);
        if (null === $mapping || self::DISABLED === $mapping->hash) {
            ++$report->skipped;

            return;
        }
        if ($this->shop->productExists($mapping->shopId)) {
            $this->shop->disableProduct($mapping->shopId);
        }
        $this->mappings->save($mapping->withHash(self::DISABLED));
        ++$report->updated;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function categoryFor(array $row): ?int
    {
        if (!is_array($row['categ_id'])) {
            return null;
        }
        $odooId = (int) $row['categ_id'][0];
        $mapping = $this->mappings->findByOdooId(MappingRepository::CATEGORY, $odooId);
        if (null === $mapping && !$this->categoriesRefreshed) {
            $this->categoriesRefreshed = true;
            $this->categories->run(new SyncReport('categories'));
            $mapping = $this->mappings->findByOdooId(MappingRepository::CATEGORY, $odooId);
        }

        return $mapping?->shopId;
    }
}
