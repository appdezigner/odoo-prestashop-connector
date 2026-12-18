<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Transport;

use AppDezigner\OdooClient\Credentials;
use AppDezigner\OdooClient\Exception\ErrorMapper;
use Psr\Http\Client\ClientInterface;

/**
 * JSON-2 API, Odoo 19 and later: POST /json/2/<model>/<method> with a bearer key.
 */
final class Json2Transport implements TransportInterface
{
    private readonly JsonHttp $http;

    public function __construct(private readonly Credentials $credentials, ClientInterface $http)
    {
        $this->http = new JsonHttp($http);
    }

    public function call(string $model, string $method, ?array $ids = null, array $params = [], array $context = []): mixed
    {
        $payload = $params;
        if (null !== $ids) {
            $payload['ids'] = array_values($ids);
        }
        if ([] !== $context) {
            $payload['context'] = $context;
        }

        [$status, $body, $isJson] = $this->http->send(
            'POST',
            sprintf('%s/json/2/%s/%s', $this->credentials->baseUrl, rawurlencode($model), rawurlencode($method)),
            (object) $payload,
            [
                'Authorization' => 'bearer ' . $this->credentials->apiKey,
                'X-Odoo-Database' => $this->credentials->database,
            ],
        );

        if ($status >= 200 && $status < 300 && $isJson) {
            return $body;
        }
        if (is_array($body) && (isset($body['name']) || isset($body['message']))) {
            throw ErrorMapper::map((string) ($body['name'] ?? ''), (string) ($body['message'] ?? ''), $status);
        }
        if ($status >= 400) {
            throw ErrorMapper::map('', sprintf('Odoo answered HTTP %d.', $status), $status);
        }

        throw JsonHttp::unreadable($status);
    }
}
