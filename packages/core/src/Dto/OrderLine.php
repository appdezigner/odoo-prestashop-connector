<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Dto;

final class OrderLine
{
    /**
     * @param int $combinationId 0 for a simple product
     */
    public function __construct(
        public readonly int $productId,
        public readonly int $combinationId,
        public readonly string $reference,
        public readonly string $name,
        public readonly float $quantity,
        public readonly float $unitPriceExcl,
        public readonly float $unitPriceIncl,
        public readonly AppliedTax $tax,
    ) {
    }
}
