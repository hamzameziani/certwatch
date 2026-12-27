<?php

namespace Tests\Support;

use App\Contracts\AddressResolver;
use App\Exceptions\ResolutionException;

class FakeAddressResolver implements AddressResolver
{
    /** @var list<string> */
    public array $calls = [];

    /**
     * @param  list<string>|ResolutionException  $answer
     */
    public function __construct(public array|ResolutionException $answer = ['93.184.216.34']) {}

    public function resolve(string $hostname): array
    {
        $this->calls[] = $hostname;

        if ($this->answer instanceof ResolutionException) {
            throw $this->answer;
        }

        return $this->answer;
    }
}
