<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient;

final class ServerVersion
{
    public function __construct(
        public readonly int $major,
        public readonly int $minor,
        public readonly string $raw,
    ) {
    }

    /**
     * Accepts "17.0", "19.0+e", "saas~18.2", "18.0-20260101"...
     */
    public static function fromString(string $raw): ?self
    {
        if (1 !== preg_match('/^(?:saas[~-])?(\d+)(?:\.(\d+))?/', $raw, $m)) {
            return null;
        }

        return new self((int) $m[1], (int) ($m[2] ?? 0), $raw);
    }

    /** JSON-2 ships with Odoo 19. */
    public function supportsJson2(): bool
    {
        return $this->major >= 19;
    }
}
