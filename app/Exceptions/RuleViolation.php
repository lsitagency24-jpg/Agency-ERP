<?php

namespace App\Exceptions;

use RuntimeException;

/** A business rule refused the request. Rendered as JSON {code, message} with the given HTTP status. */
class RuleViolation extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
