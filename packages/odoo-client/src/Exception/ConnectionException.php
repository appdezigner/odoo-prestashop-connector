<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Exception;

/** The server could not be reached: DNS, TLS, timeout, connection refused. */
class ConnectionException extends OdooException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
