<?php

namespace App\Support;

use App\Contracts\Clock;
use Carbon\CarbonImmutable;

/**
 * Deterministic clock for tests. Bind with app()->instance(Clock::class, $clock).
 */
class FrozenClock implements Clock
{
    public function __construct(private CarbonImmutable $now) {}

    public function now(): CarbonImmutable
    {
        return $this->now;
    }

    public function set(CarbonImmutable $now): void
    {
        $this->now = $now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->addSeconds($seconds);
    }
}
