<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OdooConnector;

use AppDezigner\ConnectorCore\Sync\SyncRunner;
use AppDezigner\ConnectorCore\SyncSettings;
use AppDezigner\OdooClient\Credentials;
use AppDezigner\OdooClient\Exception\ConfigurationException;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Module settings, stored in PrestaShop's configuration table (same values for every shop).
 */
final class ModuleConfiguration
{
    private const PREFIX = 'ODOOCONN_';

    private const DEFAULTS = [
        'URL' => '',
        'DATABASE' => '',
        'LOGIN' => '',
        'API_KEY' => '',
        'STOCK_FIELD' => SyncSettings::STOCK_FREE,
        'CONFIRM_ORDERS' => '1',
        'DESCRIPTIONS' => '1',
        'NEW_ACTIVE' => '1',
        'DEBUG' => '0',
        'INTERVALS' => '{}',
        'TAX_RULES' => '{}',
        'TAXES' => '{}',
        'ZERO_TAX' => '0',
        'CARRIERS' => '{}',
        'DISCOUNT_PRODUCT' => '0',
        'WRAPPING_PRODUCT' => '0',
        'EXPORT_STATES' => '[]',
        'SHIPPED_STATE' => '0',
        'CRON_TOKEN' => '',
        'ACTIVE_SINCE' => '',
    ];

    public function installDefaults(): void
    {
        foreach (self::DEFAULTS as $key => $value) {
            $this->set($key, $value);
        }
        $this->setJson('INTERVALS', SyncRunner::DEFAULT_INTERVALS);
        $this->setJson('EXPORT_STATES', array_values(array_unique(array_filter([
            (int) \Configuration::get('PS_OS_PAYMENT'),
            (int) \Configuration::get('PS_OS_WS_PAYMENT'),
        ]))));
        $this->set('SHIPPED_STATE', (string) (int) \Configuration::get('PS_OS_SHIPPING'));
        // Older orders are never sent: taking over the history is not the purpose of this module.
        $this->set('ACTIVE_SINCE', date('Y-m-d H:i:s'));
        $this->regenerateCronToken();
    }

    public function deleteAll(): void
    {
        foreach (array_keys(self::DEFAULTS) as $key) {
            \Configuration::deleteByName(self::PREFIX . $key);
        }
    }

    // --- Connection ---

    public function url(): string
    {
        return $this->get('URL');
    }

    public function database(): string
    {
        return $this->get('DATABASE');
    }

    public function login(): string
    {
        return $this->get('LOGIN');
    }

    public function hasApiKey(): bool
    {
        return '' !== $this->get('API_KEY');
    }

    /**
     * @throws ConfigurationException when something is missing or invalid
     */
    public function credentials(): Credentials
    {
        if ('' === $this->url()) {
            throw new ConfigurationException('The connection to Odoo is not configured yet.');
        }

        return new Credentials($this->url(), $this->database(), $this->login(), $this->apiKey());
    }

    /**
     * @param string $apiKey empty to keep the current one
     *
     * @throws ConfigurationException
     */
    public function saveConnection(string $url, string $database, string $login, string $apiKey): void
    {
        // Validates everything before storing anything.
        $credentials = new Credentials($url, trim($database), trim($login), '' !== $apiKey ? trim($apiKey) : $this->apiKey());
        $this->set('URL', $credentials->baseUrl);
        $this->set('DATABASE', $credentials->database);
        $this->set('LOGIN', $credentials->login);
        if ('' !== $apiKey) {
            $this->set('API_KEY', (string) $this->encryption()->encrypt($credentials->apiKey));
        }
    }

    // --- Options ---

    public function settings(): SyncSettings
    {
        return new SyncSettings(
            stockField: $this->get('STOCK_FIELD'),
            confirmOrders: $this->bool('CONFIRM_ORDERS'),
            syncDescriptions: $this->bool('DESCRIPTIONS'),
            newProductsActive: $this->bool('NEW_ACTIVE'),
            taxRules: $this->intMap('TAX_RULES'),
            taxes: $this->intMap('TAXES'),
            zeroTaxId: $this->nullableInt('ZERO_TAX'),
            carriers: $this->intMap('CARRIERS'),
            discountProductId: $this->nullableInt('DISCOUNT_PRODUCT'),
            wrappingProductId: $this->nullableInt('WRAPPING_PRODUCT'),
            intervals: $this->intervals(),
        );
    }

    /**
     * @param array<string, int> $intervals
     */
    public function saveOptions(string $stockField, bool $confirmOrders, bool $descriptions, bool $newActive, bool $debug, array $intervals): void
    {
        $this->set('STOCK_FIELD', SyncSettings::STOCK_ON_HAND === $stockField ? SyncSettings::STOCK_ON_HAND : SyncSettings::STOCK_FREE);
        $this->set('CONFIRM_ORDERS', $confirmOrders ? '1' : '0');
        $this->set('DESCRIPTIONS', $descriptions ? '1' : '0');
        $this->set('NEW_ACTIVE', $newActive ? '1' : '0');
        $this->set('DEBUG', $debug ? '1' : '0');
        $this->setJson('INTERVALS', $intervals);
    }

    /**
     * @param array<int, int> $taxRules
     * @param array<int, int> $taxes
     * @param array<int, int> $carriers
     * @param list<int> $exportStates
     */
    public function saveMappings(
        array $taxRules,
        array $taxes,
        int $zeroTax,
        array $carriers,
        int $discountProduct,
        int $wrappingProduct,
        array $exportStates,
        int $shippedState,
    ): void {
        $this->setJson('TAX_RULES', array_filter($taxRules));
        $this->setJson('TAXES', array_filter($taxes));
        $this->set('ZERO_TAX', (string) $zeroTax);
        $this->setJson('CARRIERS', array_filter($carriers));
        $this->set('DISCOUNT_PRODUCT', (string) $discountProduct);
        $this->set('WRAPPING_PRODUCT', (string) $wrappingProduct);
        $this->setJson('EXPORT_STATES', $exportStates);
        $this->set('SHIPPED_STATE', (string) $shippedState);
    }

    public function isDebug(): bool
    {
        return $this->bool('DEBUG');
    }

    /**
     * @return array<string, int>
     */
    public function intervals(): array
    {
        $saved = $this->json('INTERVALS');
        $intervals = [];
        foreach (SyncRunner::DEFAULT_INTERVALS as $channel => $default) {
            $intervals[$channel] = max(0, (int) ($saved[$channel] ?? $default));
        }

        return $intervals;
    }

    /**
     * @return list<int>
     */
    public function exportStates(): array
    {
        return array_values(array_map('intval', $this->json('EXPORT_STATES')));
    }

    public function shippedState(): int
    {
        return (int) $this->get('SHIPPED_STATE');
    }

    /** Date, in the shop's time zone, from which orders are sent to Odoo. */
    public function activeSince(): string
    {
        return $this->get('ACTIVE_SINCE');
    }

    // --- Cron ---

    public function cronToken(): string
    {
        return $this->get('CRON_TOKEN');
    }

    public function regenerateCronToken(): void
    {
        $this->set('CRON_TOKEN', bin2hex(random_bytes(24)));
    }

    // --- Storage ---

    private function apiKey(): string
    {
        $encrypted = $this->get('API_KEY');
        if ('' === $encrypted) {
            return '';
        }
        try {
            $key = $this->encryption()->decrypt($encrypted);
        } catch (\Throwable) {
            $key = false;
        }
        if (!is_string($key) || '' === $key) {
            throw new ConfigurationException('The stored API key cannot be decrypted (was the shop moved?). Enter it again.');
        }

        return $key;
    }

    private function encryption(): \PhpEncryption
    {
        // Defined at runtime from the shop's parameters, hence unknown to static analysis.
        return new \PhpEncryption((string) constant('_NEW_COOKIE_KEY_'));
    }

    private function get(string $key): string
    {
        $value = (string) \Configuration::getGlobalValue(self::PREFIX . $key);

        return '' === $value ? self::DEFAULTS[$key] : $value;
    }

    private function set(string $key, string $value): void
    {
        \Configuration::updateGlobalValue(self::PREFIX . $key, $value);
    }

    private function bool(string $key): bool
    {
        return '1' === $this->get($key);
    }

    private function nullableInt(string $key): ?int
    {
        return (int) $this->get($key) ?: null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(string $key): array
    {
        $value = json_decode($this->get($key), true);

        return is_array($value) ? $value : [];
    }

    /**
     * @return array<int, int>
     */
    private function intMap(string $key): array
    {
        $map = [];
        foreach ($this->json($key) as $from => $to) {
            $map[(int) $from] = (int) $to;
        }

        return $map;
    }

    /**
     * @param array<array-key, int> $value
     */
    private function setJson(string $key, array $value): void
    {
        $this->set($key, json_encode($value, JSON_THROW_ON_ERROR));
    }
}
