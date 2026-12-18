<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Queue;

/**
 * Retries after 1, 5, 15, 60 then 240 minutes; the sixth failure is final.
 */
final class RetryPolicy
{
    private const DELAYS = [1, 5, 15, 60, 240];

    /**
     * @param int $failures failures so far, including the one that just happened
     *
     * @return int|null minutes to wait, null to give up
     */
    public static function delayAfter(int $failures): ?int
    {
        return self::DELAYS[max(1, $failures) - 1] ?? null;
    }
}
