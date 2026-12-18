<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Exception;

/** The client itself is misconfigured: URL, database, missing key, unsupported version. */
class ConfigurationException extends OdooException
{
}
