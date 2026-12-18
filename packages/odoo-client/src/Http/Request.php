<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Http;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

final class Request extends Message implements RequestInterface
{
    private UriInterface $uri;
    private ?string $target = null;

    /**
     * @param array<string, string|string[]> $headers
     */
    public function __construct(private string $method, string $uri, array $headers = [], string $body = '')
    {
        $this->uri = new Uri($uri);
        parent::__construct(['Host' => $this->uri->getAuthority()] + $headers, $body);
    }

    public function getRequestTarget(): string
    {
        $path = $this->uri->getPath();
        $query = $this->uri->getQuery();

        return $this->target ?? (('' === $path ? '/' : $path) . ('' === $query ? '' : '?' . $query));
    }

    public function withRequestTarget(string $requestTarget): static
    {
        $clone = clone $this;
        $clone->target = $requestTarget;

        return $clone;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function withMethod(string $method): static
    {
        $clone = clone $this;
        $clone->method = $method;

        return $clone;
    }

    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    public function withUri(UriInterface $uri, bool $preserveHost = false): static
    {
        $clone = clone $this;
        $clone->uri = $uri;
        if ('' !== $uri->getHost() && (!$preserveHost || !$this->hasHeader('Host'))) {
            $clone = $clone->withHeader('Host', $uri->getAuthority());
        }

        return $clone;
    }
}
