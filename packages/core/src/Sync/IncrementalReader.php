<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

use AppDezigner\ConnectorCore\Contract\Clock;
use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\ConnectorCore\Contract\StateStore;

/**
 * Reads the records written since the last run, page by page, without missing or looping on any.
 *
 * Two Odoo behaviours shape this class:
 *  - write_date has microseconds in database but is returned truncated to the second, so "same second"
 *    records can only be paged by id. A bulk import easily writes thousands of records in one second;
 *  - write_date is the start of the transaction, so a record can appear with a date already passed.
 *    The stored cursor therefore never goes past "now - OVERLAP": recent records are read again
 *    on the next run, where their unchanged hash makes them free.
 */
final class IncrementalReader
{
    private const OVERLAP = 300;

    public function __construct(
        private readonly ErpGateway $erp,
        private readonly StateStore $state,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param list<mixed>                                $domain
     * @param string[]                                   $fields
     * @param callable(list<array<string, mixed>>): void $handler
     * @param array<string, mixed>                       $context
     *
     * @return bool false when the deadline stopped the read
     */
    public function read(string $key, string $model, array $domain, array $fields, callable $handler, Deadline $deadline, array $context = []): bool
    {
        $fields = array_values(array_unique([...$fields, 'write_date']));
        $limit = ErpGateway::PAGE_SIZE;
        $ceiling = Cursor::at($this->clock->now()->modify(sprintf('-%d seconds', self::OVERLAP)));
        $cursor = Cursor::parse($this->state->get($key));

        while (true) {
            if ($deadline->passed()) {
                return false;
            }

            // 1. Finish the second the cursor stands on, by id.
            if (null !== $cursor) {
                $rows = $this->erp->searchRead($model, [
                    ...$domain,
                    ['write_date', '>=', $cursor->date],
                    ['write_date', '<', $cursor->nextSecond()],
                    ['id', '>', $cursor->id],
                ], $fields, $limit, 'id asc', $context);
                if ([] !== $rows) {
                    $handler($rows);
                    $cursor = new Cursor($cursor->date, (int) $rows[count($rows) - 1]['id']);
                    $this->save($key, $cursor, $ceiling);
                }
                if (count($rows) === $limit) {
                    continue;
                }
            }

            // 2. Move on to later seconds. On a full page the last second may be cut: step 1 reads it.
            $later = null === $cursor ? [] : [['write_date', '>=', $cursor->nextSecond()]];
            $rows = $this->erp->searchRead($model, [...$domain, ...$later], $fields, $limit, 'write_date asc, id asc', $context);
            if ([] === $rows) {
                return true;
            }
            $lastSecond = self::second($rows[count($rows) - 1]);
            $isLastPage = count($rows) < $limit;
            $ready = $isLastPage ? $rows : array_values(array_filter(
                $rows,
                static fn (array $row): bool => self::second($row) !== $lastSecond,
            ));
            if ([] !== $ready) {
                $handler($ready);
            }
            $doneIds = [0];
            foreach ($isLastPage ? $rows : [] as $row) {
                if (self::second($row) === $lastSecond) {
                    $doneIds[] = (int) $row['id'];
                }
            }
            $cursor = new Cursor($lastSecond, max($doneIds));
            $this->save($key, $cursor, $ceiling);
            if ($isLastPage) {
                return true;
            }
        }
    }

    public function reset(string $key): void
    {
        $this->state->set($key, null);
    }

    private function save(string $key, Cursor $cursor, Cursor $ceiling): void
    {
        $this->state->set($key, (string) $cursor->earliest($ceiling));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function second(array $row): string
    {
        return substr((string) $row['write_date'], 0, 19);
    }
}
