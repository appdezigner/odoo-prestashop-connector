<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Exception;

/** The login or API key was rejected. Retryable: the key can be renewed without touching the data. */
class AuthenticationException extends OdooException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
