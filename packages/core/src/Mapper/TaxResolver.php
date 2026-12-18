<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Mapper;

use AppDezigner\ConnectorCore\Dto\AppliedTax;
use AppDezigner\ConnectorCore\Exception\FunctionalException;
use AppDezigner\ConnectorCore\OdooReference;
use AppDezigner\ConnectorCore\SyncSettings;

/**
 * Finds the Odoo tax of an order line. Any doubt is an error: a blocked order is better than a wrong VAT.
 */
final class TaxResolver
{
    private const TOLERANCE = 0.01;

    public function __construct(
        private readonly OdooReference $reference,
        private readonly SyncSettings $settings,
    ) {
    }

    /**
     * @return list<int> account.tax ids
     */
    public function resolve(AppliedTax $tax): array
    {
        if ([] === $tax->taxIds && abs($tax->rate) < self::TOLERANCE) {
            return null === $this->settings->zeroTaxId ? [] : [$this->settings->zeroTaxId];
        }

        $specific = array_intersect_key($this->settings->taxes, array_flip($tax->taxIds));
        if ([] !== $specific && count($specific) === count($tax->taxIds)) {
            $odooIds = array_values(array_unique($specific));
        } elseif (isset($this->settings->taxRules[$tax->rulesGroupId])) {
            $odooIds = [$this->settings->taxRules[$tax->rulesGroupId]];
        } else {
            throw new FunctionalException(sprintf('No Odoo tax is mapped to "%s" (%s%%).', $tax->label, round($tax->rate, 3)));
        }

        $rate = 0.0;
        foreach ($odooIds as $id) {
            $odooTax = $this->reference->tax($id);
            if (!$odooTax['percent']) {
                throw new FunctionalException(sprintf('Odoo tax "%s" is not a percentage: it cannot be checked against the order.', $odooTax['name']));
            }
            $rate += $odooTax['rate'];
        }
        if (abs($rate - $tax->rate) > self::TOLERANCE) {
            throw new FunctionalException(sprintf(
                '"%s" was charged at %s%% but the mapped Odoo tax is at %s%%. Map this rate in the "Specific rates" table.',
                $tax->label,
                round($tax->rate, 3),
                round($rate, 3),
            ));
        }

        return $odooIds;
    }

    /**
     * Amount to send as price_unit: Odoo expects it with tax when the tax is "included in price".
     *
     * @param list<int> $odooTaxIds
     */
    public function price(array $odooTaxIds, float $excl, float $incl): float
    {
        foreach ($odooTaxIds as $id) {
            if ($this->reference->tax($id)['included']) {
                return round($incl, 6);
            }
        }

        return round($excl, 6);
    }
}
