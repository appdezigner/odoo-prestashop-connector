<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Contract;

use AppDezigner\ConnectorCore\Dto\Job;

interface JobQueue
{
    /**
     * @param array<string, mixed> $payload
     *
     * @return bool false when a job with this key already exists
     */
    public function enqueue(string $type, array $payload, string $idempotencyKey): bool;

    /** Takes the next due job and marks it as running. */
    public function claim(\DateTimeImmutable $now): ?Job;

    public function complete(Job $job): void;

    public function retry(Job $job, \DateTimeImmutable $at, string $error): void;

    public function fail(Job $job, string $error): void;

    /**
     * Puts interrupted jobs back in the queue. Call it only while holding the queue lock:
     * a job still "running" then belongs to a process that died.
     */
    public function recoverInterrupted(): int;
}
