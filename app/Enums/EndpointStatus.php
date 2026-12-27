<?php

namespace App\Enums;

enum EndpointStatus: string
{
    case Paused = 'paused';
    case Pending = 'pending';
    case CheckFailed = 'check_failed';
    case Expired = 'expired';
    case NotYetValid = 'not_yet_valid';
    case Invalid = 'invalid';
    case Expiring = 'expiring';
    case Healthy = 'healthy';

    public function label(): string
    {
        return match ($this) {
            self::Paused => 'Paused',
            self::Pending => 'Pending first check',
            self::CheckFailed => 'Check failed',
            self::Expired => 'Expired',
            self::NotYetValid => 'Not yet valid',
            self::Invalid => 'Verification failed',
            self::Expiring => 'Expiring soon',
            self::Healthy => 'Healthy',
        };
    }

    public function explanation(): string
    {
        return match ($this) {
            self::Paused => 'Monitoring is paused for this endpoint; no checks are scheduled.',
            self::Pending => 'No completed check result has been recorded yet.',
            self::CheckFailed => 'The latest check could not obtain a usable, coherent observation. The certificate state is unknown.',
            self::Expired => 'The observed certificate is past its validity period.',
            self::NotYetValid => 'The observed certificate is not valid yet according to its validity dates.',
            self::Invalid => 'The certificate dates are currently within validity, but trusted verification failed (for example an untrusted chain or hostname mismatch).',
            self::Expiring => 'The certificate is verified and valid, and expires within the largest configured alert threshold.',
            self::Healthy => 'The certificate is verified, currently valid and its expiry is outside all configured alert thresholds.',
        };
    }

    public function isProblem(): bool
    {
        return in_array($this, [self::CheckFailed, self::Expired, self::NotYetValid, self::Invalid], true);
    }

    public function isVerifiedHealthy(): bool
    {
        return $this === self::Healthy || $this === self::Expiring;
    }

    public function tone(): string
    {
        return match ($this) {
            self::Healthy => 'ok',
            self::Expiring, self::Pending, self::Paused => 'neutral',
            self::NotYetValid => 'warn',
            self::Invalid, self::Expired, self::CheckFailed => 'danger',
        };
    }
}
