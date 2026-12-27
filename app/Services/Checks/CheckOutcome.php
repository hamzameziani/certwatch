<?php

namespace App\Services\Checks;

use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use Carbon\CarbonImmutable;

/**
 * Immutable outcome of performing one check against an endpoint.
 */
final readonly class CheckOutcome
{
    /**
     * @param  list<string>  $sanDnsNames
     * @param  array<string, mixed>|null  $chainDetails
     */
    public function __construct(
        public CarbonImmutable $observedAt,
        public ?string $contactedIp,
        public NetworkOutcome $networkOutcome,
        public VerificationOutcome $verificationOutcome,
        public ObservationOutcome $observationOutcome,
        public ?string $errorCategory = null,
        public ?string $safeErrorMessage = null,
        public ?string $leafFingerprintSha256 = null,
        public ?string $subject = null,
        public ?string $issuer = null,
        public ?string $serial = null,
        public array $sanDnsNames = [],
        public ?CarbonImmutable $validFrom = null,
        public ?CarbonImmutable $validUntil = null,
        public ?string $tlsProtocol = null,
        public ?array $chainDetails = null,
    ) {}

    public static function networkFailure(CarbonImmutable $observedAt, NetworkOutcome $network, string $category, string $message): self
    {
        return new self(
            observedAt: $observedAt,
            contactedIp: null,
            networkOutcome: $network,
            verificationOutcome: VerificationOutcome::NotAttempted,
            observationOutcome: ObservationOutcome::NotAttempted,
            errorCategory: $category,
            safeErrorMessage: mb_substr($message, 0, 480),
        );
    }

    public function withContactedIp(?string $ip): self
    {
        return new self(
            observedAt: $this->observedAt,
            contactedIp: $ip,
            networkOutcome: $this->networkOutcome,
            verificationOutcome: $this->verificationOutcome,
            observationOutcome: $this->observationOutcome,
            errorCategory: $this->errorCategory,
            safeErrorMessage: $this->safeErrorMessage,
            leafFingerprintSha256: $this->leafFingerprintSha256,
            subject: $this->subject,
            issuer: $this->issuer,
            serial: $this->serial,
            sanDnsNames: $this->sanDnsNames,
            validFrom: $this->validFrom,
            validUntil: $this->validUntil,
            tlsProtocol: $this->tlsProtocol,
            chainDetails: $this->chainDetails,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toResultAttributes(int $checkRunId, int $endpointId): array
    {
        return [
            'check_run_id' => $checkRunId,
            'endpoint_id' => $endpointId,
            'observed_at' => $this->observedAt,
            'contacted_ip' => $this->contactedIp,
            'network_outcome' => $this->networkOutcome->value,
            'verification_outcome' => $this->verificationOutcome->value,
            'observation_outcome' => $this->observationOutcome->value,
            'error_category' => $this->errorCategory,
            'safe_error_message' => $this->safeErrorMessage !== null ? mb_substr($this->safeErrorMessage, 0, 480) : null,
            'leaf_fingerprint_sha256' => $this->leafFingerprintSha256,
            'subject' => $this->subject,
            'issuer' => $this->issuer,
            'serial' => $this->serial,
            'san_dns_names' => $this->sanDnsNames,
            'valid_from' => $this->validFrom,
            'valid_until' => $this->validUntil,
            'tls_protocol' => $this->tlsProtocol,
            'chain_details' => $this->chainDetails,
            'created_at' => $this->observedAt,
        ];
    }
}
