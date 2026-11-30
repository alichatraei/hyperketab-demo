<?php

namespace App\Exceptions;

use RuntimeException;

/** A business error the API returns as {message} (Persian) with the given HTTP status. */
class ApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
