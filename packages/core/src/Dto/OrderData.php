<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Dto;

final class OrderData
{
    /**
     * @param string         $reference          unique per order, stored as client_order_ref in Odoo
     * @param int            $carrierReferenceId stable carrier id, 0 when the order has no carrier
     * @param list<OrderLine> $lines
     * @param list<Discount>  $discounts
     */
    public function __construct(
        public readonly int $id,
        public readonly string $reference,
        public readonly string $currency,
        public readonly \DateTimeImmutable $createdAt,
        public readonly CustomerData $customer,
        public readonly AddressData $invoiceAddress,
        public readonly AddressData $deliveryAddress,
        public readonly array $lines,
        public readonly int $carrierReferenceId,
        public readonly Charge $shipping,
        public readonly Charge $wrapping,
        public readonly array $discounts,
        public readonly float $totalIncl,
    ) {
    }
}
