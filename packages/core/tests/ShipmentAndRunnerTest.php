<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Tests;

use AppDezigner\ConnectorCore\Dto\Mapping;
use AppDezigner\ConnectorCore\Log\Redactor;
use AppDezigner\ConnectorCore\Mapper\Hasher;
use AppDezigner\ConnectorCore\Queue\RetryPolicy;
use AppDezigner\ConnectorCore\Sync\Cursor;
use AppDezigner\ConnectorCore\Sync\Deadline;
use AppDezigner\OdooClient\Exception\ConnectionException;

final class ShipmentAndRunnerTest extends EngineTestCase
{
    public function testShipmentIsAppliedOnceAndTrackingCanComeLater(): void
    {
        $this->memory->save(new Mapping('order', 1, 60, 'sale.order'));
        $this->picking(1, 60, 'done', false, '2026-01-01 10:00:00.2');
        self::assertSame(1, $this->run_('shipments')->updated);
        self::assertNull($this->shop->shipped[1]);

        $this->picking(1, 60, 'done', 'TRACK1', '2026-01-01 11:00:00.2');
        self::assertSame(1, $this->run_('shipments')->updated);
        self::assertSame('TRACK1', $this->shop->shipped[1]);
        self::assertSame(1, $this->run_('shipments', true)->unchanged);
    }

    public function testPartialDeliveryWaitsForTheRest(): void
    {
        $this->memory->save(new Mapping('order', 1, 60, 'sale.order'));
        $this->picking(1, 60, 'done', 'A', '2026-01-01 10:00:00.2');
        $this->picking(2, 60, 'assigned', false, '2026-01-01 10:00:00.2');
        $this->run_('shipments');
        self::assertSame([], $this->shop->shipped);

        $this->picking(2, 60, 'cancel', false, '2026-01-01 12:00:00.2');
        $this->run_('shipments');
        self::assertSame([1 => 'A'], $this->shop->shipped);
    }

    public function testOrdersNotFromTheShopAreIgnored(): void
    {
        $this->erp->fields['stock.picking'] = [];
        $this->picking(1, 61, 'done', 'A', '2026-01-01 10:00:00.2');
        self::assertTrue($this->run_('shipments')->isSuccess());
        self::assertSame([], $this->shop->shipped);
    }

    public function testOnlyDueChannelsRun(): void
    {
        $channels = fn (): array => array_map(static fn ($r) => $r->channel, $this->engine()->runner()->runDue(Deadline::none()));
        self::assertSame(['orders', 'categories', 'products', 'stock', 'shipments'], $channels());
        self::assertSame(['orders'], $channels());
        $this->memory->time = $this->memory->time->modify('+5 minutes');
        self::assertSame(['orders', 'stock'], $channels());
        $this->memory->time = $this->memory->time->modify('+10 minutes');
        self::assertSame(['orders', 'products', 'stock', 'shipments'], $channels());
    }

    public function testUnreachableOdooStopsTheWholeRun(): void
    {
        $this->erp->before = static fn () => throw new ConnectionException('timeout');
        $reports = $this->engine()->runner()->runDue(Deadline::none());
        self::assertSame('categories', $reports[array_key_last($reports)]->channel);
        self::assertSame([], $this->memory->locks);
    }

    public function testRetryPolicy(): void
    {
        self::assertSame([1, 5, 15, 60, 240, null], array_map(RetryPolicy::delayAfter(...), [1, 2, 3, 4, 5, 6]));
    }

    public function testCursor(): void
    {
        $cursor = Cursor::parse('2026-12-31 23:59:59|12');
        self::assertSame('2027-01-01 00:00:00', $cursor?->nextSecond());
        self::assertSame('2026-12-31 23:59:59|12', (string) $cursor);
        self::assertNull(Cursor::parse('garbage'));
        self::assertNull(Cursor::parse(null));
    }

    public function testHashIgnoresFloatNoiseAndKeyOrder(): void
    {
        self::assertSame(Hasher::hash(['a' => 12.0, 'b' => 'x']), Hasher::hash(['b' => 'x', 'a' => 12.0000000001]));
        self::assertNotSame(Hasher::hash(['a' => 12.0]), Hasher::hash(['a' => 12.01]));
        self::assertNotSame(Hasher::hash(['a' => [1, 2]]), Hasher::hash(['a' => [2, 1]]));
    }

    public function testRedactor(): void
    {
        $redactor = new Redactor('k3y', '');
        self::assertSame('key *** for *** refused', $redactor->text('key k3y for ana.petit+x@example.co.uk refused'));
        self::assertSame(
            ['email' => '***', 'nested' => ['street' => '***', 'id' => 3], 'note' => 'see ***'],
            $redactor->context(['email' => 'a@b.fr', 'nested' => ['street' => '1 rue A', 'id' => 3], 'note' => 'see a@b.fr']),
        );
    }

    private function picking(int $id, int $saleId, string $state, string|false $tracking, string $writeDate): void
    {
        $this->erp->add('stock.picking', $id, [
            'sale_id' => [$saleId, 'S'], 'state' => $state, 'carrier_tracking_ref' => $tracking,
            'write_date' => $writeDate, 'date_done' => $writeDate, 'picking_type_id.code' => 'outgoing',
        ]);
    }
}
