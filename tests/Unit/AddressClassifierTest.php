<?php

namespace Tests\Unit;

use App\Services\Network\AddressClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AddressClassifierTest extends TestCase
{
    private AddressClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new AddressClassifier;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function publicAddresses(): array
    {
        return [
            'ipv4 example' => ['93.184.216.34'],
            'ipv4 cloudflare' => ['1.1.1.1'],
            'ipv4 just above 172.16 range' => ['172.32.0.1'],
            'ipv4 just below 100.64 range' => ['100.63.255.255'],
            'ipv4 just above 100.127 range' => ['100.128.0.1'],
            'ipv4 192.0.1.1' => ['192.0.1.1'],
            'ipv6 cloudflare' => ['2606:4700:4700::1111'],
            'ipv6 google' => ['2001:4860:4860::8888'],
            'ipv6 2400' => ['2404:6800:4001:800::200e'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blockedAddresses(): array
    {
        return [
            'empty' => [''],
            'garbage' => ['not-an-ip'],
            'zone id' => ['fe80::1%eth0'],
            'ipv4 unspecified' => ['0.0.0.0'],
            'ipv4 private 10' => ['10.1.2.3'],
            'ipv4 cgnat' => ['100.64.0.1'],
            'ipv4 loopback' => ['127.0.0.1'],
            'ipv4 loopback high' => ['127.255.255.254'],
            'ipv4 link local metadata' => ['169.254.169.254'],
            'ipv4 private 172' => ['172.16.0.1'],
            'ipv4 private 172 high' => ['172.31.255.255'],
            'ipv4 documentation 192.0.2' => ['192.0.2.10'],
            'ipv4 6to4 relay' => ['192.88.99.1'],
            'ipv4 private 192.168' => ['192.168.1.1'],
            'ipv4 benchmarking' => ['198.18.0.1'],
            'ipv4 documentation 198.51.100' => ['198.51.100.7'],
            'ipv4 documentation 203.0.113' => ['203.0.113.9'],
            'ipv4 multicast' => ['224.0.0.1'],
            'ipv4 reserved 240' => ['240.0.0.1'],
            'ipv4 broadcast' => ['255.255.255.255'],
            'ipv6 loopback' => ['::1'],
            'ipv6 unspecified' => ['::'],
            'ipv6 unique local' => ['fc00::1'],
            'ipv6 unique local fd' => ['fd12:3456::1'],
            'ipv6 link local' => ['fe80::1'],
            'ipv6 site local' => ['fec0::1'],
            'ipv6 multicast' => ['ff02::1'],
            'ipv6 ipv4 mapped' => ['::ffff:127.0.0.1'],
            'ipv6 ipv4 mapped public' => ['::ffff:93.184.216.34'],
            'ipv6 ipv4 compatible' => ['::93.184.216.34'],
            'ipv6 nat64' => ['64:ff9b::7f00:1'],
            'ipv6 nat64 local use' => ['64:ff9b:1::7f00:1'],
            'ipv6 teredo' => ['2001:0000:4136:e378:8000:63bf:3fff:fdd2'],
            'ipv6 benchmarking' => ['2001:2::1'],
            'ipv6 orchid' => ['2001:20::1'],
            'ipv6 documentation' => ['2001:db8::1'],
            'ipv6 6to4' => ['2002:5db8:d822::1'],
            'ipv6 6bone' => ['3ffe::1'],
            'ipv6 documentation new' => ['3fff::1'],
        ];
    }

    #[DataProvider('publicAddresses')]
    public function test_public_addresses_are_allowed(string $ip): void
    {
        $this->assertSame('public', $this->classifier->classify($ip));
        $this->assertTrue($this->classifier->isPublic($ip));
    }

    #[DataProvider('blockedAddresses')]
    public function test_non_public_addresses_are_blocked(string $ip): void
    {
        $this->assertNotSame('public', $this->classifier->classify($ip));
        $this->assertFalse($this->classifier->isPublic($ip));
    }
}
