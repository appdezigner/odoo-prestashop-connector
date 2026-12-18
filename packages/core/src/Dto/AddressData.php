<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Dto;

final class AddressData
{
    public function __construct(
        public readonly int $id,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $company,
        public readonly string $vatNumber,
        public readonly string $street,
        public readonly string $street2,
        public readonly string $zip,
        public readonly string $city,
        public readonly string $countryIso,
        public readonly string $stateIso,
        public readonly string $phone,
    ) {
    }
}
