<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Dto;

/** The tax the shop really charged on a line. */
final class AppliedTax
{
    /**
     * @param int       $rulesGroupId shop tax rules group, 0 when none
     * @param list<int> $taxIds       shop taxes behind the rate; empty when nothing was charged
     * @param float     $rate         percentage, e.g. 20.0
     * @param string    $label        shown in error messages
     */
    public function __construct(
        public readonly int $rulesGroupId,
        public readonly array $taxIds,
        public readonly float $rate,
        public readonly string $label,
    ) {
    }
}
