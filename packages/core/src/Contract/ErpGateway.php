<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Contract;

/**
 * Record-level access to the ERP.
 */
interface ErpGateway
{
    public const PAGE_SIZE = 200;

    /**
     * @param list<mixed>          $domain
     * @param string[]             $fields
     * @param array<string, mixed> $context
     *
     * @return list<array<string, mixed>>
     */
    public function searchRead(string $model, array $domain, array $fields, int $limit = self::PAGE_SIZE, string $order = '', array $context = []): array;

    /**
     * Same as searchRead() without a limit: reads page after page, by id.
     *
     * @param list<mixed>          $domain
     * @param string[]             $fields
     * @param array<string, mixed> $context
     *
     * @return list<array<string, mixed>>
     */
    public function searchReadAll(string $model, array $domain, array $fields, array $context = []): array;

    /**
     * @param array<string, mixed> $values
     */
    public function create(string $model, array $values): int;

    /**
     * @param array<string, mixed> $values
     */
    public function write(string $model, int $id, array $values): void;

    /**
     * @param int[]|null           $ids
     * @param array<string, mixed> $params
     */
    public function call(string $model, string $method, ?array $ids = null, array $params = []): mixed;

    public function hasField(string $model, string $field): bool;
}
