<?php

namespace App\Services\Tls;

/**
 * Typed outcome of a single TLS handshake attempt.
 */
final readonly class TlsHandshakeResult
{
    public const ERROR_VERIFICATION_FAILED = 'verification_failed';

    public const ERROR_TLS_HANDSHAKE_FAILED = 'tls_handshake_failed';

    public const ERROR_CONNECT_FAILED = 'connect_failed';

    public const ERROR_TIMEOUT = 'timeout';

    public const ERROR_NO_PEER_CERTIFICATE = 'no_peer_certificate';

    public const ERROR_INTERNAL = 'internal_error';

    public function __construct(
        public bool $connected,
        public bool $handshakeOk,
        public ?string $peerCertificatePem,
        public ?string $errorCategory,
        public ?string $errorMessage,
        public ?string $tlsProtocol,
    ) {}

    public static function success(string $peerCertificatePem, ?string $tlsProtocol): self
    {
        return new self(true, true, $peerCertificatePem, null, null, $tlsProtocol);
    }

    public static function failure(string $category, string $safeMessage, bool $connected = false): self
    {
        return new self($connected, false, null, $category, $safeMessage, null);
    }

    public function capturedCertificate(): bool
    {
        return $this->handshakeOk && is_string($this->peerCertificatePem) && $this->peerCertificatePem !== '';
    }
}
