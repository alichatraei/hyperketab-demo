<?php

namespace App\Exceptions;

use RuntimeException;

class InsufficientBalance extends RuntimeException
{
    public function __construct(public readonly int $balance = 0, public readonly int $needed = 0)
    {
        parent::__construct('موجودی کیف پول کافی نیست.');
    }
}
