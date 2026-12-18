<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore;

use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\OdooClient\Client;

final class OdooGateway implements ErpGateway
{
    public function __construct(private readonly Client $client)
    {
    }

    public function searchRead(string $model, array $domain, array $fields, int $limit = self::PAGE_SIZE, string $order = '', array $context = []): array
    {
        return $this->client->searchRead($model, $domain, $fields, $limit, $order, 0, $context);
    }

    public function searchReadAll(string $model, array $domain, array $fields, array $context = []): array
    {
        $all = [];
        $lastId = 0;
        do {
            $rows = $this->searchRead($model, [...$domain, ['id', '>', $lastId]], $fields, self::PAGE_SIZE, 'id asc', $context);
            foreach ($rows as $row) {
                $all[] = $row;
                $lastId = (int) $row['id'];
            }
        } while (count($rows) === self::PAGE_SIZE);

        return $all;
    }

    public function create(string $model, array $values): int
    {
        return $this->client->create($model, $values);
    }

    public function write(string $model, int $id, array $values): void
    {
        $this->client->write($model, [$id], $values);
    }

    public function call(string $model, string $method, ?array $ids = null, array $params = []): mixed
    {
        return $this->client->call($model, $method, $ids, $params);
    }

    public function hasField(string $model, string $field): bool
    {
        return $this->client->hasField($model, $field);
    }
}
