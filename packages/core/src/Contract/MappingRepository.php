<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Contract;

use AppDezigner\ConnectorCore\Dto\Mapping;

/**
 * Shop id <-> Odoo id. Both (entity, shop id) and (entity, Odoo id) are unique.
 */
interface MappingRepository
{
    public const CATEGORY = 'category';
    public const PRODUCT = 'product';
    public const CUSTOMER = 'customer';
    public const ADDRESS_INVOICE = 'address_invoice';
    public const ADDRESS_DELIVERY = 'address_delivery';
    public const ORDER = 'order';

    public function findByShopId(string $entity, int $shopId): ?Mapping;

    public function findByOdooId(string $entity, int $odooId): ?Mapping;

    /**
     * @return list<Mapping> ordered by shop id
     */
    public function page(string $entity, int $afterShopId, int $limit): array;

    /** Inserts the mapping, or updates the one of the same shop id. */
    public function save(Mapping $mapping): void;

    public function delete(Mapping $mapping): void;
}
