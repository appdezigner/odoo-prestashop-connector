<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

/**
 * Position in an incremental read: every record written before $date is done,
 * and so are those written during that second with an id up to $id.
 */
final class Cursor
{
    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        public readonly string $date,
        public readonly int $id,
    ) {
    }

    public static function parse(?string $value): ?self
    {
        if (null === $value || 1 !== preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\|(\d+)$/', $value, $m)) {
            return null;
        }

        return new self($m[1], (int) $m[2]);
    }

    public static function at(\DateTimeImmutable $date): self
    {
        return new self($date->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT), 0);
    }

    public function nextSecond(): string
    {
        return (new \DateTimeImmutable($this->date, new \DateTimeZone('UTC')))->modify('+1 second')->format(self::FORMAT);
    }

    public function earliest(self $other): self
    {
        return $this->date > $other->date ? $other : $this;
    }

    public function __toString(): string
    {
        return $this->date . '|' . $this->id;
    }
}
