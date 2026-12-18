<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Tests\Fake;

use AppDezigner\ConnectorCore\Contract\AdminNotifier;
use AppDezigner\ConnectorCore\Contract\Clock;
use AppDezigner\ConnectorCore\Contract\JobQueue;
use AppDezigner\ConnectorCore\Contract\Lock;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Contract\StateStore;
use AppDezigner\ConnectorCore\Dto\Job;
use AppDezigner\ConnectorCore\Dto\Mapping;
use Psr\Log\AbstractLogger;

/**
 * Every storage contract, in memory.
 */
final class Memory extends AbstractLogger implements MappingRepository, JobQueue, StateStore, Lock, Clock, AdminNotifier
{
    /** @var array<string, array<int, Mapping>> */
    public array $mappings = [];
    /** @var array<int, array{job: Job, status: string, at: \DateTimeImmutable, error: ?string}> */
    public array $jobs = [];
    /** @var array<string, string> */
    public array $state = [];
    /** @var array<string, true> */
    public array $locks = [];
    /** @var list<string> */
    public array $notified = [];
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $logs = [];
    public \DateTimeImmutable $time;

    public function __construct()
    {
        $this->time = new \DateTimeImmutable('2026-06-01 12:00:00', new \DateTimeZone('UTC'));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->time;
    }

    public function log($level, $message, array $context = []): void
    {
        $this->logs[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * @return list<string>
     */
    public function messages(string $level): array
    {
        return array_column(array_filter($this->logs, static fn (array $log): bool => $log['level'] === $level), 'message');
    }

    public function findByShopId(string $entity, int $shopId): ?Mapping
    {
        return $this->mappings[$entity][$shopId] ?? null;
    }

    public function findByOdooId(string $entity, int $odooId): ?Mapping
    {
        foreach ($this->mappings[$entity] ?? [] as $mapping) {
            if ($mapping->odooId === $odooId) {
                return $mapping;
            }
        }

        return null;
    }

    public function page(string $entity, int $afterShopId, int $limit): array
    {
        $all = $this->mappings[$entity] ?? [];
        ksort($all);

        return array_slice(array_values(array_filter($all, static fn (Mapping $m): bool => $m->shopId > $afterShopId)), 0, $limit);
    }

    public function save(Mapping $mapping): void
    {
        $holder = $this->findByOdooId($mapping->entity, $mapping->odooId);
        if (null !== $holder && $holder->shopId !== $mapping->shopId) {
            throw new \RuntimeException('Duplicate (entity, odoo_id).');
        }
        $this->mappings[$mapping->entity][$mapping->shopId] = $mapping;
    }

    public function delete(Mapping $mapping): void
    {
        unset($this->mappings[$mapping->entity][$mapping->shopId]);
    }

    public function enqueue(string $type, array $payload, string $idempotencyKey): bool
    {
        foreach ($this->jobs as $row) {
            if ($row['job']->idempotencyKey === $idempotencyKey) {
                return false;
            }
        }
        $id = count($this->jobs) + 1;
        $this->jobs[$id] = ['job' => new Job($id, $type, $payload, 0, $idempotencyKey), 'status' => 'pending', 'at' => $this->time, 'error' => null];

        return true;
    }

    public function claim(\DateTimeImmutable $now): ?Job
    {
        foreach ($this->jobs as $id => $row) {
            if ('pending' === $row['status'] && $row['at'] <= $now) {
                $this->jobs[$id]['status'] = 'running';

                return $row['job'];
            }
        }

        return null;
    }

    public function complete(Job $job): void
    {
        $this->jobs[$job->id]['status'] = 'done';
    }

    public function retry(Job $job, \DateTimeImmutable $at, string $error): void
    {
        $this->jobs[$job->id] = [
            'job' => new Job($job->id, $job->type, $job->payload, $job->attempts + 1, $job->idempotencyKey),
            'status' => 'pending', 'at' => $at, 'error' => $error,
        ];
    }

    public function fail(Job $job, string $error): void
    {
        $this->jobs[$job->id]['status'] = 'failed';
        $this->jobs[$job->id]['error'] = $error;
    }

    public function recoverInterrupted(): int
    {
        $count = 0;
        foreach ($this->jobs as $id => $row) {
            if ('running' === $row['status']) {
                $this->jobs[$id]['status'] = 'pending';
                ++$count;
            }
        }

        return $count;
    }

    public function get(string $key): ?string
    {
        return $this->state[$key] ?? null;
    }

    public function set(string $key, ?string $value): void
    {
        if (null === $value) {
            unset($this->state[$key]);
        } else {
            $this->state[$key] = $value;
        }
    }

    public function acquire(string $name): bool
    {
        if (isset($this->locks[$name])) {
            return false;
        }
        $this->locks[$name] = true;

        return true;
    }

    public function release(string $name): void
    {
        unset($this->locks[$name]);
    }

    public function jobFailed(Job $job, string $error): void
    {
        $this->notified[] = $job->idempotencyKey;
    }
}
