<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Tests\Fake;

use AppDezigner\ConnectorCore\Contract\ErpGateway;

/**
 * In-memory Odoo: enough of search_read, create and write for the engine.
 * As in Odoo, write_date is stored with microseconds and returned truncated to the second.
 */
final class FakeErp implements ErpGateway
{
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $records = [];
    /** @var list<array{string, string}> */
    public array $calls = [];
    /** @var (callable(string, string, array<string, mixed>): void)|null called before every operation; may throw */
    public $before;
    /** @var array<string, list<string>> */
    public array $fields = ['sale.order.line' => ['tax_ids'], 'product.product' => ['is_storable'], 'stock.picking' => ['carrier_tracking_ref']];
    private int $nextId = 1000;

    /**
     * @param array<string, mixed> $values
     */
    public function add(string $model, int $id, array $values): void
    {
        $this->records[$model][$id] = ['id' => $id] + $values;
    }

    public function count(string $operation, string $model): int
    {
        return count(array_filter($this->calls, static fn (array $call): bool => $call === [$operation, $model]));
    }

    public function searchRead(string $model, array $domain, array $fields, int $limit = self::PAGE_SIZE, string $order = '', array $context = []): array
    {
        $this->trace('search_read', $model);
        $hasActive = [] !== array_filter($domain, static fn (array $leaf): bool => 'active' === $leaf[0]);
        $rows = array_filter($this->records[$model] ?? [], function (array $row) use ($domain, $context, $hasActive): bool {
            if (!$hasActive && ($context['active_test'] ?? true) && false === ($row['active'] ?? true)) {
                return false;
            }
            foreach ($domain as $leaf) {
                if (!$this->matches($row, $leaf)) {
                    return false;
                }
            }

            return true;
        });
        $byDate = str_starts_with($order, 'write_date');
        usort($rows, static fn (array $a, array $b): int => $byDate
            ? [$a['write_date'], $a['id']] <=> [$b['write_date'], $b['id']]
            : $a['id'] <=> $b['id']);

        $lang = $context['lang'] ?? null;

        return array_map(static function (array $row) use ($fields, $lang): array {
            $result = ['id' => $row['id']];
            foreach ($fields as $field) {
                $value = $row[$field . '@' . $lang] ?? $row[$field] ?? false;
                $result[$field] = 'write_date' === $field ? substr((string) $value, 0, 19) : $value;
            }

            return $result;
        }, array_slice($rows, 0, $limit));
    }

    public function searchReadAll(string $model, array $domain, array $fields, array $context = []): array
    {
        return $this->searchRead($model, $domain, $fields, PHP_INT_MAX, '', $context);
    }

    public function create(string $model, array $values): int
    {
        $this->trace('create', $model, $values);
        $id = ++$this->nextId;
        $defaults = match ($model) {
            'sale.order' => ['state' => 'draft', 'amount_total' => $this->total($values['order_line'])],
            'res.partner' => ['type' => 'contact', 'parent_id' => false],
            default => [],
        };
        $this->add($model, $id, $values + $defaults);

        return $id;
    }

    public function write(string $model, int $id, array $values): void
    {
        $this->trace('write', $model, $values);
        if (isset($values['order_line'])) {
            $values['order_line'] = [...$this->records[$model][$id]['order_line'], ...$values['order_line']];
            $values['amount_total'] = $this->total($values['order_line']);
        }
        $this->records[$model][$id] = $values + $this->records[$model][$id];
    }

    public function call(string $model, string $method, ?array $ids = null, array $params = []): mixed
    {
        $this->trace($method, $model);
        if ('action_confirm' === $method) {
            foreach ($ids ?? [] as $id) {
                $this->records[$model][$id]['state'] = 'sale';
            }
        }

        return 'context_get' === $method ? ['uid' => 7] : true;
    }

    public function hasField(string $model, string $field): bool
    {
        return in_array($field, $this->fields[$model] ?? [], true);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function trace(string $operation, string $model, array $values = []): void
    {
        $this->calls[] = [$operation, $model];
        if (null !== $this->before) {
            ($this->before)($operation, $model, $values);
        }
    }

    /**
     * @param array<string, mixed>          $row
     * @param array{string, string, mixed} $leaf
     */
    private function matches(array $row, array $leaf): bool
    {
        [$field, $operator, $expected] = $leaf;
        $value = $row[$field] ?? false;
        if (is_array($value) && 'taxes_id' !== $field) {
            $value = $value[0];
        }

        return match ($operator) {
            '=' => $value === $expected,
            '!=' => $value !== $expected,
            '>' => $value > $expected,
            '>=' => $value >= $expected,
            '<' => $value < $expected,
            'in' => in_array($value, $expected, true),
            '=ilike' => 1 === preg_match('/^' . self::likeToRegex((string) $expected) . '$/i', (string) $value),
            default => throw new \LogicException('Unsupported operator ' . $operator),
        };
    }

    private static function likeToRegex(string $pattern): string
    {
        return (string) preg_replace_callback('/\\\\(.)|(_)|(%)|(.)/', static fn (array $m): string => match (true) {
            '' !== $m[1] => preg_quote($m[1], '/'),
            '' !== ($m[2] ?? '') => '.',
            '' !== ($m[3] ?? '') => '.*',
            default => preg_quote($m[4], '/'),
        }, $pattern);
    }

    /**
     * @param list<array{int, int, array<string, mixed>}> $commands
     */
    private function total(array $commands): float
    {
        $total = 0.0;
        foreach ($commands as [, , $line]) {
            $amount = round($line['price_unit'] * $line['product_uom_qty'], 2);
            $total += $amount;
            foreach (($line['tax_ids'] ?? $line['tax_id'])[0][2] as $taxId) {
                $tax = $this->records['account.tax'][$taxId];
                $total += $tax['price_include'] ? 0 : round($amount * $tax['amount'] / 100, 2);
            }
        }

        return round($total, 2);
    }
}
