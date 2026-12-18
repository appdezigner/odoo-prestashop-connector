<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Dto;

/** A voucher, with positive amounts. */
final class Discount
{
    public function __construct(
        public readonly string $label,
        public readonly float $amountExcl,
        public readonly bool $freeShipping,
    ) {
    }
}
