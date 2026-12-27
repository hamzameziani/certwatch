<?php

namespace App\Services\Status;

use App\Enums\EndpointStatus;
use Carbon\CarbonImmutable;

final readonly class StatusReport
{
    public function __construct(
        public EndpointStatus $status,
        public bool $stale,
        public ?CarbonImmutable $staleAt,
        public ?int $remainingSeconds,
        public ?int $remainingDays,
        public ?int $largestThresholdDays,
        public string $explanation,
    ) {}

    public function tone(): string
    {
        return $this->status->tone();
    }

    /**
     * Effective bucket used for filters and dashboard counts.
     */
    public function bucket(): string
    {
        if ($this->stale) {
            return 'stale';
        }

        return $this->status->value;
    }
}
