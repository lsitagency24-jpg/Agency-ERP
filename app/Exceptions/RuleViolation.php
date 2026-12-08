<?php

namespace App\Exceptions;

use RuntimeException;

/** A business rule refused the request. Rendered as JSON {code, message, ...extra} with the given HTTP status. */
class RuleViolation extends RuntimeException
{
    /** @param array<string,mixed> $extra additional JSON fields (for example the list of records that block a delete) */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
