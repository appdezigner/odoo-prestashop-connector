<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Tests;

use AppDezigner\OdooClient\Http\NetworkException;
use AppDezigner\OdooClient\Http\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Replays recorded responses, in order, and keeps the requests.
 */
final class RecordedHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];
    /** @var list<array{int, string}|null> */
    private array $responses;

    /**
     * @param array{int, string}|string|null ...$responses [status, body], a fixture name, or null for a network failure
     */
    public function __construct(array|string|null ...$responses)
    {
        $this->responses = array_map(
            static function (array|string|null $response): ?array {
                if (!is_string($response)) {
                    return $response;
                }
                $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/' . $response . '.json'), true, 512, JSON_THROW_ON_ERROR);

                return [$fixture['status'], is_string($fixture['body']) ? $fixture['body'] : json_encode($fixture['body'], JSON_THROW_ON_ERROR)];
            },
            array_values($responses),
        );
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        if ([] === $this->responses) {
            throw new \LogicException('No recorded response left for ' . $request->getUri());
        }
        $response = array_shift($this->responses);
        if (null === $response) {
            throw new NetworkException('Connection refused', $request);
        }

        return new Response($response[0], ['Content-Type' => 'application/json'], $response[1]);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(int $index): array
    {
        return json_decode((string) $this->requests[$index]->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
