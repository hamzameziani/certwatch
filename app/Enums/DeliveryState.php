<?php

namespace App\Enums;

enum DeliveryState: string
{
    case Pending = 'pending';
    case Sending = 'sending';
    case Sent = 'sent';
    case Failed = 'failed';
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Queued',
            self::Sending => 'Sending',
            self::Sent => 'Sent to mail transport (not confirmed delivered to inbox)',
            self::Failed => 'Failed before handoff',
            self::Unknown => 'Unknown — handoff could not be confirmed',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::Pending => 'Queued',
            self::Sending => 'Sending',
            self::Sent => 'Sent to transport',
            self::Failed => 'Failed',
            self::Unknown => 'Unknown',
        };
    }

    public function isUnresolved(): bool
    {
        return $this === self::Pending || $this === self::Sending || $this === self::Unknown;
    }
}
