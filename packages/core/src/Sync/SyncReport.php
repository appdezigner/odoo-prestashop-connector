<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

/**
 * Outcome of one channel.
 */
final class SyncReport
{
    public int $created = 0;
    public int $updated = 0;
    public int $unchanged = 0;
    public int $skipped = 0;
    public int $failed = 0;
    /** False when the time budget ran out: the next run continues. */
    public bool $complete = true;
    /** Set when another process already runs this channel. */
    public bool $locked = false;
    public ?string $error = null;

    public function __construct(public readonly string $channel)
    {
    }

    public function isSuccess(): bool
    {
        return null === $this->error;
    }

    public function summary(): string
    {
        if ($this->locked) {
            return 'already running in another process';
        }
        if (null !== $this->error) {
            return $this->error;
        }

        return sprintf(
            '%d created, %d updated, %d unchanged, %d skipped, %d failed%s',
            $this->created,
            $this->updated,
            $this->unchanged,
            $this->skipped,
            $this->failed,
            $this->complete ? '' : ' (to be continued)',
        );
    }
}
