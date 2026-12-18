<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Tests;

use AppDezigner\ConnectorCore\Dto\AddressData;
use AppDezigner\ConnectorCore\Dto\AppliedTax;
use AppDezigner\ConnectorCore\Dto\Charge;
use AppDezigner\ConnectorCore\Dto\CustomerData;
use AppDezigner\ConnectorCore\Dto\OrderLine;
use AppDezigner\OdooClient\Exception\ConnectionException;
use AppDezigner\OdooClient\Exception\ServerException;
use AppDezigner\OdooClient\Exception\ValidationException;

final class OrderSyncTest extends EngineTestCase
{
    public function testOrderBecomesAConfirmedSaleOrder(): void
    {
        $this->shopOrder();
        self::assertSame(1, $this->run_('orders')->updated);

        $order = $this->saleOrder();
        self::assertSame(['ORDER1', 'sale', '2026-06-01 08:00:00', 1], [$order['client_order_ref'], $order['state'], $order['date_order'], $order['pricelist_id']]);
        $lines = array_column($order['order_line'], 2);
        self::assertSame([5001, 2.0, 10.0, [[6, 0, [20]]]], [$lines[0]['product_id'], $lines[0]['product_uom_qty'], $lines[0]['price_unit'], $lines[0]['tax_ids']]);
        self::assertSame([900, 5.0], [$lines[1]['product_id'], $lines[1]['price_unit']]);

        $partner = $this->erp->records['res.partner'][$order['partner_id']];
        self::assertSame(['PS-8', 'Ana Petit', false, 'fr_FR'], [$partner['ref'], $partner['name'], $partner['is_company'], $partner['lang']]);
        $delivery = $this->erp->records['res.partner'][$order['partner_shipping_id']];
        self::assertSame(['delivery', $order['partner_id'], 75], [$delivery['type'], $delivery['parent_id'], $delivery['country_id']]);
        self::assertCount(3, $this->erp->records['res.partner']);
    }

    public function testQuotationMode(): void
    {
        $this->settings = self::settings(['confirmOrders' => false]);
        $this->shopOrder();
        $this->run_('orders');
        self::assertSame('draft', $this->saleOrder()['state']);
    }

    public function testReplayingTheJobThreeTimesCreatesNothingMore(): void
    {
        $this->shopOrder();
        for ($i = 0; $i < 3; ++$i) {
            $this->run_('orders');
            $this->memory->jobs[1]['status'] = 'pending';
        }
        self::assertCount(1, $this->erp->records['sale.order']);
        self::assertCount(3, $this->erp->records['res.partner']);
        self::assertFalse($this->memory->enqueue('order.export', ['id_order' => 1], 'order:1'));
    }

    /**
     * The process dies, or the answer is lost, right after each write in turn.
     */
    public function testInterruptionAfterAnyWriteNeverDuplicates(): void
    {
        for ($dieAt = 1; $dieAt <= 6; ++$dieAt) {
            $this->setUp();
            $this->shopOrder(1, ['totalIncl' => 29.99]);
            $writes = 0;
            $lost = false;
            $erp = $this->erp;
            $erp->before = static function (string $operation) use (&$writes, &$lost, $dieAt): void {
                if ($lost) {
                    $lost = false;

                    throw new ConnectionException('timeout');
                }
                if (in_array($operation, ['create', 'write', 'action_confirm'], true) && ++$writes === $dieAt) {
                    // The write goes through, but the next call finds the network down.
                    $lost = true;
                }
            };
            $this->run_('orders');
            $erp->before = null;
            $this->memory->mappings = ['product' => $this->memory->mappings['product']];
            $this->memory->time = $this->memory->time->modify('+5 hours');
            $this->memory->jobs[1]['status'] = 'pending';
            $this->run_('orders');

            self::assertSame('done', $this->memory->jobs[1]['status'], "step $dieAt");
            self::assertCount(1, $this->erp->records['sale.order'], "step $dieAt");
            self::assertCount(3, $this->erp->records['res.partner'], "step $dieAt");
            self::assertSame('sale', $this->saleOrder()['state'], "step $dieAt");
            self::assertSame(29.99, $this->saleOrder()['amount_total'], "step $dieAt");
            self::assertCount(3, $this->lines(), "step $dieAt");
        }
    }

    public function testRetryDelaysThenFailureAndEmail(): void
    {
        $this->shopOrder();
        $this->erp->before = static fn () => throw new ServerException('HTTP 502');
        foreach ([1, 5, 15, 60, 240] as $minutes) {
            $this->run_('orders');
            $job = $this->memory->jobs[1];
            self::assertSame('pending', $job['status']);
            self::assertEquals($this->memory->time->modify("+$minutes minutes"), $job['at']);
            self::assertSame(1, $this->countDueRuns());
            $this->memory->time = $job['at'];
        }
        self::assertSame([], $this->memory->notified);
        $this->run_('orders');
        self::assertSame('failed', $this->memory->jobs[1]['status']);
        self::assertSame(['order:1'], $this->memory->notified);
    }

    public function testUnreachableOdooLeavesOtherJobsUntouched(): void
    {
        $this->shopOrder(1);
        $this->shopOrder(2);
        $this->erp->before = static fn () => throw new ConnectionException('timeout');
        $this->run_('orders');
        self::assertSame([1, 0], [$this->memory->jobs[1]['job']->attempts, $this->memory->jobs[2]['job']->attempts]);
        self::assertSame('pending', $this->memory->jobs[2]['status']);
    }

    public function testUnmappedTaxFailsAtOnceWithoutTouchingOdoo(): void
    {
        $this->settings = self::settings(['taxRules' => []]);
        $this->shopOrder();
        $this->run_('orders');
        self::assertSame('failed', $this->memory->jobs[1]['status']);
        self::assertStringContainsString('FR 20%', (string) $this->memory->jobs[1]['error']);
        self::assertSame(0, $this->erp->count('create', 'sale.order') + $this->erp->count('create', 'res.partner'));
    }

    public function testRateMismatchIsRefusedUnlessTheRateIsMapped(): void
    {
        $german = new AppliedTax(1, [12], 19.0, 'DE 19%');
        $this->shopOrder(1, ['lines' => [new OrderLine(50, 0, 'REF1', 'P', 1, 10.0, 11.9, $german)]]);
        $this->run_('orders');
        self::assertStringContainsString('19%', (string) $this->memory->jobs[1]['error']);

        $this->erp->add('account.tax', 19, ['name' => 'DE OSS', 'amount' => 19.0, 'amount_type' => 'percent', 'price_include' => false]);
        $this->settings = self::settings(['taxes' => [12 => 19]]);
        $this->memory->jobs[1]['status'] = 'pending';
        $this->run_('orders');
        self::assertSame([[6, 0, [19]]], $this->lines()[0]['tax_ids']);
    }

    public function testUntaxedExportOrder(): void
    {
        $none = new AppliedTax(1, [], 0.0, 'none');
        $this->shopOrder(1, [
            'lines' => [new OrderLine(50, 0, 'REF1', 'P', 1, 10.0, 10.0, $none)],
            'shipping' => new Charge('Colissimo', 0.0, 0.0, $none),
        ]);
        $this->run_('orders');
        self::assertSame([[6, 0, []]], $this->lines()[0]['tax_ids']);
    }

    public function testDiscountIsSplitBetweenTaxes(): void
    {
        $standard = new AppliedTax(1, [11], 20.0, '20%');
        $reduced = new AppliedTax(2, [13], 5.5, '5.5%');
        $this->shopOrder(1, [
            'lines' => [
                new OrderLine(50, 0, 'REF1', 'A', 3, 10.0, 12.0, $standard),
                new OrderLine(50, 0, 'REF1', 'B', 1, 10.0, 10.55, $reduced),
            ],
            'discounts' => [self::discount(9.0, true)],
        ]);
        $this->run_('orders');
        $discounts = array_values(array_filter($this->lines(), static fn (array $line): bool => 901 === $line['product_id']));
        // 5.00 cancels the delivery, the remaining 4.00 follows the 30/10 product split.
        self::assertSame([-5.0, -3.0, -1.0], array_column($discounts, 'price_unit'));
        self::assertSame([[[6, 0, [20]]], [[6, 0, [20]]], [[6, 0, [5]]]], array_column($discounts, 'tax_ids'));
    }

    public function testTaxIncludedPricesAndOlderFieldNames(): void
    {
        $this->erp->fields['sale.order.line'] = [];
        $this->settings = self::settings(['taxRules' => [1 => 21]]);
        $this->shopOrder(1, ['discounts' => [self::discount(10.0)]]);
        $this->run_('orders');
        $lines = $this->lines();
        self::assertSame([12.0, 6.0, -12.0], array_column($lines, 'price_unit'));
        self::assertSame([[6, 0, [21]]], $lines[0]['tax_id']);
    }

    public function testRoundingGapIsAlignedOnItsOwnLine(): void
    {
        // 33.325 + 7.00 without tax: the shop taxes 40.325, Odoo taxes 33.33 + 7.00.
        $tax = new AppliedTax(1, [11], 20.0, '20%');
        $this->shopOrder(1, [
            'lines' => [new OrderLine(50, 0, 'REF1', 'Lamp', 1, 33.325, 39.99, $tax)],
            'shipping' => new Charge('Colissimo', 7.0, 8.4, $tax),
        ]);
        $this->erp->add('account.tax', 20, ['name' => '20%', 'amount' => 20.0, 'amount_type' => 'percent', 'price_include' => false]);
        $this->run_('orders');
        self::assertSame(['done', 'sale', 48.39], [$this->memory->jobs[1]['status'], $this->saleOrder()['state'], $this->saleOrder()['amount_total']]);
        $rounding = $this->lines()[2];
        self::assertSame([901, 'Arrondi', -0.01, [[6, 0, []]]], [$rounding['product_id'], $rounding['name'], $rounding['price_unit'], $rounding['tax_ids']]);
    }

    public function testWithoutDiscountProductTheGapIsOnlyReported(): void
    {
        $this->settings = self::settings(['discountProductId' => null]);
        $this->shopOrder(1, ['totalIncl' => 30.01]);
        $this->run_('orders');
        self::assertSame(['done', 30.0], [$this->memory->jobs[1]['status'], $this->saleOrder()['amount_total']]);
        self::assertCount(1, $this->memory->messages('warning'));
    }

    public function testLargeGapLeavesAQuotationUntilSomeoneFixesIt(): void
    {
        $this->shopOrder(1, ['totalIncl' => 31.0]);
        $this->run_('orders');
        self::assertSame(['failed', 'draft'], [$this->memory->jobs[1]['status'], $this->saleOrder()['state']]);
        self::assertStringContainsString('31.00', (string) $this->memory->jobs[1]['error']);
        self::assertCount(2, $this->lines());

        $id = (int) array_key_first($this->erp->records['sale.order']);
        $this->erp->records['sale.order'][$id]['amount_total'] = 31.0;
        $this->memory->jobs[1]['status'] = 'pending';
        $this->run_('orders');
        self::assertSame(['done', 'sale'], [$this->memory->jobs[1]['status'], $this->saleOrder()['state']]);
        self::assertCount(1, $this->erp->records['sale.order']);
    }

    public function testEcotaxWithItsOwnTaxIsRefused(): void
    {
        $tax = new AppliedTax(1, [11], 20.0, '20%');
        $this->shopOrder(1, ['lines' => [new OrderLine(50, 0, 'REF1', 'Lamp', 1, 11.0, 13.0, $tax)]]);
        $this->run_('orders');
        self::assertStringContainsString('ecotax', (string) $this->memory->jobs[1]['error']);
        self::assertSame(0, $this->erp->count('create', 'sale.order') + $this->erp->count('create', 'res.partner'));
    }

    public function testUnsyncedProductIsFoundByReferenceOrRefused(): void
    {
        $tax = new AppliedTax(1, [11], 20.0, '20%');
        $this->erp->add('product.product', 333, ['default_code' => 'COMBI', 'active' => true]);
        $this->shopOrder(1, ['lines' => [new OrderLine(50, 4, 'COMBI', 'P', 1, 10.0, 12.0, $tax)]]);
        $this->run_('orders');
        self::assertSame(333, $this->lines()[0]['product_id']);

        $this->shopOrder(2, ['lines' => [new OrderLine(51, 0, 'NOPE', 'Ghost', 1, 10.0, 12.0, $tax)]]);
        $this->run_('orders');
        self::assertStringContainsString('NOPE', (string) $this->memory->jobs[2]['error']);
    }

    public function testKnownEmailIsReusedButNotOverwritten(): void
    {
        // "_" must not act as a wildcard.
        $this->erp->add('res.partner', 1, ['email' => 'anaXpetit@example.com', 'type' => 'contact', 'parent_id' => false, 'name' => 'Other']);
        $this->erp->add('res.partner', 2, ['email' => 'Ana_Petit@Example.com', 'type' => 'contact', 'parent_id' => false, 'name' => 'Known', 'ref' => false, 'is_company' => false]);
        $this->shopOrder();
        $this->run_('orders');
        self::assertSame(2, $this->saleOrder()['partner_id']);
        self::assertSame(['Known', 'PS-8'], [$this->erp->records['res.partner'][2]['name'], $this->erp->records['res.partner'][2]['ref']]);
    }

    public function testGuestsSharingAnEmailShareThePartner(): void
    {
        $this->shopOrder(1, ['customer' => new CustomerData(8, 'g@example.com', 'G', 'One', '', 'fr_FR', true)]);
        $this->shopOrder(2, ['customer' => new CustomerData(9, 'g@example.com', 'G', 'Two', '', 'fr_FR', true)]);
        $this->run_('orders');
        self::assertSame(['done', 'done'], array_column($this->memory->jobs, 'status'));
        self::assertCount(1, array_unique(array_column($this->erp->records['sale.order'], 'partner_id')));
        self::assertSame('G One', $this->erp->records['res.partner'][$this->saleOrder()['partner_id']]['name']);
    }

    public function testInvalidVatDoesNotBlockTheOrder(): void
    {
        $company = new AddressData(41, 'Ana', 'Petit', 'ACME', 'FR00', '1 rue A', '', '75001', 'Paris', 'FR', '', '');
        $this->shopOrder(1, ['invoiceAddress' => $company]);
        $this->erp->before = static function (string $operation, string $model, array $values): void {
            if (isset($values['vat'])) {
                throw new ValidationException('The VAT number [FR00] does not seem to be valid.');
            }
        };
        $this->run_('orders');
        $partner = $this->erp->records['res.partner'][$this->saleOrder()['partner_id']];
        self::assertSame(['ACME', true], [$partner['name'], $partner['is_company']]);
        self::assertNotSame([], $this->memory->messages('warning'));
    }

    public function testMissedHookIsCaughtUp(): void
    {
        $this->shopOrder();
        $this->memory->jobs = [];
        $this->shop->missing = [1];
        $this->run_('orders');
        self::assertSame('done', $this->memory->jobs[1]['status']);
    }

    public function testInterruptedJobIsRecoveredAndSecondCronIsLockedOut(): void
    {
        $this->shopOrder();
        $this->memory->jobs[1]['status'] = 'running';
        $this->memory->locks['orders'] = true;
        self::assertTrue($this->run_('orders')->locked);
        self::assertSame('running', $this->memory->jobs[1]['status']);

        $this->memory->locks = [];
        $this->run_('orders');
        self::assertSame('done', $this->memory->jobs[1]['status']);
    }

    /**
     * @return array<string, mixed>
     */
    private function saleOrder(): array
    {
        return array_values($this->erp->records['sale.order'] ?? [])[0];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(): array
    {
        return array_column($this->saleOrder()['order_line'], 2);
    }

    /** A job waiting for its delay must not be taken early. */
    private function countDueRuns(): int
    {
        $attempts = $this->memory->jobs[1]['job']->attempts;
        $this->run_('orders');

        return $this->memory->jobs[1]['job']->attempts === $attempts ? 1 : 0;
    }
}
