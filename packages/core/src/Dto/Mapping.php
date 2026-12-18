<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Dto;

final class Mapping
{
    public function __construct(
        public readonly string $entity,
        public readonly int $shopId,
        public readonly int $odooId,
        public readonly string $odooModel,
        public readonly string $hash = '',
    ) {
    }

    public function withHash(string $hash): self
    {
        return new self($this->entity, $this->shopId, $this->odooId, $this->odooModel, $hash);
    }
}
