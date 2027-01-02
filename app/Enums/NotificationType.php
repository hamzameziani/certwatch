<?php

namespace App\Enums;

enum NotificationType: string
{
    case Threshold = 'threshold';
    case Incident = 'incident';
    case Recovery = 'recovery';
    case CertificateChange = 'certificate_change';

    public function label(): string
    {
        return match ($this) {
            self::Threshold => 'Expiry threshold',
            self::Incident => 'Incident opened',
            self::Recovery => 'Recovered',
            self::CertificateChange => 'Certificate changed',
        };
    }
}
