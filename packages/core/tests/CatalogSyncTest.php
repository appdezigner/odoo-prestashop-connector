<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Tests;

use AppDezigner\ConnectorCore\Dto\ProductData;
use AppDezigner\ConnectorCore\Sync\Deadline;
use AppDezigner\OdooClient\Exception\ServerException;

final class CatalogSyncTest extends EngineTestCase
{
    public function testCreatesProductWithCategoryTranslationsPriceAndStock(): void
    {
        $this->odooProduct(1, ['description_sale' => 'Texte', 'barcode' => '3760000000017', 'weight' => 1.5]);
        $report = $this->run_('products');

        self::assertSame([1, 0], [$report->created, $report->failed]);
        $id = array_key_first($this->shop->products);
        $product = $this->shop->products[$id];
        self::assertSame(['fr_FR' => 'Produit 1', 'en_US' => 'Product 1'], $product->names);
        self::assertSame('Texte', $product->descriptions['fr_FR']);
        self::assertSame([10.0, [1], '3760000000017', 1.5], [$product->price, $product->taxRulesGroupIds, $product->barcode, $product->weight]);
        self::assertSame('All', $this->shop->categories[$product->categoryId]->names['fr_FR']);
        self::assertSame(7, $this->shop->stock[$id]);
    }

    public function testUnchangedProductIsNeverRewritten(): void
    {
        $this->odooProduct(1);
        $this->run_('products');
        $writes = $this->shop->writes;

        $report = $this->run_('products', true);
        self::assertSame(1, $report->unchanged);
        self::assertSame($writes, $this->shop->writes);

        $this->odooProduct(1, ['lst_price' => 11.0], '2026-01-02 10:00:00.1');
        self::assertSame(1, $this->run_('products')->updated);
        self::assertSame(11.0, array_values($this->shop->products)[0]->price);
    }

    public function testExistingShopProductIsMatchedByReference(): void
    {
        $this->shop->products[77] = new ProductData('REF1', [], [], 1.0, [], null, null, null);
        $this->shop->active[77] = false;
        $this->odooProduct(1);
        $report = $this->run_('products', true);

        self::assertSame([0, 1], [$report->created, $report->updated]);
        self::assertSame([77], array_keys($this->shop->products));
        self::assertFalse($this->shop->active[77], 'The merchant hid this product: it stays hidden.');
    }

    public function testThousandProductsWrittenInTheSameSecond(): void
    {
        for ($i = 1; $i <= 1000; ++$i) {
            $this->odooProduct($i);
        }
        $report = $this->run_('products');
        self::assertSame([1000, 0, 0], [$report->created, $report->updated, $report->failed]);
        self::assertSame('2026-01-01 10:00:00|1000', $this->memory->state['products.cursor']);

        $this->erp->calls = [];
        $report = $this->run_('products');
        self::assertSame(0, $report->created + $report->unchanged);
        self::assertLessThan(10, count($this->erp->calls));
    }

    public function testRecentRecordsAreReadAgainSoThatLateCommitsAreNotMissed(): void
    {
        $this->odooProduct(1, [], '2026-06-01 11:59:30.0');
        $this->run_('products');
        self::assertSame('2026-06-01 11:55:00|0', $this->memory->state['products.cursor']);

        // Committed after our read, but dated before it.
        $this->odooProduct(2, [], '2026-06-01 11:59:10.0');
        $this->memory->time = $this->memory->time->modify('+15 minutes');
        self::assertSame(1, $this->run_('products')->created);
    }

    public function testArchivedProductIsHiddenThenShownAgain(): void
    {
        $this->odooProduct(1);
        $this->run_('products');
        $id = array_key_first($this->shop->products);

        $this->odooProduct(1, ['active' => false], '2026-01-02 10:00:00.0');
        $this->run_('products');
        self::assertFalse($this->shop->active[$id]);

        $this->odooProduct(1, [], '2026-01-03 10:00:00.0');
        $this->run_('products');
        self::assertTrue($this->shop->active[$id]);
        self::assertCount(1, $this->shop->products);
    }

    public function testUnmappedTaxFailsThenRecoversOnceMapped(): void
    {
        $this->odooProduct(1, ['taxes_id' => [99]]);
        self::assertSame(1, $this->run_('products')->failed);
        self::assertSame(1, $this->run_('products')->failed);
        self::assertSame([], $this->shop->products);
        self::assertCount(1, $this->memory->messages('error'), 'The same error is logged once.');

        $this->erp->add('account.tax', 99, ['name' => '20% bis', 'amount' => 20.0, 'amount_type' => 'percent', 'price_include' => false]);
        $this->settings = self::settings(['taxRules' => [1 => 99]]);
        self::assertSame(1, $this->run_('products')->created);
        self::assertArrayNotHasKey('products.failed', $this->memory->state);
    }

    public function testTaxIncludedPriceIsConverted(): void
    {
        $this->settings = self::settings(['taxRules' => [1 => 21]]);
        $this->odooProduct(1, ['taxes_id' => [21], 'lst_price' => 12.0]);
        $this->run_('products');
        self::assertSame(10.0, array_values($this->shop->products)[0]->price);
    }

    public function testMultiVariantAndUnreferencedProductsAreSkipped(): void
    {
        $this->odooProduct(1);
        $this->erp->add('product.product', 9999, $this->erp->records['product.product'][5001]);
        $this->odooProduct(2, ['default_code' => false]);
        $this->odooProduct(3, ['currency_id' => [2, 'USD']]);
        $report = $this->run_('products');
        self::assertSame([0, 2, 1], [$report->created, $report->skipped, $report->failed]);
    }

    public function testTwoOdooProductsWithTheSameReference(): void
    {
        $this->odooProduct(1);
        $this->odooProduct(2, ['default_code' => 'REF1']);
        $report = $this->run_('products');
        self::assertSame([1, 1], [$report->created, $report->failed]);
        self::assertCount(1, $this->shop->products);
    }

    public function testOdooFailureKeepsTheCursor(): void
    {
        $this->odooProduct(1);
        $this->erp->before = static function (string $operation, string $model): void {
            if ('product.product' === $model) {
                throw new ServerException('boom');
            }
        };
        self::assertSame('boom', $this->run_('products')->error);
        self::assertArrayNotHasKey('products.cursor', $this->memory->state);
        self::assertSame([], $this->memory->locks);

        $this->erp->before = null;
        self::assertSame(1, $this->run_('products')->created);
    }

    public function testDeadlineStopsAndTheNextRunContinues(): void
    {
        $this->odooProduct(1);
        $report = $this->engine()->runner()->run('products', Deadline::in(0));
        self::assertFalse($report->complete);
        self::assertArrayNotHasKey('products.last_run', $this->memory->state);
        self::assertSame(1, $this->run_('products')->created);
    }

    public function testCategoryTreeIsCreatedParentsFirst(): void
    {
        $this->erp->add('product.category', 2, ['name' => 'Child', 'parent_id' => [3, 'Parent']]);
        $this->erp->add('product.category', 3, ['name' => 'Parent', 'parent_id' => [1, 'All']]);
        $report = $this->run_('categories');
        self::assertSame(3, $report->created);
        $child = $this->memory->findByOdooId('category', 2);
        $parent = $this->memory->findByOdooId('category', 3);
        self::assertSame($parent?->shopId, $this->shop->categories[$child?->shopId]->parentId);
        self::assertSame(3, $this->run_('categories')->unchanged);
    }

    public function testStockSubtractsOrdersOdooDoesNotKnow(): void
    {
        $this->odooProduct(1);
        $this->run_('products');
        $id = array_key_first($this->shop->products);

        $this->shop->unexported = [$id => 3];
        $this->run_('stock');
        self::assertSame(4, $this->shop->stock[$id]);

        $this->shop->unexported = [$id => 30];
        $this->run_('stock');
        self::assertSame(0, $this->shop->stock[$id]);

        $this->shop->unexported = [];
        $this->settings = self::settings(['stockField' => 'qty_available']);
        $this->run_('stock');
        self::assertSame(9, $this->shop->stock[$id]);
    }

    public function testOneProductInErrorDoesNotFreezeTheOthers(): void
    {
        $this->odooProduct(1);
        $this->odooProduct(2);
        $this->run_('products');
        unset($this->erp->records['product.product'][5001]);
        $this->erp->records['product.product'][5002]['free_qty'] = 3.0;
        $this->run_('stock');
        $report = $this->run_('stock');
        self::assertSame(1, $report->failed);
        self::assertSame(3, array_values($this->shop->stock)[1]);
        self::assertCount(1, $this->memory->messages('error'));
    }

    public function testServicesAreSoldWithoutStock(): void
    {
        $this->erp->fields['product.product'] = [];
        $this->odooProduct(1, ['type' => 'service']);
        $this->odooProduct(2, ['type' => 'product']);
        $this->run_('products');
        self::assertCount(1, $this->shop->withoutStock);
        self::assertCount(1, $this->shop->stock);
    }
}
