<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Contract;

interface Clock
{
    /** Current time, in UTC. */
    public function now(): \DateTimeImmutable;
}
