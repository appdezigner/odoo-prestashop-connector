<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Transport;

use AppDezigner\OdooClient\Exception\OdooException;

interface TransportInterface
{
    /**
     * Calls a public method of an Odoo model.
     *
     * @param int[]|null           $ids     record ids, or null for a model-level method (search_read, create...)
     * @param array<string, mixed> $params  arguments, by their Python name
     * @param array<string, mixed> $context Odoo context (lang, active_test...)
     *
     * @throws OdooException
     */
    public function call(string $model, string $method, ?array $ids = null, array $params = [], array $context = []): mixed;
}
