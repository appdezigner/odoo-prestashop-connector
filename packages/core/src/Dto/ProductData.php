<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Dto;

final class ProductData
{
    /**
     * @param array<string, string> $names             locale => name
     * @param array<string, string> $descriptions      locale => plain text; only the non-empty ones
     * @param float                 $price             tax excluded
     * @param list<int>             $taxRulesGroupIds  shop tax rules that fit; empty means "no tax"
     * @param int|null              $categoryId        shop category id, null for the shop's root
     * @param bool|null             $active            null leaves the current visibility untouched
     */
    public function __construct(
        public readonly string $reference,
        public readonly array $names,
        public readonly array $descriptions,
        public readonly float $price,
        public readonly array $taxRulesGroupIds,
        public readonly ?int $categoryId,
        public readonly ?string $barcode,
        public readonly ?float $weight,
        public readonly ?bool $active = null,
    ) {
    }

    public function withActive(?bool $active): self
    {
        return new self(
            $this->reference,
            $this->names,
            $this->descriptions,
            $this->price,
            $this->taxRulesGroupIds,
            $this->categoryId,
            $this->barcode,
            $this->weight,
            $active,
        );
    }
}
