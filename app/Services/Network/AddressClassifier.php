<?php

namespace App\Services\Network;

/**
 * Fail-closed classification of IP addresses.
 *
 * Only globally routable unicast addresses are accepted. Everything else
 * (loopback, private, link-local, multicast, unspecified, reserved,
 * documentation, benchmarking, CGNAT, IPv4-mapped, NAT64, 6to4, Teredo,
 * IPv4-compatible and other transition/encapsulation ranges) is rejected.
 */
class AddressClassifier
{
    /**
     * IPv4 ranges that must never be contacted, with a reason code.
     *
     * @var array<string, string>
     */
    private const BLOCKED_V4 = [
        '0.0.0.0/8' => 'unspecified',
        '10.0.0.0/8' => 'private',
        '100.64.0.0/10' => 'shared_address_space',
        '127.0.0.0/8' => 'loopback',
        '169.254.0.0/16' => 'link_local',
        '172.16.0.0/12' => 'private',
        '192.0.0.0/24' => 'reserved',
        '192.0.2.0/24' => 'documentation',
        '192.31.196.0/24' => 'reserved',
        '192.52.193.0/24' => 'reserved',
        '192.88.99.0/24' => 'transition',
        '192.168.0.0/16' => 'private',
        '192.175.48.0/24' => 'reserved',
        '198.18.0.0/15' => 'benchmarking',
        '198.51.100.0/24' => 'documentation',
        '203.0.113.0/24' => 'documentation',
        '224.0.0.0/4' => 'multicast',
        '240.0.0.0/4' => 'reserved',
    ];

    /**
     * IPv6 ranges blocked in addition to the global-unicast (2000::/3) requirement.
     *
     * @var array<string, string>
     */
    private const BLOCKED_V6 = [
        '2001::/23' => 'transition',       // IETF protocol assignments: Teredo 2001::/32, benchmarking, ORCHID, AMT...
        '2001:db8::/32' => 'documentation',
        '2002::/16' => 'transition',       // 6to4
        '3ffe::/16' => 'transition',       // 6bone
        '3fff::/20' => 'documentation',    // RFC 9637 documentation prefix
    ];

    /**
     * Returns 'public' when the address is safe to contact, otherwise a reason code.
     */
    public function classify(string $ip): string
    {
        $ip = trim($ip);

        if ($ip === '' || str_contains($ip, '%')) {
            return 'invalid';
        }

        $packed = @inet_pton($ip);

        if ($packed === false) {
            return 'invalid';
        }

        if (strlen($packed) === 4) {
            foreach (self::BLOCKED_V4 as $cidr => $reason) {
                if ($this->inRange($packed, $cidr)) {
                    return $reason;
                }
            }

            return 'public';
        }

        if (strlen($packed) === 16) {
            // IPv4-mapped (::ffff:0:0/96) and IPv4-compatible (::/96) are never public routes here.
            if ($this->inRange($packed, '::ffff:0:0/96')) {
                return 'ipv4_mapped';
            }
            if ($this->inRange($packed, '::/96')) {
                return 'transition';
            }
            if ($this->inRange($packed, '64:ff9b::/96') || $this->inRange($packed, '64:ff9b:1::/48')) {
                return 'nat64';
            }

            // Only global unicast (2000::/3) can ever be public.
            if (! $this->inRange($packed, '2000::/3')) {
                if ($this->inRange($packed, 'fc00::/7')) {
                    return 'private';
                }
                if ($this->inRange($packed, 'fe80::/10')) {
                    return 'link_local';
                }
                if ($this->inRange($packed, 'ff00::/8')) {
                    return 'multicast';
                }
                if ($this->inRange($packed, 'fec0::/10')) {
                    return 'site_local';
                }
                if ($packed === inet_pton('::1')) {
                    return 'loopback';
                }
                if ($packed === inet_pton('::')) {
                    return 'unspecified';
                }

                return 'reserved';
            }

            foreach (self::BLOCKED_V6 as $cidr => $reason) {
                if ($this->inRange($packed, $cidr)) {
                    return $reason;
                }
            }

            return 'public';
        }

        return 'invalid';
    }

    public function isPublic(string $ip): bool
    {
        return $this->classify($ip) === 'public';
    }

    private function inRange(string $packedIp, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr, 2);
        $bits = (int) $bits;
        $packedSubnet = inet_pton($subnet);

        if ($packedSubnet === false || strlen($packedSubnet) !== strlen($packedIp)) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedSubnet, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        $ipByte = ord($packedIp[$fullBytes]);
        $subnetByte = ord($packedSubnet[$fullBytes]);

        return ($ipByte & $mask) === ($subnetByte & $mask);
    }
}
