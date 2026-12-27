<?php

namespace App\Services\Checks;

use App\Contracts\AddressResolver;
use App\Contracts\Clock;
use App\Contracts\TlsHandshaker;
use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Exceptions\ResolutionException;
use App\Models\Endpoint;
use App\Services\Network\AddressClassifier;
use App\Services\Tls\CertificateMetadata;
use App\Services\Tls\CertificateMetadataExtractor;
use App\Services\Tls\TlsHandshakeResult;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Performs the network/TLS portion of a check without touching the database.
 *
 * Pipeline: resolve -> fail-closed classify every address -> pin one address ->
 * unverified observation handshake -> independent verified handshake against the
 * same pinned IP and original hostname -> compare evidence.
 */
class CheckRunner
{
    public function __construct(
        private readonly AddressResolver $resolver,
        private readonly AddressClassifier $classifier,
        private readonly TlsHandshaker $handshaker,
        private readonly CertificateMetadataExtractor $extractor,
        private readonly Clock $clock,
    ) {}

    public function run(Endpoint $endpoint): CheckOutcome
    {
        $observedAt = $this->clock->now();
        $hostname = $endpoint->hostname;
        $port = $endpoint->port;

        try {
            $addresses = $this->resolver->resolve($hostname);
        } catch (ResolutionException $e) {
            return CheckOutcome::networkFailure($observedAt, NetworkOutcome::DnsFailed, 'dns_failed', $e->getMessage());
        } catch (Throwable) {
            return CheckOutcome::networkFailure($observedAt, NetworkOutcome::DnsFailed, 'dns_failed', 'DNS resolution failed.');
        }

        if ($addresses === []) {
            return CheckOutcome::networkFailure($observedAt, NetworkOutcome::DnsFailed, 'dns_failed', 'No addresses were returned for this hostname.');
        }

        // Fail closed: reject the entire answer set if any address is non-public.
        foreach ($addresses as $address) {
            $reason = $this->classifier->classify($address);

            if ($reason !== 'public') {
                return CheckOutcome::networkFailure(
                    $observedAt,
                    NetworkOutcome::Blocked,
                    'unsafe_destination',
                    'Destination resolves to a non-public address ('.$reason.').',
                );
            }
        }

        // Pin the first approved address for the entire check; never re-resolve.
        $pinnedIp = $addresses[0];
        $timeout = (float) config('certwatch.timeouts.tls', 10);

        try {
            $observation = null;

            if ((bool) config('certwatch.tls.allow_unverified_observation', true)) {
                $observation = $this->handshaker->handshake($pinnedIp, $port, $hostname, false, $timeout);
            }

            $verified = $this->handshaker->handshake($pinnedIp, $port, $hostname, true, $timeout);
        } catch (Throwable) {
            return CheckOutcome::networkFailure($observedAt, NetworkOutcome::Internal, 'internal_error', 'The check could not be completed.')
                ->withContactedIp($pinnedIp);
        }

        return $this->interpret($observedAt, $pinnedIp, $observation, $verified);
    }

    private function interpret(
        CarbonImmutable $observedAt,
        string $pinnedIp,
        ?TlsHandshakeResult $observation,
        TlsHandshakeResult $verified,
    ): CheckOutcome {
        $obsMeta = $this->metadataFor($observation);
        $verMeta = $this->metadataFor($verified);

        $obsCaptured = $obsMeta !== null;
        $verCaptured = $verMeta !== null;

        $inconsistent = $obsCaptured && $verCaptured && $obsMeta->fingerprintSha256 !== $verMeta->fingerprintSha256;

        $meta = $obsCaptured ? $obsMeta : $verMeta;

        // Observation outcome.
        if ($inconsistent) {
            $observationOutcome = ObservationOutcome::Inconsistent;
        } elseif ($obsCaptured || $verCaptured) {
            $observationOutcome = ObservationOutcome::Captured;
        } elseif ($observation !== null) {
            $observationOutcome = ObservationOutcome::Failed;
        } else {
            $observationOutcome = ObservationOutcome::NotAttempted;
        }

        // Network outcome.
        $anyConnected = ($observation !== null && $observation->connected) || $verified->connected;

        if ($anyConnected) {
            $networkOutcome = NetworkOutcome::Ok;
        } else {
            $networkOutcome = match ($verified->errorCategory) {
                TlsHandshakeResult::ERROR_TIMEOUT => NetworkOutcome::Timeout,
                TlsHandshakeResult::ERROR_CONNECT_FAILED => NetworkOutcome::ConnectFailed,
                TlsHandshakeResult::ERROR_INTERNAL => NetworkOutcome::Internal,
                default => $verified->errorCategory === null ? NetworkOutcome::Internal : NetworkOutcome::TlsError,
            };
        }

        // Verification outcome.
        if ($inconsistent) {
            $verificationOutcome = VerificationOutcome::Indeterminate;
        } elseif ($verified->capturedCertificate() && $verMeta !== null) {
            $verificationOutcome = VerificationOutcome::Verified;
        } elseif ($verified->errorCategory === TlsHandshakeResult::ERROR_VERIFICATION_FAILED) {
            $verificationOutcome = VerificationOutcome::Failed;
        } elseif (! $obsCaptured && ! $verified->connected) {
            $verificationOutcome = VerificationOutcome::NotAttempted;
        } else {
            $verificationOutcome = VerificationOutcome::Indeterminate;
        }

        // Error details.
        $errorCategory = null;
        $errorMessage = null;

        if ($inconsistent) {
            $errorCategory = 'fingerprint_mismatch';
            $errorMessage = 'The observation and verification handshakes returned different certificates.';
        } elseif ($verificationOutcome === VerificationOutcome::Verified) {
            $errorCategory = null;
            $errorMessage = null;
        } elseif ($verified->errorCategory !== null) {
            $errorCategory = $verified->errorCategory;
            $errorMessage = $verified->errorMessage;
        } elseif ($observation?->errorCategory !== null) {
            $errorCategory = $observation->errorCategory;
            $errorMessage = $observation->errorMessage;
        } elseif ($verificationOutcome === VerificationOutcome::Indeterminate) {
            $errorCategory = 'indeterminate';
            $errorMessage = 'The certificate could not be reliably verified.';
        }

        if ($verificationOutcome === VerificationOutcome::Verified && $meta !== null && ! $meta->hasCoherentDates()) {
            $verificationOutcome = VerificationOutcome::Indeterminate;
            $errorCategory = 'incoherent_metadata';
            $errorMessage = 'The captured certificate has incomplete or incoherent validity dates.';
        }

        $protocol = $verified->tlsProtocol ?? $observation?->tlsProtocol;

        return new CheckOutcome(
            observedAt: $observedAt,
            contactedIp: $pinnedIp,
            networkOutcome: $networkOutcome,
            verificationOutcome: $verificationOutcome,
            observationOutcome: $observationOutcome,
            errorCategory: $errorCategory,
            safeErrorMessage: $errorMessage,
            leafFingerprintSha256: $inconsistent ? null : $meta?->fingerprintSha256,
            subject: $inconsistent ? null : $meta?->subject,
            issuer: $inconsistent ? null : $meta?->issuer,
            serial: $inconsistent ? null : $meta?->serial,
            sanDnsNames: $inconsistent || $meta === null ? [] : $meta->sanDnsNames,
            validFrom: $inconsistent ? null : $meta?->validFrom,
            validUntil: $inconsistent ? null : $meta?->validUntil,
            tlsProtocol: $protocol,
            chainDetails: null,
        );
    }

    private function metadataFor(?TlsHandshakeResult $result): ?CertificateMetadata
    {
        if ($result === null || ! $result->capturedCertificate()) {
            return null;
        }

        return $this->extractor->extract($result->peerCertificatePem);
    }
}
