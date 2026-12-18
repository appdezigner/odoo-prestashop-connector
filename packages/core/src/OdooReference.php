<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore;

use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\ConnectorCore\Exception\FunctionalException;

/**
 * Odoo reference data (languages, countries, currencies, taxes), read once per run.
 */
final class OdooReference
{
    /** @var list<string>|null */
    private ?array $languages = null;
    /** @var array<string, int> */
    private array $countries = [];
    /** @var array<string, int|null> */
    private array $states = [];
    /** @var array<string, int|null> */
    private array $pricelists = [];
    private ?string $companyCurrency = null;
    /** @var array<int, array{rate: float, percent: bool, included: bool, name: string}> */
    private array $taxes = [];

    public function __construct(private readonly ErpGateway $erp)
    {
    }

    /** Odoo rejects a "lang" that is not installed: an unknown one yields an empty context. */
    public function hasLanguage(string $locale): bool
    {
        $this->languages ??= array_map(
            static fn (array $row): string => (string) $row['code'],
            $this->erp->searchRead('res.lang', [['active', '=', true]], ['code']),
        );

        return in_array($locale, $this->languages, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function langContext(string $locale): array
    {
        return $this->hasLanguage($locale) ? ['lang' => $locale] : [];
    }

    public function countryId(string $iso): int
    {
        $iso = strtoupper($iso);
        if (!isset($this->countries[$iso])) {
            $rows = $this->erp->searchRead('res.country', [['code', '=', $iso]], ['id'], 1);
            if ([] === $rows) {
                throw new FunctionalException(sprintf('Country "%s" does not exist in Odoo.', $iso));
            }
            $this->countries[$iso] = (int) $rows[0]['id'];
        }

        return $this->countries[$iso];
    }

    public function stateId(string $countryIso, string $stateIso): ?int
    {
        if ('' === $stateIso) {
            return null;
        }
        // Some shops store "US-CA", Odoo stores "CA".
        $code = (string) preg_replace('/^' . preg_quote($countryIso, '/') . '-/i', '', $stateIso);
        $key = strtoupper($countryIso . '/' . $code);
        if (!array_key_exists($key, $this->states)) {
            $rows = $this->erp->searchRead(
                'res.country.state',
                [['country_id', '=', $this->countryId($countryIso)], ['code', '=', strtoupper($code)]],
                ['id'],
                1,
            );
            $this->states[$key] = isset($rows[0]) ? (int) $rows[0]['id'] : null;
        }

        return $this->states[$key];
    }

    /**
     * An order takes its currency from its pricelist, or from the company without one.
     */
    public function pricelistFor(string $currency): ?int
    {
        if (!array_key_exists($currency, $this->pricelists)) {
            $rows = $this->erp->searchRead('product.pricelist', [['currency_id.name', '=', $currency]], ['id'], 1);
            if ([] === $rows && $this->companyCurrency() !== $currency) {
                throw new FunctionalException(sprintf('The order is in %s: create a pricelist in this currency in Odoo.', $currency));
            }
            $this->pricelists[$currency] = isset($rows[0]) ? (int) $rows[0]['id'] : null;
        }

        return $this->pricelists[$currency];
    }

    /**
     * @return array{rate: float, percent: bool, included: bool, name: string}
     */
    public function tax(int $taxId): array
    {
        if (!isset($this->taxes[$taxId])) {
            $rows = $this->erp->searchRead('account.tax', [['id', '=', $taxId]], ['name', 'amount', 'amount_type', 'price_include'], 1);
            if ([] === $rows) {
                throw new FunctionalException(sprintf('Odoo tax #%d is mapped but no longer exists or is archived.', $taxId));
            }
            $this->taxes[$taxId] = [
                'rate' => (float) $rows[0]['amount'],
                'percent' => 'percent' === $rows[0]['amount_type'],
                'included' => (bool) $rows[0]['price_include'],
                'name' => (string) $rows[0]['name'],
            ];
        }

        return $this->taxes[$taxId];
    }

    private function companyCurrency(): string
    {
        if (null === $this->companyCurrency) {
            $context = $this->erp->call('res.users', 'context_get');
            $uid = is_array($context) ? (int) ($context['uid'] ?? 0) : 0;
            $user = $this->erp->searchRead('res.users', [['id', '=', $uid]], ['company_id'], 1);
            $companyId = (int) ($user[0]['company_id'][0] ?? 0);
            $company = $this->erp->searchRead('res.company', [['id', '=', $companyId]], ['currency_id'], 1);
            $this->companyCurrency = (string) ($company[0]['currency_id'][1] ?? '');
        }

        return $this->companyCurrency;
    }
}
