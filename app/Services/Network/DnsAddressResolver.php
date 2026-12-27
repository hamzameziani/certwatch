<?php

namespace App\Services\Network;

use App\Contracts\AddressResolver;
use App\Exceptions\ResolutionException;

/**
 * Resolves A and AAAA records through the system resolver.
 *
 * Resolution happens immediately before connecting. Any failure or empty
 * answer throws; callers must fail closed.
 */
class DnsAddressResolver implements AddressResolver
{
    /**
     * {@inheritDoc}
     */
    public function resolve(string $hostname): array
    {
        $records = @dns_get_record($hostname, DNS_A | DNS_AAAA);

        if ($records === false) {
            throw new ResolutionException('dns_failed', 'DNS lookup failed.');
        }

        $addresses = [];

        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $addresses[$ip] = true;
            }
        }

        $result = array_keys($addresses);

        if ($result === []) {
            throw new ResolutionException('dns_failed', 'No A or AAAA records were returned.');
        }

        sort($result);

        return $result;
    }
}
