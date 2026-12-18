<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Exception;

/** Odoo answered with an unexpected error or an unreadable response. */
class ServerException extends OdooException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
