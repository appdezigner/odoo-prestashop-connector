<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Tests\Fake;

use AppDezigner\ConnectorCore\Contract\ShopGateway;
use AppDezigner\ConnectorCore\Dto\CategoryData;
use AppDezigner\ConnectorCore\Dto\OrderData;
use AppDezigner\ConnectorCore\Dto\ProductData;

final class FakeShop implements ShopGateway
{
    /** @var non-empty-list<string> */
    public array $locales = ['fr_FR', 'en_US'];
    /** @var array<int, CategoryData> */
    public array $categories = [];
    /** @var array<int, ProductData> */
    public array $products = [];
    /** @var array<int, bool> */
    public array $active = [];
    /** @var array<int, int> */
    public array $stock = [];
    /** @var array<int, int> */
    public array $unexported = [];
    /** @var array<int, OrderData> */
    public array $orders = [];
    /** @var list<int> */
    public array $missing = [];
    /** @var array<int, string|null> */
    public array $shipped = [];
    /** @var list<int> */
    public array $withoutStock = [];
    public int $writes = 0;
    private int $nextId = 10;

    public function locales(): array
    {
        return $this->locales;
    }

    public function defaultCurrency(): string
    {
        return 'EUR';
    }

    public function categoryExists(int $categoryId): bool
    {
        return isset($this->categories[$categoryId]);
    }

    public function saveCategory(?int $categoryId, CategoryData $category): int
    {
        ++$this->writes;
        $categoryId ??= ++$this->nextId;
        $this->categories[$categoryId] = $category;

        return $categoryId;
    }

    public function productExists(int $productId): bool
    {
        return isset($this->products[$productId]);
    }

    public function findProductByReference(string $reference): ?int
    {
        foreach ($this->products as $id => $product) {
            if ($product->reference === $reference) {
                return $id;
            }
        }

        return null;
    }

    public function saveProduct(?int $productId, ProductData $product): int
    {
        ++$this->writes;
        $productId ??= ++$this->nextId;
        $this->products[$productId] = $product;
        $this->active[$productId] = $product->active ?? $this->active[$productId] ?? true;

        return $productId;
    }

    public function disableProduct(int $productId): void
    {
        ++$this->writes;
        $this->active[$productId] = false;
    }

    public function setStock(int $productId, int $quantity): bool
    {
        if (($this->stock[$productId] ?? null) === $quantity) {
            return false;
        }
        $this->stock[$productId] = $quantity;

        return true;
    }

    public function sellWithoutStock(int $productId): void
    {
        $this->withoutStock[] = $productId;
    }

    public function unexportedQuantities(): array
    {
        return $this->unexported;
    }

    public function getOrder(int $orderId): OrderData
    {
        return $this->orders[$orderId];
    }

    public function ordersMissingFromQueue(): array
    {
        return $this->missing;
    }

    public function applyShipment(int $orderId, ?string $trackingNumber): bool
    {
        if (array_key_exists($orderId, $this->shipped) && $this->shipped[$orderId] === $trackingNumber) {
            return false;
        }
        $this->shipped[$orderId] = $trackingNumber;

        return true;
    }
}
