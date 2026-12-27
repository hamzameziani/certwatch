<?php

namespace App\Services\Tls;

use App\Contracts\TlsHandshaker;

/**
 * OpenSSL-backed TLS handshaker using PHP streams.
 *
 * Observation handshakes (verifyPeer=false) are only used to capture the leaf
 * certificate that a server presents; they never send application data. The
 * verified handshake enables peer and hostname verification against the
 * original hostname and trusted CA store.
 */
class OpenSslTlsHandshaker implements TlsHandshaker
{
    public function handshake(
        string $ip,
        int $port,
        string $hostname,
        bool $verifyPeer,
        float $timeoutSeconds,
    ): TlsHandshakeResult {
        if (! extension_loaded('openssl')) {
            return TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_INTERNAL, 'OpenSSL extension is not available.');
        }

        // Drain any stale OpenSSL errors from previous calls in this process.
        while (openssl_error_string() !== false) {
            // no-op
        }

        $ssl = [
            'verify_peer' => $verifyPeer,
            'verify_peer_name' => $verifyPeer,
            'allow_self_signed' => ! $verifyPeer,
            'peer_name' => $hostname,
            'SNI_enabled' => true,
            'capture_peer_cert' => true,
            'capture_peer_cert_chain' => false,
            'disable_compression' => true,
            'honor_cipher_order' => true,
        ];

        if ($verifyPeer) {
            $caBundle = config('certwatch.tls.ca_bundle');

            if (is_string($caBundle) && $caBundle !== '') {
                if (! is_file($caBundle) || ! is_readable($caBundle)) {
                    return TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_INTERNAL, 'Configured CA bundle is not readable.');
                }

                $ssl['cafile'] = $caBundle;
            }
        }

        $context = stream_context_create(['ssl' => $ssl]);

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        $stream = null;
        $errno = 0;
        $errstr = '';

        try {
            $stream = stream_socket_client(
                sprintf('ssl://%s:%d', $ip, $port),
                $errno,
                $errstr,
                $timeoutSeconds,
                STREAM_CLIENT_CONNECT,
                $context,
            );

            if ($stream === false) {
                return $this->classifyConnectionFailure($errno, $errstr, $warnings, $verifyPeer);
            }

            stream_set_timeout($stream, (int) max(1, ceil($timeoutSeconds)));

            $params = stream_context_get_params($stream);
            $certificate = $params['options']['ssl']['peer_certificate'] ?? null;

            if (! $certificate instanceof \OpenSSLCertificate) {
                return TlsHandshakeResult::failure(
                    TlsHandshakeResult::ERROR_NO_PEER_CERTIFICATE,
                    'The TLS handshake completed without a peer certificate.',
                    true,
                );
            }

            $pem = '';

            if (! openssl_x509_export($certificate, $pem) || $pem === '') {
                return TlsHandshakeResult::failure(
                    TlsHandshakeResult::ERROR_NO_PEER_CERTIFICATE,
                    'The peer certificate could not be exported.',
                    true,
                );
            }

            $meta = stream_get_meta_data($stream);

            // For TLS streams PHP reports the negotiated protocol when available;
            // treat a missing or empty value as "not available" rather than inventing one.
            $crypto = $meta['crypto'] ?? null;
            $rawProtocol = is_array($crypto) ? $crypto['protocol'] : null;
            $protocol = is_string($rawProtocol) && $rawProtocol !== '' ? $rawProtocol : null;

            return TlsHandshakeResult::success($pem, $protocol);
        } catch (\Throwable) {
            return TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_INTERNAL, 'Unexpected TLS handshake error.');
        } finally {
            restore_error_handler();

            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @param  list<string>  $warnings
     */
    private function classifyConnectionFailure(int $errno, string $errstr, array $warnings, bool $verifyPeer): TlsHandshakeResult
    {
        $detail = strtolower($errstr.' '.implode(' ', $warnings));

        $openSslErrors = [];

        while (($error = openssl_error_string()) !== false) {
            $openSslErrors[] = strtolower($error);
        }

        $openSslText = implode(' ', $openSslErrors);

        // Stable OpenSSL reason string: the TLS handshake reached certificate verification and failed.
        if ($verifyPeer && str_contains($openSslText, 'certificate verify failed')) {
            return TlsHandshakeResult::failure(
                TlsHandshakeResult::ERROR_VERIFICATION_FAILED,
                'Certificate verification failed against the trusted CA store and hostname.',
                true,
            );
        }

        if (str_contains($detail, 'timed out') || $errno === 110 || $errno === 10060) {
            return TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_TIMEOUT, 'The connection or handshake timed out.');
        }

        if (in_array($errno, [111, 10061], true) || str_contains($detail, 'connection refused') || str_contains($detail, 'unable to connect')) {
            return TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_CONNECT_FAILED, 'The connection could not be established.');
        }

        if (str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses')) {
            return TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_CONNECT_FAILED, 'The pinned address could not be contacted.');
        }

        return TlsHandshakeResult::failure(
            TlsHandshakeResult::ERROR_TLS_HANDSHAKE_FAILED,
            'The TLS handshake did not complete.',
            true,
        );
    }
}
