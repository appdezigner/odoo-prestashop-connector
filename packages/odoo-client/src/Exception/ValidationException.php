<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Exception;

/** Odoo refused the data: UserError, ValidationError, bad arguments. */
class ValidationException extends OdooException
{
}
