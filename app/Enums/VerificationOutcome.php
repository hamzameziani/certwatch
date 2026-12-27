<?php

namespace App\Enums;

enum VerificationOutcome: string
{
    case Verified = 'verified';
    case Failed = 'failed';
    case Indeterminate = 'indeterminate';
    case NotAttempted = 'not_attempted';

    public function label(): string
    {
        return match ($this) {
            self::Verified => 'Verified',
            self::Failed => 'Verification failed',
            self::Indeterminate => 'Indeterminate',
            self::NotAttempted => 'Not attempted',
        };
    }
}
