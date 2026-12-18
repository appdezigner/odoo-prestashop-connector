<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Exception;

/**
 * Something a person must fix (unmapped tax, missing product...). Never retried automatically.
 */
class FunctionalException extends \RuntimeException
{
}
