<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

use AppDezigner\ConnectorCore\Contract\StateStore;
use Psr\Log\LoggerInterface;

/**
 * Records that could not be synchronised. The cursor moves on without them, so they are kept here
 * and tried again at each run; the log only gets a line when the reason changes.
 */
final class FailedItems
{
    /** @var array<int, string> Odoo id => fingerprint of the last error */
    private array $items;

    public function __construct(
        private readonly StateStore $state,
        private readonly LoggerInterface $logger,
        private readonly string $key,
    ) {
        $decoded = json_decode($state->get($key) ?? '{}', true);
        $this->items = is_array($decoded) ? $decoded : [];
    }

    /**
     * @return list<int>
     */
    public function ids(): array
    {
        return array_keys($this->items);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function add(int $id, \Throwable $error, array $context): void
    {
        $fingerprint = substr(hash('sha256', $error->getMessage()), 0, 12);
        if (($this->items[$id] ?? null) !== $fingerprint) {
            $this->logger->error($error->getMessage(), $context);
        }
        $this->items[$id] = $fingerprint;
    }

    public function remove(int $id): void
    {
        unset($this->items[$id]);
    }

    public function save(): void
    {
        $this->state->set($this->key, [] === $this->items ? null : json_encode($this->items, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
    }
}
