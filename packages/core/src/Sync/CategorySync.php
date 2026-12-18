<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Contract\ShopGateway;
use AppDezigner\ConnectorCore\Dto\CategoryData;
use AppDezigner\ConnectorCore\Dto\Mapping;
use AppDezigner\ConnectorCore\Mapper\Hasher;
use AppDezigner\ConnectorCore\OdooReference;

/**
 * product.category -> shop categories. The tree is small: it is read in full, and the hash avoids rewrites.
 */
final class CategorySync
{
    private const MODEL = 'product.category';

    public function __construct(
        private readonly ErpGateway $erp,
        private readonly ShopGateway $shop,
        private readonly MappingRepository $mappings,
        private readonly OdooReference $reference,
    ) {
    }

    public function run(SyncReport $report): void
    {
        $locales = $this->shop->locales();
        $parents = [];
        $names = [];
        foreach ($locales as $index => $locale) {
            foreach ($this->erp->searchReadAll(self::MODEL, [], ['name', 'parent_id'], $this->reference->langContext($locale)) as $row) {
                $id = (int) $row['id'];
                if (0 === $index) {
                    $parents[$id] = is_array($row['parent_id']) ? (int) $row['parent_id'][0] : null;
                }
                $names[$id][$locale] = trim((string) $row['name']);
            }
        }

        // Parents first, whatever the order of the ids.
        $shopIds = [];
        $pending = $parents;
        while ([] !== $pending) {
            $progress = false;
            foreach ($pending as $id => $parent) {
                if (null !== $parent && isset($pending[$parent])) {
                    continue;
                }
                $shopIds[$id] = $this->sync($id, new CategoryData($names[$id], null === $parent ? null : ($shopIds[$parent] ?? null)), $report);
                unset($pending[$id]);
                $progress = true;
            }
            if (!$progress) {
                throw new \LogicException('The Odoo category tree contains a loop.');
            }
        }
    }

    private function sync(int $odooId, CategoryData $category, SyncReport $report): int
    {
        $hash = Hasher::hash($category);
        $mapping = $this->mappings->findByOdooId(MappingRepository::CATEGORY, $odooId);
        if (null !== $mapping && !$this->shop->categoryExists($mapping->shopId)) {
            $this->mappings->delete($mapping);
            $mapping = null;
        }
        if (null !== $mapping && $mapping->hash === $hash) {
            ++$report->unchanged;

            return $mapping->shopId;
        }

        $shopId = $this->shop->saveCategory($mapping?->shopId, $category);
        $this->mappings->save(new Mapping(MappingRepository::CATEGORY, $shopId, $odooId, self::MODEL, $hash));
        null === $mapping ? ++$report->created : ++$report->updated;

        return $shopId;
    }
}
