<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Contract;

interface StateStore
{
    public function get(string $key): ?string;

    /** A null value removes the key. */
    public function set(string $key, ?string $value): void;
}
