<?php

namespace App\Exceptions;

use RuntimeException;

class ResolutionException extends RuntimeException
{
    public function __construct(public readonly string $category = 'dns_failed', string $message = 'DNS resolution failed.')
    {
        parent::__construct($message);
    }
}
