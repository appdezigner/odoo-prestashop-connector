<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Http;

use Psr\Http\Message\ResponseInterface;

final class Response extends Message implements ResponseInterface
{
    /**
     * @param array<string, string|string[]> $headers
     */
    public function __construct(private int $status, array $headers = [], string $body = '', private string $reason = '')
    {
        parent::__construct($headers, $body);
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function withStatus(int $code, string $reasonPhrase = ''): static
    {
        $clone = clone $this;
        $clone->status = $code;
        $clone->reason = $reasonPhrase;

        return $clone;
    }

    public function getReasonPhrase(): string
    {
        return $this->reason;
    }
}
