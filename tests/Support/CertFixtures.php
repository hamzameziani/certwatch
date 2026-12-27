<?php

namespace Tests\Support;

/**
 * Generates local self-signed certificate fixtures with OpenSSL. No network access.
 */
trait CertFixtures
{
    /** @var array<string, string> */
    private array $certCache = [];

    /**
     * Returns a PEM encoded self-signed leaf certificate.
     *
     * @param  list<string>  $sanDnsNames
     * @return array{pem: string, key: string, fingerprint: string}
     */
    protected function makeCertificate(string $commonName = 'example.com', int $days = 90, array $sanDnsNames = ['example.com', 'www.example.com'], ?int $serial = null): array
    {
        $cacheKey = $commonName.'|'.$days.'|'.implode(',', $sanDnsNames).'|'.($serial ?? 'auto');

        if (isset($this->certCache[$cacheKey])) {
            return ['pem' => $this->certCache[$cacheKey], 'key' => '', 'fingerprint' => hash('sha256', '')];
        }

        $configFile = tempnam(sys_get_temp_dir(), 'cw-openssl-');
        $san = implode(',', array_map(static fn (string $name): string => 'DNS:'.$name, $sanDnsNames));

        file_put_contents($configFile, <<<CNF
[req]
distinguished_name = dn
x509_extensions = v3
prompt = no

[dn]
CN = {$commonName}
O = CertWatch Test

[v3]
subjectAltName = {$san}
basicConstraints = CA:FALSE
keyUsage = digitalSignature, keyEncipherment
CNF);

        $options = [
            'config' => $configFile,
            'digest_alg' => 'sha256',
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        $key = openssl_pkey_new($options);

        if ($key === false) {
            @unlink($configFile);
            $this->fail('Unable to generate test private key: '.openssl_error_string());
        }

        $csr = openssl_csr_new(['commonName' => $commonName, 'organizationName' => 'CertWatch Test'], $key, $options);

        if ($csr === false) {
            @unlink($configFile);
            $this->fail('Unable to generate test CSR: '.openssl_error_string());
        }

        $cert = openssl_csr_sign($csr, null, $key, $days, $options, $serial ?? random_int(1000, 999999999));

        if ($cert === false) {
            @unlink($configFile);
            $this->fail('Unable to sign test certificate: '.openssl_error_string());
        }

        openssl_x509_export($cert, $pem);
        @unlink($configFile);

        $this->certCache[$cacheKey] = $pem;

        $fingerprint = openssl_x509_fingerprint($cert, 'sha256');

        return ['pem' => $pem, 'key' => '', 'fingerprint' => is_string($fingerprint) ? strtolower($fingerprint) : ''];
    }
}
