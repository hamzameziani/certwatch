<?php

namespace App\Contracts;

use App\Exceptions\ResolutionException;

interface AddressResolver
{
    /**
     * Resolve a hostname to its A/AAAA addresses at execution time.
     *
     * @return list<string>
     *
     * @throws ResolutionException
     */
    public function resolve(string $hostname): array;
}
