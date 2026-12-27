<?php

namespace App\Services\Tls;

use Carbon\CarbonImmutable;

/**
 * Leaf certificate metadata extracted from a captured PEM certificate.
 */
final readonly class CertificateMetadata
{
    /**
     * @param  list<string>  $sanDnsNames
     */
    public function __construct(
        public string $fingerprintSha256,
        public ?string $subject,
        public ?string $issuer,
        public ?string $serial,
        public array $sanDnsNames,
        public ?CarbonImmutable $validFrom,
        public ?CarbonImmutable $validUntil,
    ) {}

    public function hasCoherentDates(): bool
    {
        return $this->validFrom !== null
            && $this->validUntil !== null
            && $this->validFrom->lessThanOrEqualTo($this->validUntil);
    }
}
