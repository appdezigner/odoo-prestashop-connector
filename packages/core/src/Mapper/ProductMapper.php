<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Mapper;

use AppDezigner\ConnectorCore\Dto\ProductData;
use AppDezigner\ConnectorCore\Exception\FunctionalException;
use AppDezigner\ConnectorCore\OdooReference;
use AppDezigner\ConnectorCore\SyncSettings;

/**
 * product.product -> ProductData.
 */
final class ProductMapper
{
    public const FIELDS = [
        'product_tmpl_id', 'active', 'sale_ok', 'default_code', 'name', 'description_sale',
        'lst_price', 'currency_id', 'taxes_id', 'categ_id', 'barcode', 'weight',
    ];
    public const TRANSLATED_FIELDS = ['name', 'description_sale'];

    public function __construct(
        private readonly OdooReference $reference,
        private readonly SyncSettings $settings,
    ) {
    }

    /**
     * @param array<string, mixed>                $row          record read in the shop's default language
     * @param array<string, array<string, mixed>> $translations locale => translated fields
     */
    public function map(array $row, array $translations, ?int $categoryId, string $shopCurrency): ProductData
    {
        $currency = is_array($row['currency_id'] ?? null) ? (string) $row['currency_id'][1] : $shopCurrency;
        if ($currency !== $shopCurrency) {
            throw new FunctionalException(sprintf('The price is in %s in Odoo but the shop default currency is %s.', $currency, $shopCurrency));
        }

        $names = [];
        $descriptions = [];
        foreach ($translations as $locale => $fields) {
            $names[$locale] = trim((string) ($fields['name'] ?: $row['name']));
            $description = trim((string) ($fields['description_sale'] ?: ''));
            if ($this->settings->syncDescriptions && '' !== $description) {
                $descriptions[$locale] = $description;
            }
        }

        [$groups, $divisor] = $this->taxes(array_map(intval(...), (array) $row['taxes_id']));
        $weight = (float) ($row['weight'] ?? 0);
        $barcode = trim((string) ($row['barcode'] ?: ''));

        return new ProductData(
            reference: trim((string) $row['default_code']),
            names: $names,
            descriptions: $descriptions,
            price: round((float) $row['lst_price'] / $divisor, 6),
            taxRulesGroupIds: $groups,
            categoryId: $categoryId,
            barcode: '' === $barcode ? null : $barcode,
            weight: $weight > 0 ? $weight : null,
        );
    }

    /**
     * @param int[] $odooTaxIds
     *
     * @return array{list<int>, float} shop tax rules, and what to divide the Odoo price by to remove the tax
     */
    private function taxes(array $odooTaxIds): array
    {
        if ([] === $odooTaxIds || [$this->settings->zeroTaxId] === $odooTaxIds) {
            return [[], 1.0];
        }
        foreach ($odooTaxIds as $taxId) {
            $groups = array_keys($this->settings->taxRules, $taxId, true);
            if ([] === $groups) {
                continue;
            }
            $tax = $this->reference->tax($taxId);
            if ($tax['included'] && !$tax['percent']) {
                throw new FunctionalException(sprintf('Odoo tax "%s" is included in the price but is not a percentage.', $tax['name']));
            }

            return [$groups, $tax['included'] ? 1 + $tax['rate'] / 100 : 1.0];
        }

        throw new FunctionalException(sprintf(
            'No PrestaShop tax rule is mapped to the Odoo customer tax #%s.',
            implode(', #', $odooTaxIds),
        ));
    }
}
