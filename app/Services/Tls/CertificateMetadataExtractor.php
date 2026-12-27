<?php

namespace App\Services\Tls;

use Carbon\CarbonImmutable;
use OpenSSLCertificate;

/**
 * Extracts supported leaf metadata using PHP's OpenSSL X.509 parsing API.
 */
class CertificateMetadataExtractor
{
    public function extract(string $pem): ?CertificateMetadata
    {
        $certificate = @openssl_x509_read($pem);

        if (! $certificate instanceof OpenSSLCertificate) {
            return null;
        }

        $parsed = @openssl_x509_parse($certificate);

        if (! is_array($parsed)) {
            return null;
        }

        $fingerprint = @openssl_x509_fingerprint($certificate, 'sha256');

        if (! is_string($fingerprint) || $fingerprint === '') {
            return null;
        }

        $fingerprint = strtolower(str_replace(':', '', $fingerprint));

        if (preg_match('/^[0-9a-f]{64}$/', $fingerprint) !== 1) {
            return null;
        }

        $subject = $this->formatName($parsed['subject'] ?? null);
        $issuer = $this->formatName($parsed['issuer'] ?? null);

        $serial = null;

        if (isset($parsed['serial_number_hex']) && is_string($parsed['serial_number_hex'])) {
            $serial = strtoupper(ltrim($parsed['serial_number_hex'], '0x'));
        } elseif (isset($parsed['serialNumber']) && is_string($parsed['serialNumber'])) {
            $serial = strtoupper($parsed['serialNumber']);
        }

        if ($serial === '') {
            $serial = null;
        }

        $san = [];

        if (isset($parsed['extensions']['subjectAltName']) && is_string($parsed['extensions']['subjectAltName'])) {
            foreach (explode(',', $parsed['extensions']['subjectAltName']) as $entry) {
                $entry = trim($entry);

                if (stripos($entry, 'DNS:') === 0) {
                    $name = strtolower(trim(substr($entry, 4)));

                    if ($name !== '') {
                        $san[$name] = true;
                    }
                }
            }
        }

        $validFrom = isset($parsed['validFrom_time_t']) ? CarbonImmutable::createFromTimestampUTC((int) $parsed['validFrom_time_t']) : null;
        $validUntil = isset($parsed['validTo_time_t']) ? CarbonImmutable::createFromTimestampUTC((int) $parsed['validTo_time_t']) : null;

        return new CertificateMetadata(
            fingerprintSha256: $fingerprint,
            subject: $subject,
            issuer: $issuer,
            serial: $serial,
            sanDnsNames: array_keys($san),
            validFrom: $validFrom,
            validUntil: $validUntil,
        );
    }

    private function formatName(mixed $name): ?string
    {
        if (! is_array($name) || $name === []) {
            return null;
        }

        $cn = $name['CN'] ?? null;

        if (is_array($cn)) {
            $cn = $cn[0] ?? null;
        }

        $org = $name['O'] ?? null;

        if (is_array($org)) {
            $org = $org[0] ?? null;
        }

        $parts = [];

        if (is_string($cn) && $cn !== '') {
            $parts[] = 'CN='.$cn;
        }

        if (is_string($org) && $org !== '') {
            $parts[] = 'O='.$org;
        }

        if ($parts === []) {
            $fallback = [];

            foreach ($name as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $fallback[] = $key.'='.$value;
                }
            }

            $parts = array_slice($fallback, 0, 3);
        }

        if ($parts === []) {
            return null;
        }

        $result = implode(', ', $parts);

        return mb_substr($result, 0, 480);
    }
}
