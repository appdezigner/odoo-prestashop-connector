<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Mapper;

/**
 * Fingerprint of the synchronised fields: an unchanged record is never written again.
 */
final class Hasher
{
    /**
     * @param array<string, mixed>|object $data
     */
    public static function hash(array|object $data): string
    {
        $data = is_object($data) ? get_object_vars($data) : $data;

        return hash('sha256', json_encode(self::normalise($data), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function normalise(mixed $value): mixed
    {
        if (is_float($value)) {
            // Formatted, so that 12.0 and 12 and 12.0000000001 share a fingerprint.
            return number_format($value, 6, '.', '');
        }
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value);
            }

            return array_map(self::normalise(...), $value);
        }

        return $value;
    }
}
