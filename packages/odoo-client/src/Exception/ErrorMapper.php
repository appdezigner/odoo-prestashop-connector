<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Exception;

/**
 * Turns an Odoo error (Python exception name + HTTP status) into a typed exception.
 * Both transports report the same exception names, so the rules live in one place.
 */
final class ErrorMapper
{
    public static function map(string $odooType, string $message, int $status = 0): OdooException
    {
        $message = trim($message);
        if ('' === $message) {
            $message = '' === $odooType ? 'Unknown Odoo error' : $odooType;
        }
        $type = '' === $odooType ? null : $odooType;

        switch (substr((string) strrchr('.' . $odooType, '.'), 1)) {
            case 'AccessDenied':
            case 'SessionExpiredException':
            case 'Unauthorized':
                return new AuthenticationException($message, $type, $status);
            case 'AccessError':
            case 'Forbidden':
                return new AccessException($message, $type, $status);
            case 'MissingError':
            case 'NotFound':
                return new NotFoundException($message, $type, $status);
            case 'UserError':
            case 'ValidationError':
            case 'RedirectWarning':
            case 'UnprocessableEntity':
            case 'BadRequest':
                return new ValidationException($message, $type, $status);
            case 'LockError':
            case 'ConcurrencyError':
                return new ServerException($message, $type, $status);
        }

        return match ($status) {
            401 => new AuthenticationException($message, $type, $status),
            403 => new AccessException($message, $type, $status),
            404 => new NotFoundException($message, $type, $status),
            400, 422 => new ValidationException($message, $type, $status),
            default => new ServerException($message, $type, $status),
        };
    }
}
