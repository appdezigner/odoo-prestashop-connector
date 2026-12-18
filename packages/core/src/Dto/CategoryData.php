<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Dto;

final class CategoryData
{
    /**
     * @param array<string, string> $names    locale => name
     * @param int|null              $parentId shop category id, null for the shop's root
     */
    public function __construct(
        public readonly array $names,
        public readonly ?int $parentId,
    ) {
    }
}
