<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore;

/**
 * Merchant choices that drive the synchronisation.
 */
final class SyncSettings
{
    public const STOCK_FREE = 'free_qty';
    public const STOCK_ON_HAND = 'qty_available';

    /**
     * @param array<int, int>    $taxRules          shop tax rules group id => account.tax id
     * @param array<int, int>    $taxes             shop tax id => account.tax id, takes precedence (OSS rates...)
     * @param int|null           $zeroTaxId         account.tax for untaxed lines, null for no tax at all
     * @param array<int, int>    $carriers          shop carrier reference id => delivery product.product id
     * @param int|null           $discountProductId product.product used for negative discount lines
     * @param int|null           $wrappingProductId product.product used for gift wrapping
     * @param array<string, int> $intervals         channel => minutes
     */
    public function __construct(
        public readonly string $stockField = self::STOCK_FREE,
        public readonly bool $confirmOrders = true,
        public readonly bool $syncDescriptions = true,
        public readonly bool $newProductsActive = true,
        public readonly array $taxRules = [],
        public readonly array $taxes = [],
        public readonly ?int $zeroTaxId = null,
        public readonly array $carriers = [],
        public readonly ?int $discountProductId = null,
        public readonly ?int $wrappingProductId = null,
        public readonly array $intervals = [],
    ) {
        if (!in_array($stockField, [self::STOCK_FREE, self::STOCK_ON_HAND], true)) {
            throw new \InvalidArgumentException('Unknown stock field.');
        }
    }
}
