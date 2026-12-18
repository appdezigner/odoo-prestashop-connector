<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Dto;

/** Shipping or gift wrapping. */
final class Charge
{
    public function __construct(
        public readonly string $label,
        public readonly float $amountExcl,
        public readonly float $amountIncl,
        public readonly AppliedTax $tax,
    ) {
    }
}
