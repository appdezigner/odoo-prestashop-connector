<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Transport;

use AppDezigner\OdooClient\Exception\ConnectionException;
use AppDezigner\OdooClient\Exception\ServerException;
use AppDezigner\OdooClient\Http\Request;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;

/**
 * Sends and decodes JSON over a PSR-18 client.
 *
 * @internal
 */
final class JsonHttp
{
    public function __construct(private readonly ClientInterface $http)
    {
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{int, mixed, bool} status, decoded body, whether the body was valid JSON
     */
    public function send(string $method, string $url, ?object $payload = null, array $headers = []): array
    {
        try {
            $body = null === $payload ? '' : json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('The request cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
        $headers += ['Accept' => 'application/json', 'User-Agent' => 'appdezigner-odoo-client'];
        if (null !== $payload) {
            $headers['Content-Type'] = 'application/json';
        }

        try {
            $response = $this->http->sendRequest(new Request($method, $url, $headers, $body));
        } catch (ClientExceptionInterface $e) {
            throw new ConnectionException('Odoo cannot be reached: ' . $e->getMessage(), null, 0, $e);
        }

        $content = (string) $response->getBody();
        $decoded = json_decode($content, true);

        return [$response->getStatusCode(), $decoded, null !== $decoded || 'null' === trim($content)];
    }

    public static function unreadable(int $status): ServerException
    {
        $hint = $status >= 300 && $status < 400 ? ' The address redirects elsewhere: use the final URL.' : '';

        return new ServerException(sprintf('Unexpected response from Odoo (HTTP %d).%s', $status, $hint), null, $status);
    }
}
