<?php

namespace Tests\Unit;

use App\Exceptions\InvalidTargetException;
use App\Services\Endpoints\HostnameNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HostnameNormalizerTest extends TestCase
{
    private HostnameNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = new HostnameNormalizer;
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function validHostnames(): array
    {
        return [
            'simple' => ['example.com', 'example.com'],
            'uppercase' => ['EXAMPLE.COM', 'example.com'],
            'surrounding whitespace' => ['  Example.COM   ', 'example.com'],
            'single trailing dot' => ['example.com.', 'example.com'],
            'subdomain' => ['Api.V2.Example.co.uk', 'api.v2.example.co.uk'],
            'hyphenated' => ['my-host.example.com', 'my-host.example.com'],
            'digits in labels' => ['s3.eu-west-1.example.com', 's3.eu-west-1.example.com'],
            'idn' => ['bücher.example', 'xn--bcher-kva.example'],
            'xn-- passthrough' => ['xn--bcher-kva.example', 'xn--bcher-kva.example'],
            'max label 63' => [str_repeat('a', 63).'.example.com', str_repeat('a', 63).'.example.com'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidHostnames(): array
    {
        return [
            'empty' => [''],
            'whitespace only' => ['   '],
            'single label' => ['localhost'],
            'trailing two dots' => ['example.com..'],
            'leading dot' => ['.example.com'],
            'double dot' => ['example..com'],
            'scheme' => ['https://example.com'],
            'path' => ['example.com/path'],
            'port' => ['example.com:443'],
            'credentials' => ['user@example.com'],
            'wildcard' => ['*.example.com'],
            'ipv4 literal' => ['127.0.0.1'],
            'ipv4 public literal' => ['93.184.216.34'],
            'ipv6 literal' => ['::1'],
            'bracketed ipv6' => ['[::1]'],
            'decimal ip' => ['2130706433'],
            'octal ip' => ['0177.0.0.1'],
            'shorthand ip' => ['127.1'],
            'hex ip' => ['0x7f.0x00.0x00.0x01'],
            'numeric tld' => ['example.123'],
            'label too long' => [str_repeat('a', 64).'.example.com'],
            'total too long' => [str_repeat('a.', 127).'example.com'],
            'leading hyphen label' => ['-bad.example.com'],
            'trailing hyphen label' => ['bad-.example.com'],
            'underscore' => ['bad_label.example.com'],
            'control character' => ["exa\x00mple.com"],
            'newline' => ["example.com\n"],
            'space inside' => ['exa mple.com'],
            'backslash' => ['example.com\\evil'],
            'percent encoded' => ['example%2ecom'],
            'zone id' => ['fe80::1%25eth0'],
        ];
    }

    #[DataProvider('validHostnames')]
    public function test_valid_hostnames_are_normalized(string $input, string $expected): void
    {
        $this->assertSame($expected, $this->normalizer->normalize($input));
        $this->assertTrue($this->normalizer->isValid($input));
    }

    #[DataProvider('invalidHostnames')]
    public function test_invalid_hostnames_are_rejected(string $input): void
    {
        $this->expectException(InvalidTargetException::class);

        try {
            $this->normalizer->normalize($input);
        } finally {
            $this->assertFalse($this->normalizer->isValid($input));
        }
    }
}
