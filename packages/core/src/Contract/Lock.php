<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Contract;

interface Lock
{
    /** Never waits: returns false when another process holds the lock. */
    public function acquire(string $name): bool;

    public function release(string $name): void;
}
