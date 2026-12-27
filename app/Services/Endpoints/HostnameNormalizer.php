<?php

namespace App\Services\Endpoints;

use App\Exceptions\InvalidTargetException;

/**
 * Normalizes and validates a monitored hostname.
 *
 * Accepts only valid public DNS names: trims surrounding whitespace and one
 * trailing dot, applies IDNA (UTS #46) conversion via intl, returns lowercase
 * canonical ASCII, and rejects URLs, paths, credentials, wildcards, control
 * characters, IP literals (including ambiguous numeric/hex/octal forms),
 * single-label names and malformed IDNs.
 */
class HostnameNormalizer
{
    public function normalize(string $raw): string
    {
        // Reject control characters and any embedded whitespace before trimming.
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            throw new InvalidTargetException('Hostname must not contain control characters.');
        }

        $host = trim($raw, " \t\n\r\0\x0B");

        if ($host === '') {
            throw new InvalidTargetException('Enter a hostname to monitor.');
        }

        // Trim exactly one trailing dot (fully-qualified form); a second dot is malformed.
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        if ($host === '' || str_ends_with($host, '.')) {
            throw new InvalidTargetException('Hostname must not be empty or end with multiple dots.');
        }

        if (strlen($host) > 253 * 4) {
            throw new InvalidTargetException('Hostname is too long.');
        }

        // Reject URLs, paths, credentials, ports, wildcards, zones, percent-encoding and whitespace.
        if (preg_match('/[\s\/\\\\@:#?\[\]*%]/', $host) === 1) {
            throw new InvalidTargetException('Enter a bare hostname only — no scheme, port, path, credentials or wildcard.');
        }

        if (str_contains($host, '..')) {
            throw new InvalidTargetException('Hostname contains an empty label.');
        }

        // IDNA conversion for non-ASCII input (also validates context and BiDi rules).
        if (preg_match('/[^\x20-\x7E]/', $host) === 1) {
            if (! function_exists('idn_to_ascii')) {
                throw new InvalidTargetException('Internationalized hostnames are not supported by this server.');
            }

            $info = [];
            $ascii = idn_to_ascii(
                $host,
                IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_USE_STD3_RULES,
                INTL_IDNA_VARIANT_UTS46,
                $info,
            );

            if ($ascii === false || $ascii === '' || (isset($info['errors']) && $info['errors'] !== 0)) {
                throw new InvalidTargetException('Hostname is not a valid internationalized domain name.');
            }

            $host = $ascii;
        }

        $host = strtolower($host);

        if (strlen($host) > 253) {
            throw new InvalidTargetException('Hostname must be 253 characters or fewer.');
        }

        // Reject anything that parses as an IPv4/IPv6 literal.
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            throw new InvalidTargetException('Enter a public hostname, not an IP address.');
        }

        $labels = explode('.', $host);

        if (count($labels) < 2) {
            throw new InvalidTargetException('Enter a fully-qualified public hostname, for example example.com.');
        }

        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63) {
                throw new InvalidTargetException('Each hostname label must be 1–63 characters.');
            }

            if (preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $label) !== 1) {
                throw new InvalidTargetException('Hostname labels may contain only letters, digits and hyphens, and cannot start or end with a hyphen.');
            }

            if (str_starts_with($label, 'xn--') && strlen($label) <= 4) {
                throw new InvalidTargetException('Hostname contains a malformed internationalized label.');
            }
        }

        $tld = $labels[count($labels) - 1];

        // Numeric-only TLDs catch decimal, octal and shorthand IPv4 forms (e.g. 2130706433, 127.1).
        if (preg_match('/^[0-9]+$/', $tld) === 1) {
            throw new InvalidTargetException('Enter a public hostname, not a numeric IP address.');
        }

        // Hex-encoded labels are a known SSRF bypass vector (e.g. 0x7f.0x00.0x00.0x01).
        foreach ($labels as $label) {
            if (preg_match('/^0x[0-9a-f]+$/', $label) === 1) {
                throw new InvalidTargetException('Hostname contains an ambiguous encoded address label.');
            }
        }

        // The TLD must contain at least one letter.
        if (preg_match('/[a-z]/', $tld) !== 1) {
            throw new InvalidTargetException('Hostname has an invalid top-level domain.');
        }

        return $host;
    }

    public function isValid(string $raw): bool
    {
        try {
            $this->normalize($raw);

            return true;
        } catch (InvalidTargetException) {
            return false;
        }
    }
}
