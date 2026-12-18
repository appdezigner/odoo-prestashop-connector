<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient;

use AppDezigner\OdooClient\Exception\ConfigurationException;

/**
 * Where Odoo is and who connects to it. HTTPS is mandatory: the API key travels in every request.
 */
final class Credentials
{
    public readonly string $baseUrl;

    public function __construct(
        string $baseUrl,
        public readonly string $database,
        public readonly string $login,
        #[\SensitiveParameter]
        public readonly string $apiKey,
    ) {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || 'https' !== strtolower($parts['scheme'] ?? '') || '' === ($parts['host'] ?? '')) {
            throw new ConfigurationException('The Odoo URL must be a valid https:// address.');
        }
        if (isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new ConfigurationException('The Odoo URL must not contain credentials, a query string or a fragment.');
        }
        foreach (['database' => $database, 'login' => $login, 'API key' => $apiKey] as $name => $value) {
            if ('' === trim($value)) {
                throw new ConfigurationException(sprintf('The Odoo %s is missing.', $name));
            }
            if (1 === preg_match('/[\r\n\0]/', $value)) {
                throw new ConfigurationException(sprintf('The Odoo %s contains invalid characters.', $name));
            }
        }
        $this->baseUrl = $baseUrl;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'database' => $this->database, 'login' => $this->login, 'apiKey' => '***'];
    }
}
