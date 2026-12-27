<?php

namespace App\Contracts;

use App\Services\Tls\TlsHandshakeResult;

interface TlsHandshaker
{
    /**
     * Perform one bounded TLS handshake against an already-approved numeric IP.
     *
     * The original hostname is always used for SNI and hostname verification;
     * the socket is opened to $ip and never re-resolved.
     */
    public function handshake(
        string $ip,
        int $port,
        string $hostname,
        bool $verifyPeer,
        float $timeoutSeconds,
    ): TlsHandshakeResult;
}
