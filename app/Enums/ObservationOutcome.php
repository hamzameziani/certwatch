<?php

namespace App\Enums;

enum ObservationOutcome: string
{
    case Captured = 'captured';
    case Failed = 'failed';
    case Inconsistent = 'inconsistent';
    case NotAttempted = 'not_attempted';

    public function label(): string
    {
        return match ($this) {
            self::Captured => 'Certificate observed',
            self::Failed => 'Observation failed',
            self::Inconsistent => 'Handshakes returned different certificates',
            self::NotAttempted => 'Not attempted',
        };
    }
}
