<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Http;

use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\StreamInterface;

/** Headers and body, shared by Request and Response. */
abstract class Message implements MessageInterface
{
    private string $protocol = '1.1';
    /** @var array<string, array{string, string[]}> lower-case name => [original name, values] */
    private array $headers = [];
    private StreamInterface $body;

    /**
     * @param array<string, string|string[]> $headers
     */
    public function __construct(array $headers = [], string $body = '')
    {
        foreach ($headers as $name => $value) {
            $this->setHeader($name, $value);
        }
        $this->body = new Stream($body);
    }

    public function getProtocolVersion(): string
    {
        return $this->protocol;
    }

    public function withProtocolVersion(string $version): static
    {
        $clone = clone $this;
        $clone->protocol = $version;

        return $clone;
    }

    public function getHeaders(): array
    {
        return array_column($this->headers, 1, 0);
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    public function getHeader(string $name): array
    {
        return $this->headers[strtolower($name)][1] ?? [];
    }

    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    public function withHeader(string $name, $value): static
    {
        $clone = clone $this;
        $clone->setHeader($name, $value);

        return $clone;
    }

    public function withAddedHeader(string $name, $value): static
    {
        return $this->withHeader($name, array_merge($this->getHeader($name), (array) $value));
    }

    public function withoutHeader(string $name): static
    {
        $clone = clone $this;
        unset($clone->headers[strtolower($name)]);

        return $clone;
    }

    public function getBody(): StreamInterface
    {
        return $this->body;
    }

    public function withBody(StreamInterface $body): static
    {
        $clone = clone $this;
        $clone->body = $body;

        return $clone;
    }

    /**
     * @param string|string[] $value
     */
    private function setHeader(string $name, string|array $value): void
    {
        $values = array_values((array) $value);
        if (1 === preg_match('/[\r\n\0]/', $name . implode('', $values))) {
            throw new \InvalidArgumentException('Invalid header.');
        }
        $this->headers[strtolower($name)] = [$name, $values];
    }
}
