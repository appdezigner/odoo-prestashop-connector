<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Dto;

final class CustomerData
{
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $company,
        public readonly string $locale,
        public readonly bool $isGuest,
    ) {
    }
}
