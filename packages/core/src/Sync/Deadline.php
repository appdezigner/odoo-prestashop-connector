<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

/**
 * Time budget of a run. Work stops between two pages and resumes on the next run.
 */
final class Deadline
{
    private function __construct(private readonly ?float $end)
    {
    }

    public static function none(): self
    {
        return new self(null);
    }

    public static function in(int $seconds): self
    {
        return new self(microtime(true) + $seconds);
    }

    public function passed(): bool
    {
        return null !== $this->end && microtime(true) >= $this->end;
    }
}
