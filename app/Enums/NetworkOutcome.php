<?php

namespace App\Enums;

enum NetworkOutcome: string
{
    case Ok = 'ok';
    case DnsFailed = 'dns_failed';
    case ConnectFailed = 'connect_failed';
    case Timeout = 'timeout';
    case TlsError = 'tls_error';
    case Blocked = 'blocked';
    case Internal = 'internal';

    public function label(): string
    {
        return match ($this) {
            self::Ok => 'Connected',
            self::DnsFailed => 'DNS resolution failed',
            self::ConnectFailed => 'Connection failed',
            self::Timeout => 'Timed out',
            self::TlsError => 'TLS handshake failed',
            self::Blocked => 'Blocked by destination policy',
            self::Internal => 'Internal check error',
        };
    }
}
