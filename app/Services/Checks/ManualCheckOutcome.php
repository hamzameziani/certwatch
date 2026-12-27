<?php

namespace App\Services\Checks;

final readonly class ManualCheckOutcome
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_ALREADY_ACTIVE = 'already_active';

    public const STATUS_RATE_LIMITED = 'rate_limited';

    public const STATUS_PAUSED = 'paused';

    public function __construct(
        public string $status,
        public ?int $runId,
        public int $retryAfterSeconds = 0,
        public string $message = '',
    ) {}

    public function isAccepted(): bool
    {
        return $this->status === self::STATUS_QUEUED || $this->status === self::STATUS_ALREADY_ACTIVE;
    }
}
