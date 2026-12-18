<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Transport;

use AppDezigner\OdooClient\Exception\ServerException;
use AppDezigner\OdooClient\ServerVersion;
use Psr\Http\Client\ClientInterface;

/**
 * Reads the server version without authentication: GET /web/version (Odoo 19+),
 * then /web/webclient/version_info for older servers.
 */
final class VersionDetector
{
    private readonly JsonHttp $http;

    public function __construct(ClientInterface $http)
    {
        $this->http = new JsonHttp($http);
    }

    public function detect(string $baseUrl): ServerVersion
    {
        [$status, $body] = $this->http->send('GET', $baseUrl . '/web/version');
        $raw = 200 === $status && is_array($body) ? ($body['version'] ?? null) : null;

        if (!is_string($raw)) {
            // A 5xx here means "down", not "old": do not pick a transport on that basis.
            if ($status >= 500) {
                throw new ServerException(sprintf('Odoo answered HTTP %d.', $status), null, $status);
            }
            [$status, $body] = $this->http->send(
                'POST',
                $baseUrl . '/web/webclient/version_info',
                (object) ['jsonrpc' => '2.0', 'method' => 'call', 'id' => 1, 'params' => new \stdClass()],
            );
            $raw = is_array($body) && is_array($body['result'] ?? null) ? ($body['result']['server_version'] ?? null) : null;
        }

        $version = is_string($raw) ? ServerVersion::fromString($raw) : null;
        if (null === $version) {
            throw new ServerException(sprintf('No Odoo server was recognised at this address (HTTP %d).', $status), null, $status);
        }

        return $version;
    }
}
