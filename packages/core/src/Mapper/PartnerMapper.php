<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Mapper;

use AppDezigner\ConnectorCore\Dto\AddressData;
use AppDezigner\ConnectorCore\Dto\CustomerData;
use AppDezigner\ConnectorCore\OdooReference;

/**
 * Customer and addresses -> res.partner values.
 */
final class PartnerMapper
{
    public function __construct(private readonly OdooReference $reference)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function customer(CustomerData $customer, AddressData $invoice): array
    {
        $company = '' !== $customer->company ? $customer->company : $invoice->company;
        $values = [
            'ref' => self::customerRef($customer->id),
            'name' => '' !== $company ? $company : self::fullName($customer->firstName, $customer->lastName),
            'is_company' => '' !== $company,
            'email' => $customer->email,
            'phone' => $invoice->phone,
        ];
        if ('' !== $company && '' !== $invoice->vatNumber) {
            $values['vat'] = $invoice->vatNumber;
        }
        if ($this->reference->hasLanguage($customer->locale)) {
            $values['lang'] = $customer->locale;
        }

        return $values;
    }

    /**
     * @param 'invoice'|'delivery' $type
     *
     * @return array<string, mixed>
     */
    public function address(AddressData $address, string $type, int $parentId): array
    {
        $name = self::fullName($address->firstName, $address->lastName);

        return [
            'parent_id' => $parentId,
            'type' => $type,
            'ref' => self::addressRef($address->id, $type),
            'name' => '' === $address->company ? $name : $address->company . ' - ' . $name,
            'street' => $address->street,
            'street2' => $address->street2,
            'zip' => $address->zip,
            'city' => $address->city,
            'country_id' => $this->reference->countryId($address->countryIso),
            'state_id' => $this->reference->stateId($address->countryIso, $address->stateIso) ?? false,
            'phone' => $address->phone,
        ];
    }

    public static function customerRef(int $customerId): string
    {
        return 'PS-' . $customerId;
    }

    public static function addressRef(int $addressId, string $type): string
    {
        return sprintf('PS-A%d-%s', $addressId, $type);
    }

    private static function fullName(string $first, string $last): string
    {
        return trim($first . ' ' . $last);
    }
}
