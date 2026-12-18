<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Contract;

use AppDezigner\ConnectorCore\Dto\CategoryData;
use AppDezigner\ConnectorCore\Dto\OrderData;
use AppDezigner\ConnectorCore\Dto\ProductData;

/**
 * Everything the engine needs from the shop. Locales use the Odoo form: fr_FR, en_US.
 */
interface ShopGateway
{
    /**
     * @return non-empty-list<string> active locales, default language first
     */
    public function locales(): array;

    /** ISO code of the currency catalogue prices are expressed in. */
    public function defaultCurrency(): string;

    public function categoryExists(int $categoryId): bool;

    /**
     * @return int id of the created or updated category
     */
    public function saveCategory(?int $categoryId, CategoryData $category): int;

    public function productExists(int $productId): bool;

    /**
     * @throws \AppDezigner\ConnectorCore\Exception\FunctionalException when several products share the reference
     */
    public function findProductByReference(string $reference): ?int;

    /**
     * @return int id of the created or updated product
     */
    public function saveProduct(?int $productId, ProductData $product): int;

    public function disableProduct(int $productId): void;

    /**
     * @return bool whether the quantity changed
     */
    public function setStock(int $productId, int $quantity): bool;

    /** For services and consumables, which Odoo does not count. */
    public function sellWithoutStock(int $productId): void;

    /**
     * Quantities already sold by the shop that the ERP does not know about yet.
     *
     * @return array<int, int> product id => quantity
     */
    public function unexportedQuantities(): array;

    public function getOrder(int $orderId): OrderData;

    /**
     * Orders that reached an export status but have neither a job nor a mapping (missed hook).
     *
     * @return list<int>
     */
    public function ordersMissingFromQueue(): array;

    /**
     * Sets the tracking number and the "shipped" status. Safe to call again.
     *
     * @return bool whether something changed
     */
    public function applyShipment(int $orderId, ?string $trackingNumber): bool;
}
