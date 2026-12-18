<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Mapper;

use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Dto\Charge;
use AppDezigner\ConnectorCore\Dto\Discount;
use AppDezigner\ConnectorCore\Dto\OrderData;
use AppDezigner\ConnectorCore\Dto\OrderLine;
use AppDezigner\ConnectorCore\Exception\FunctionalException;
use AppDezigner\ConnectorCore\SyncSettings;

/**
 * OrderData -> sale.order lines.
 */
final class OrderMapper
{
    public function __construct(
        private readonly ErpGateway $erp,
        private readonly MappingRepository $mappings,
        private readonly TaxResolver $taxes,
        private readonly SyncSettings $settings,
    ) {
    }

    /**
     * @return list<array<string, mixed>> sale.order.line values
     */
    public function lines(OrderData $order): array
    {
        if ([] === $order->lines) {
            throw new FunctionalException('The order has no product.');
        }

        $lines = [];
        /** @var array<string, array{taxes: list<int>, rate: float, excl: float}> $buckets product total per tax */
        $buckets = [];
        foreach ($order->lines as $line) {
            $taxIds = $this->taxes->resolve($line->tax);
            $this->checkUnitPrice($line);
            $price = $this->taxes->price($taxIds, $line->unitPriceExcl, $line->unitPriceIncl);
            $lines[] = $this->line($this->productFor($line), $line->name, $line->quantity, $price, $taxIds);

            $key = implode(',', $taxIds);
            $buckets[$key] ??= ['taxes' => $taxIds, 'rate' => $line->tax->rate, 'excl' => 0.0];
            $buckets[$key]['excl'] += $line->unitPriceExcl * $line->quantity;
        }

        $shippingTaxes = [];
        $carrierProduct = $this->settings->carriers[$order->carrierReferenceId] ?? null;
        if ($order->shipping->amountExcl > 0) {
            if (null === $carrierProduct) {
                throw new FunctionalException(sprintf('No Odoo delivery product is mapped to the carrier "%s".', $order->shipping->label));
            }
            $shippingTaxes = $this->taxes->resolve($order->shipping->tax);
            $lines[] = $this->charge($carrierProduct, $order->shipping, $shippingTaxes);
        } elseif (null !== $carrierProduct) {
            // Free delivery still tells the warehouse which carrier was chosen.
            $lines[] = $this->line($carrierProduct, $order->shipping->label, 1, 0.0, []);
        }

        if ($order->wrapping->amountExcl > 0) {
            if (null === $this->settings->wrappingProductId) {
                throw new FunctionalException('The order has gift wrapping but no Odoo product is configured for it.');
            }
            $lines[] = $this->charge($this->settings->wrappingProductId, $order->wrapping, $this->taxes->resolve($order->wrapping->tax));
        }

        foreach ($order->discounts as $discount) {
            array_push($lines, ...$this->discount($discount, $buckets, $order->shipping, $shippingTaxes));
        }

        return $lines;
    }

    /**
     * A voucher applies to products in proportion to their value, so it is split between their taxes.
     * A free-shipping voucher first cancels the delivery line, at the delivery tax.
     *
     * @param array<string, array{taxes: list<int>, rate: float, excl: float}> $buckets
     * @param list<int>                                                        $shippingTaxes
     *
     * @return list<array<string, mixed>>
     */
    private function discount(Discount $discount, array $buckets, Charge $shipping, array $shippingTaxes): array
    {
        if ($discount->amountExcl <= 0) {
            return [];
        }
        $product = $this->settings->discountProductId;
        if (null === $product) {
            throw new FunctionalException('The order has a discount but no Odoo "Discount" product is configured.');
        }

        $remaining = $discount->amountExcl;
        $parts = [];
        if ($discount->freeShipping && $shipping->amountExcl > 0) {
            $part = min($remaining, $shipping->amountExcl);
            $parts[] = ['taxes' => $shippingTaxes, 'rate' => $shipping->tax->rate, 'excl' => $part];
            $remaining -= $part;
        }
        $base = array_sum(array_column($buckets, 'excl'));
        if ($remaining > 0.000001) {
            if ($base <= 0) {
                throw new FunctionalException(sprintf('The discount "%s" applies to products that are all free.', $discount->label));
            }
            foreach ($buckets as $bucket) {
                if ($bucket['excl'] > 0) {
                    $parts[] = ['excl' => $remaining * $bucket['excl'] / $base] + $bucket;
                }
            }
        }

        $lines = [];
        foreach ($parts as $part) {
            $price = $this->taxes->price($part['taxes'], $part['excl'], $part['excl'] * (1 + $part['rate'] / 100));
            $lines[] = $this->line($product, $discount->label, 1, -$price, $part['taxes']);
        }

        return $lines;
    }

    /**
     * @param list<int> $taxIds
     *
     * @return array<string, mixed>
     */
    private function charge(int $productId, Charge $charge, array $taxIds): array
    {
        return $this->line($productId, $charge->label, 1, $this->taxes->price($taxIds, $charge->amountExcl, $charge->amountIncl), $taxIds);
    }

    /**
     * @param list<int> $taxIds
     *
     * @return array<string, mixed>
     */
    private function line(int $productId, string $label, float $quantity, float $price, array $taxIds): array
    {
        // Renamed in Odoo 19.
        $taxField = $this->erp->hasField('sale.order.line', 'tax_ids') ? 'tax_ids' : 'tax_id';

        return [
            'product_id' => $productId,
            'name' => $label,
            'product_uom_qty' => $quantity,
            'price_unit' => $price,
            // Explicit, or an Odoo pricelist could apply its own discount on top.
            'discount' => 0.0,
            $taxField => [[6, 0, $taxIds]],
        ];
    }

    /**
     * Carries the cents left by the two ways of rounding. Null without a "Discount" product to put it on.
     *
     * @return array<string, mixed>|null
     */
    public function roundingLine(OrderData $order, float $amount): ?array
    {
        $product = $this->settings->discountProductId;
        $label = str_starts_with($order->customer->locale, 'fr') ? 'Arrondi' : 'Rounding';

        return null === $product ? null : $this->line($product, $label, 1, $amount, []);
    }

    /**
     * An ecotax with its own tax makes the line's real rate different from the rate of its tax rule.
     */
    private function checkUnitPrice(OrderLine $line): void
    {
        $expected = $line->unitPriceExcl * (1 + $line->tax->rate / 100);
        if (abs($line->unitPriceIncl - $expected) > 0.0121) {
            throw new FunctionalException(sprintf(
                'Product "%s" costs %.2f with tax, not %.2f as its %s%% tax implies. If it has an ecotax, give the ecotax the same tax rule as the product.',
                $line->name,
                $line->unitPriceIncl,
                $expected,
                round($line->tax->rate, 3),
            ));
        }
    }

    private function productFor(OrderLine $line): int
    {
        if (0 === $line->combinationId) {
            $mapping = $this->mappings->findByShopId(MappingRepository::PRODUCT, $line->productId);
            if (null !== $mapping) {
                return $mapping->odooId;
            }
        }

        // Combinations are not synchronised in v1.0, but their reference may well exist in Odoo.
        $rows = '' === $line->reference ? [] : $this->erp->searchRead(
            'product.product',
            [['default_code', '=', $line->reference]],
            ['id'],
            2,
        );
        if (1 !== count($rows)) {
            throw new FunctionalException(sprintf(
                [] === $rows ? 'Product "%s" (reference "%s") does not exist in Odoo.' : 'Product "%s": several Odoo products share the reference "%s".',
                $line->name,
                $line->reference,
            ));
        }

        return (int) $rows[0]['id'];
    }
}
