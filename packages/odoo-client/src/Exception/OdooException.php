<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Exception;

/**
 * Base class. $odooType is the Python exception name reported by Odoo, when there is one.
 */
abstract class OdooException extends \RuntimeException
{
    final public function __construct(
        string $message,
        public readonly ?string $odooType = null,
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** True when the same call can succeed later without anyone changing the data. */
    public function isRetryable(): bool
    {
        return false;
    }
}
