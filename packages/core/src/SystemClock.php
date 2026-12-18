<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore;

use AppDezigner\ConnectorCore\Contract\Clock;

final class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
