<?php

namespace App\Exceptions;

use RuntimeException;

class InvalidConfigurationException extends RuntimeException
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('CertWatch configuration is invalid: '.implode(' ', $errors));
    }
}
