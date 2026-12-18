<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Tests;

use AppDezigner\ConnectorCore\Dto\AddressData;
use AppDezigner\ConnectorCore\Dto\AppliedTax;
use AppDezigner\ConnectorCore\Dto\Charge;
use AppDezigner\ConnectorCore\Dto\CustomerData;
use AppDezigner\ConnectorCore\Dto\Discount;
use AppDezigner\ConnectorCore\Dto\Mapping;
use AppDezigner\ConnectorCore\Dto\OrderData;
use AppDezigner\ConnectorCore\Dto\OrderLine;
use AppDezigner\ConnectorCore\Engine;
use AppDezigner\ConnectorCore\Sync\Deadline;
use AppDezigner\ConnectorCore\Sync\SyncReport;
use AppDezigner\ConnectorCore\SyncSettings;
use AppDezigner\ConnectorCore\Tests\Fake\FakeErp;
use AppDezigner\ConnectorCore\Tests\Fake\FakeShop;
use AppDezigner\ConnectorCore\Tests\Fake\Memory;
use PHPUnit\Framework\TestCase;

abstract class EngineTestCase extends TestCase
{
    protected FakeErp $erp;
    protected FakeShop $shop;
    protected Memory $memory;
    protected SyncSettings $settings;

    protected function setUp(): void
    {
        $this->erp = new FakeErp();
        $this->shop = new FakeShop();
        $this->memory = new Memory();
        $this->settings = self::settings();

        foreach ([1 => 'fr_FR', 2 => 'en_US'] as $id => $code) {
            $this->erp->add('res.lang', $id, ['code' => $code, 'active' => true]);
        }
        $this->erp->add('res.country', 75, ['code' => 'FR']);
        $this->erp->add('product.pricelist', 1, ['currency_id.name' => 'EUR']);
        $this->erp->add('account.tax', 20, ['name' => '20%', 'amount' => 20.0, 'amount_type' => 'percent', 'price_include' => false]);
        $this->erp->add('account.tax', 5, ['name' => '5.5%', 'amount' => 5.5, 'amount_type' => 'percent', 'price_include' => false]);
        $this->erp->add('account.tax', 21, ['name' => '20% incl.', 'amount' => 20.0, 'amount_type' => 'percent', 'price_include' => true]);
        $this->erp->add('product.category', 1, ['name' => 'All', 'parent_id' => false]);
    }

    /**
     * @param array<string, mixed> $override
     */
    protected static function settings(array $override = []): SyncSettings
    {
        return new SyncSettings(...$override + [
            'taxRules' => [1 => 20, 2 => 5],
            'carriers' => [3 => 900],
            'discountProductId' => 901,
        ]);
    }

    protected function run_(string $channel, bool $full = false): SyncReport
    {
        // A new engine each time, as for two separate cron processes.
        return $this->engine()->runner()->run($channel, Deadline::none(), $full);
    }

    protected function engine(): Engine
    {
        return new Engine($this->erp, $this->shop, $this->memory, $this->memory, $this->memory, $this->memory, $this->memory, $this->memory, $this->settings, $this->memory);
    }

    /**
     * @param array<string, mixed> $override
     */
    protected function odooProduct(int $id, array $override = [], string $writeDate = '2026-01-01 10:00:00.5'): void
    {
        $this->erp->add('product.template', $id, ['write_date' => $writeDate]);
        $this->erp->add('product.product', $id + 5000, $override + [
            'product_tmpl_id' => [$id, 'x'], 'active' => true, 'sale_ok' => true, 'default_code' => 'REF' . $id,
            'name' => 'Produit ' . $id, 'name@en_US' => 'Product ' . $id, 'description_sale' => false,
            'lst_price' => 10.0, 'currency_id' => [1, 'EUR'], 'taxes_id' => [20], 'categ_id' => [1, 'All'],
            'barcode' => false, 'weight' => 0.0, 'write_date' => $writeDate,
            'is_storable' => true, 'free_qty' => 7.0, 'qty_available' => 9.0,
        ]);
    }

    /**
     * @param array<string, mixed> $override
     */
    protected function shopOrder(int $id = 1, array $override = []): void
    {
        $tax = new AppliedTax(1, [11], 20.0, 'FR 20%');
        $address = new AddressData(40, 'Ana', 'Petit', '', '', '1 rue A', '', '75001', 'Paris', 'FR', '', '0102030405');
        $values = $override + [
            'id' => $id,
            'reference' => 'ORDER' . $id,
            'currency' => 'EUR',
            'createdAt' => new \DateTimeImmutable('2026-06-01T10:00:00+02:00'),
            'customer' => new CustomerData(8, 'ana_petit@example.com', 'Ana', 'Petit', '', 'fr_FR', false),
            'invoiceAddress' => $address,
            'deliveryAddress' => $address,
            'lines' => [new OrderLine(50, 0, 'REF1', 'Produit 1', 2, 10.0, 12.0, $tax)],
            'carrierReferenceId' => 3,
            'shipping' => new Charge('Colissimo', 5.0, 6.0, $tax),
            'wrapping' => new Charge('Gift', 0.0, 0.0, $tax),
            'discounts' => [],
        ];
        $values += ['totalIncl' => $values['shipping']->amountIncl + array_sum(array_map(
            static fn (OrderLine $line): float => $line->unitPriceIncl * $line->quantity,
            $values['lines'],
        ))];
        $this->shop->orders[$id] = new OrderData(...$values);
        $this->memory->save(new Mapping('product', 50, 5001, 'product.product'));
        $this->memory->enqueue('order.export', ['id_order' => $id], 'order:' . $id);
    }

    protected static function discount(float $amount, bool $freeShipping = false): Discount
    {
        return new Discount('Voucher', $amount, $freeShipping);
    }
}
