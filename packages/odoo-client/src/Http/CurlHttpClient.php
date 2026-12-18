<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Http;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Default PSR-18 client. HTTPS only, TLS always verified, redirects never followed
 * (a redirect would replay the API key against another host).
 */
final class CurlHttpClient implements ClientInterface
{
    private ?\CurlHandle $handle = null;

    public function __construct(
        private readonly int $timeout = 60,
        private readonly int $connectTimeout = 10,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $url = (string) $request->getUri();
        if ('' === $url || 'https' !== $request->getUri()->getScheme()) {
            throw new NetworkException('Only https:// addresses are allowed.', $request);
        }

        // One handle for the whole run keeps the TLS connection alive between calls.
        $curl = $this->handle ??= curl_init();
        curl_reset($curl);

        $headers = ['Expect:'];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[] = $name . ': ' . implode(', ', $values);
        }
        $responseHeaders = [];
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (2 === count($parts)) {
                    $responseHeaders[trim($parts[0])][] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        $method = $request->getMethod();
        if ('' !== $method && 'GET' !== $method) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, (string) $request->getBody());
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
        }

        $result = curl_exec($curl);
        if (!is_string($result)) {
            $error = curl_error($curl);

            throw new NetworkException('' === $error ? 'Unknown cURL error' : $error, $request, curl_errno($curl));
        }

        return new Response((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $responseHeaders, $result);
    }
}
