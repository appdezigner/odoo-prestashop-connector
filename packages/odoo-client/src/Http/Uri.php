<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Http;

use Psr\Http\Message\UriInterface;

final class Uri implements UriInterface
{
    private string $scheme;
    private string $userInfo;
    private string $host;
    private ?int $port;
    private string $path;
    private string $query;
    private string $fragment;

    public function __construct(string $uri)
    {
        $parts = parse_url($uri);
        if (false === $parts) {
            throw new \InvalidArgumentException('Invalid URI.');
        }
        $this->scheme = strtolower($parts['scheme'] ?? '');
        $this->userInfo = ($parts['user'] ?? '') . (isset($parts['pass']) ? ':' . $parts['pass'] : '');
        $this->host = strtolower($parts['host'] ?? '');
        $this->port = $parts['port'] ?? null;
        $this->path = $parts['path'] ?? '';
        $this->query = $parts['query'] ?? '';
        $this->fragment = $parts['fragment'] ?? '';
    }

    public function getScheme(): string
    {
        return $this->scheme;
    }

    public function getAuthority(): string
    {
        if ('' === $this->host) {
            return '';
        }
        $port = $this->getPort();

        return ('' === $this->userInfo ? '' : $this->userInfo . '@') . $this->host . (null === $port ? '' : ':' . $port);
    }

    public function getUserInfo(): string
    {
        return $this->userInfo;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): ?int
    {
        $default = ['http' => 80, 'https' => 443][$this->scheme] ?? null;

        return $this->port === $default ? null : $this->port;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getQuery(): string
    {
        return $this->query;
    }

    public function getFragment(): string
    {
        return $this->fragment;
    }

    public function withScheme(string $scheme): UriInterface
    {
        $clone = clone $this;
        $clone->scheme = strtolower($scheme);

        return $clone;
    }

    public function withUserInfo(string $user, ?string $password = null): UriInterface
    {
        $clone = clone $this;
        $clone->userInfo = $user . (null === $password ? '' : ':' . $password);

        return $clone;
    }

    public function withHost(string $host): UriInterface
    {
        $clone = clone $this;
        $clone->host = strtolower($host);

        return $clone;
    }

    public function withPort(?int $port): UriInterface
    {
        $clone = clone $this;
        $clone->port = $port;

        return $clone;
    }

    public function withPath(string $path): UriInterface
    {
        $clone = clone $this;
        $clone->path = $path;

        return $clone;
    }

    public function withQuery(string $query): UriInterface
    {
        $clone = clone $this;
        $clone->query = $query;

        return $clone;
    }

    public function withFragment(string $fragment): UriInterface
    {
        $clone = clone $this;
        $clone->fragment = $fragment;

        return $clone;
    }

    public function __toString(): string
    {
        $authority = $this->getAuthority();
        $path = $this->path;
        if ('' !== $authority && '' !== $path && '/' !== $path[0]) {
            $path = '/' . $path;
        }

        return ('' === $this->scheme ? '' : $this->scheme . ':')
            . ('' === $authority ? '' : '//' . $authority)
            . $path
            . ('' === $this->query ? '' : '?' . $this->query)
            . ('' === $this->fragment ? '' : '#' . $this->fragment);
    }
}
