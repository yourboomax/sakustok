<?php

namespace App\Services;

use RuntimeException;

class H2hException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $http = 422)
    {
        parent::__construct($message);
    }
}
