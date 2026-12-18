<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Transport;

use AppDezigner\OdooClient\Credentials;
use AppDezigner\OdooClient\Exception\AuthenticationException;
use AppDezigner\OdooClient\Exception\ErrorMapper;
use Psr\Http\Client\ClientInterface;

/**
 * JSON-RPC API, Odoo 16 to 18. Uses the "common" and "object" services, never "db".
 */
final class JsonRpcTransport implements TransportInterface
{
    /**
     * Arguments sent by position: method overrides are free to rename them in these versions.
     */
    private const POSITIONAL = ['create' => ['vals_list'], 'write' => ['vals']];

    private readonly JsonHttp $http;
    private ?int $uid = null;

    public function __construct(private readonly Credentials $credentials, ClientInterface $http)
    {
        $this->http = new JsonHttp($http);
    }

    public function call(string $model, string $method, ?array $ids = null, array $params = [], array $context = []): mixed
    {
        $args = null === $ids ? [] : [array_values($ids)];
        foreach (self::POSITIONAL[$method] ?? [] as $name) {
            if (array_key_exists($name, $params)) {
                $args[] = $params[$name];
                unset($params[$name]);
            }
        }
        if ([] !== $context) {
            $params['context'] = $context;
        }

        return $this->rpc('object', 'execute_kw', [
            $this->credentials->database,
            $this->uid(),
            $this->credentials->apiKey,
            $model,
            $method,
            $args,
            (object) $params,
        ]);
    }

    private function uid(): int
    {
        if (null === $this->uid) {
            $uid = $this->rpc('common', 'authenticate', [
                $this->credentials->database,
                $this->credentials->login,
                $this->credentials->apiKey,
                new \stdClass(),
            ]);
            if (!is_int($uid) || $uid <= 0) {
                throw new AuthenticationException('Odoo rejected the login or the API key.');
            }
            $this->uid = $uid;
        }

        return $this->uid;
    }

    /**
     * @param list<mixed> $args
     */
    private function rpc(string $service, string $method, array $args): mixed
    {
        [$status, $body] = $this->http->send('POST', $this->credentials->baseUrl . '/jsonrpc', (object) [
            'jsonrpc' => '2.0',
            'method' => 'call',
            'id' => 1,
            'params' => ['service' => $service, 'method' => $method, 'args' => $args],
        ]);

        if (is_array($body) && isset($body['error'])) {
            $error = (array) $body['error'];
            $data = (array) ($error['data'] ?? []);

            throw ErrorMapper::map((string) ($data['name'] ?? ''), (string) ($data['message'] ?? $error['message'] ?? ''));
        }
        if ($status >= 400) {
            throw ErrorMapper::map('', sprintf('Odoo answered HTTP %d.', $status), $status);
        }
        if (200 !== $status || !is_array($body) || !isset($body['jsonrpc'])) {
            throw JsonHttp::unreadable($status);
        }

        // A method returning None yields no "result" key.
        return $body['result'] ?? null;
    }
}
