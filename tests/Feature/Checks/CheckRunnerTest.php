<?php

namespace Tests\Feature\Checks;

use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Exceptions\ResolutionException;
use App\Models\Endpoint;
use App\Services\Checks\CheckRunner;
use App\Services\Network\AddressClassifier;
use App\Services\Tls\CertificateMetadata;
use App\Services\Tls\CertificateMetadataExtractor;
use App\Services\Tls\TlsHandshakeResult;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use RuntimeException;
use Tests\Support\CertFixtures;
use Tests\Support\FakeAddressResolver;
use Tests\Support\FakeTlsHandshaker;
use Tests\TestCase;

class CheckRunnerTest extends TestCase
{
    use CertFixtures;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
    }

    private function endpoint(string $hostname = 'example.com', int $port = 443): Endpoint
    {
        return new Endpoint(['hostname' => $hostname, 'port' => $port, 'enabled' => true, 'check_interval_minutes' => 60]);
    }

    private function runner(FakeAddressResolver $resolver, FakeTlsHandshaker $handshaker): CheckRunner
    {
        return new CheckRunner(
            $resolver,
            new AddressClassifier,
            $handshaker,
            new CertificateMetadataExtractor,
            new FrozenClock($this->now),
        );
    }

    public function test_verified_leaf_is_observed_and_verified_on_the_same_pinned_ip(): void
    {
        $cert = $this->makeCertificate();
        $resolver = new FakeAddressResolver(['93.184.216.34']);
        $handshaker = new FakeTlsHandshaker([
            'observation' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.3'),
            'verified' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.3'),
        ]);

        $outcome = $this->runner($resolver, $handshaker)->run($this->endpoint());

        $this->assertSame($this->now, $outcome->observedAt);
        $this->assertSame('93.184.216.34', $outcome->contactedIp);
        $this->assertSame(NetworkOutcome::Ok, $outcome->networkOutcome);
        $this->assertSame(ObservationOutcome::Captured, $outcome->observationOutcome);
        $this->assertSame(VerificationOutcome::Verified, $outcome->verificationOutcome);
        $this->assertSame($cert['fingerprint'], $outcome->leafFingerprintSha256);
        $this->assertSame('TLSv1.3', $outcome->tlsProtocol);
        $this->assertNull($outcome->errorCategory);
        $this->assertSame(['example.com', 'www.example.com'], $outcome->sanDnsNames);
        $this->assertStringContainsString('CN=example.com', (string) $outcome->subject);
        $this->assertNotNull($outcome->validFrom);
        $this->assertNotNull($outcome->validUntil);
        $this->assertTrue($outcome->validFrom->lessThan($outcome->validUntil));

        // Both handshakes use the original hostname and the same pinned IP.
        $this->assertCount(2, $handshaker->calls);
        $this->assertSame('93.184.216.34', $handshaker->calls[0]['ip']);
        $this->assertSame('93.184.216.34', $handshaker->calls[1]['ip']);
        $this->assertSame('example.com', $handshaker->calls[0]['hostname']);
        $this->assertSame('example.com', $handshaker->calls[1]['hostname']);
        $this->assertFalse($handshaker->calls[0]['verifyPeer']);
        $this->assertTrue($handshaker->calls[1]['verifyPeer']);
        $this->assertSame(['example.com'], $resolver->calls);
    }

    public function test_pinned_ip_and_original_hostname_are_used_for_sni_when_first_address_is_ipv6(): void
    {
        $cert = $this->makeCertificate('ipv6.example.com', 90, ['ipv6.example.com']);
        $resolver = new FakeAddressResolver(['2606:4700:4700::1111', '104.16.0.1']);
        $handshaker = new FakeTlsHandshaker([
            'observation' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.3'),
            'verified' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.3'),
        ]);

        $outcome = $this->runner($resolver, $handshaker)->run($this->endpoint('ipv6.example.com', 8443));

        $this->assertSame('2606:4700:4700::1111', $outcome->contactedIp);
        $this->assertSame(8443, $handshaker->calls[0]['port']);
        $this->assertSame('ipv6.example.com', $handshaker->calls[0]['hostname']);
        $this->assertSame(VerificationOutcome::Verified, $outcome->verificationOutcome);
    }

    public function test_mixed_public_and_private_answers_fail_closed_without_connecting(): void
    {
        $resolver = new FakeAddressResolver(['93.184.216.34', '10.0.0.5']);
        $handshaker = new FakeTlsHandshaker;

        $outcome = $this->runner($resolver, $handshaker)->run($this->endpoint());

        $this->assertSame(NetworkOutcome::Blocked, $outcome->networkOutcome);
        $this->assertSame('unsafe_destination', $outcome->errorCategory);
        $this->assertSame(ObservationOutcome::NotAttempted, $outcome->observationOutcome);
        $this->assertSame(VerificationOutcome::NotAttempted, $outcome->verificationOutcome);
        $this->assertSame([], $handshaker->calls, 'No handshake may be attempted when any resolved address is non-public.');
        $this->assertNull($outcome->contactedIp);
    }

    public function test_loopback_and_link_local_answers_are_blocked(): void
    {
        foreach ([['127.0.0.1'], ['169.254.169.254'], ['::1'], ['fe80::1'], ['::ffff:127.0.0.1']] as $answer) {
            $handshaker = new FakeTlsHandshaker;
            $outcome = $this->runner(new FakeAddressResolver($answer), $handshaker)->run($this->endpoint());

            $this->assertSame(NetworkOutcome::Blocked, $outcome->networkOutcome, 'Failed for '.$answer[0]);
            $this->assertSame([], $handshaker->calls);
        }
    }

    public function test_dns_failure_is_recorded_as_dns_failed(): void
    {
        $handshaker = new FakeTlsHandshaker;
        $outcome = $this->runner(new FakeAddressResolver(new ResolutionException('dns_failed', 'No records.')), $handshaker)->run($this->endpoint());

        $this->assertSame(NetworkOutcome::DnsFailed, $outcome->networkOutcome);
        $this->assertSame('dns_failed', $outcome->errorCategory);
        $this->assertSame(ObservationOutcome::NotAttempted, $outcome->observationOutcome);
        $this->assertSame(VerificationOutcome::NotAttempted, $outcome->verificationOutcome);
        $this->assertSame([], $handshaker->calls);
    }

    public function test_empty_answer_is_recorded_as_dns_failed(): void
    {
        $outcome = $this->runner(new FakeAddressResolver([]), new FakeTlsHandshaker)->run($this->endpoint());

        $this->assertSame(NetworkOutcome::DnsFailed, $outcome->networkOutcome);
        $this->assertSame('dns_failed', $outcome->errorCategory);
    }

    public function test_verification_failure_keeps_observed_certificate_details(): void
    {
        $cert = $this->makeCertificate();
        $handshaker = new FakeTlsHandshaker([
            'observation' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.3'),
            'verified' => TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_VERIFICATION_FAILED, 'Certificate verification failed.', true),
        ]);

        $outcome = $this->runner(new FakeAddressResolver, $handshaker)->run($this->endpoint());

        $this->assertSame(NetworkOutcome::Ok, $outcome->networkOutcome);
        $this->assertSame(ObservationOutcome::Captured, $outcome->observationOutcome);
        $this->assertSame(VerificationOutcome::Failed, $outcome->verificationOutcome);
        $this->assertSame('verification_failed', $outcome->errorCategory);
        $this->assertSame($cert['fingerprint'], $outcome->leafFingerprintSha256);
        $this->assertNotNull($outcome->validUntil);
    }

    public function test_mismatched_handshake_certificates_are_inconsistent_and_never_verified(): void
    {
        $certA = $this->makeCertificate('a.example.com', 90, ['a.example.com'], 111);
        $certB = $this->makeCertificate('b.example.com', 90, ['b.example.com'], 222);
        $this->assertNotSame($certA['fingerprint'], $certB['fingerprint']);

        $handshaker = new FakeTlsHandshaker([
            'observation' => TlsHandshakeResult::success($certA['pem'], 'TLSv1.3'),
            'verified' => TlsHandshakeResult::success($certB['pem'], 'TLSv1.3'),
        ]);

        $outcome = $this->runner(new FakeAddressResolver, $handshaker)->run($this->endpoint());

        $this->assertSame(NetworkOutcome::Ok, $outcome->networkOutcome);
        $this->assertSame(ObservationOutcome::Inconsistent, $outcome->observationOutcome);
        $this->assertSame(VerificationOutcome::Indeterminate, $outcome->verificationOutcome);
        $this->assertSame('fingerprint_mismatch', $outcome->errorCategory);
        $this->assertNull($outcome->leafFingerprintSha256);
        $this->assertSame([], $outcome->sanDnsNames);
    }

    public function test_verified_handshake_without_captured_certificate_is_indeterminate(): void
    {
        $cert = $this->makeCertificate();
        $handshaker = new FakeTlsHandshaker([
            'observation' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.3'),
            'verified' => TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_NO_PEER_CERTIFICATE, 'No peer certificate.', true),
        ]);

        $outcome = $this->runner(new FakeAddressResolver, $handshaker)->run($this->endpoint());

        $this->assertSame(NetworkOutcome::Ok, $outcome->networkOutcome);
        $this->assertSame(ObservationOutcome::Captured, $outcome->observationOutcome);
        $this->assertSame(VerificationOutcome::Indeterminate, $outcome->verificationOutcome);
        $this->assertSame('no_peer_certificate', $outcome->errorCategory);
    }

    public function test_observation_can_be_disabled_and_only_verified_handshake_is_used(): void
    {
        config()->set('certwatch.tls.allow_unverified_observation', false);
        $cert = $this->makeCertificate();
        $handshaker = new FakeTlsHandshaker([
            'verified' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.2'),
        ]);

        $outcome = $this->runner(new FakeAddressResolver, $handshaker)->run($this->endpoint());

        $this->assertCount(1, $handshaker->calls);
        $this->assertTrue($handshaker->calls[0]['verifyPeer']);
        $this->assertSame(ObservationOutcome::Captured, $outcome->observationOutcome);
        $this->assertSame(VerificationOutcome::Verified, $outcome->verificationOutcome);
        $this->assertSame($cert['fingerprint'], $outcome->leafFingerprintSha256);
        $this->assertSame('TLSv1.2', $outcome->tlsProtocol);
    }

    public function test_timeout_on_both_handshakes_is_recorded_as_timeout(): void
    {
        $handshaker = new FakeTlsHandshaker([
            'observation' => TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_TIMEOUT, 'Timed out.'),
            'verified' => TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_TIMEOUT, 'Timed out.'),
        ]);

        $outcome = $this->runner(new FakeAddressResolver, $handshaker)->run($this->endpoint());

        $this->assertSame(NetworkOutcome::Timeout, $outcome->networkOutcome);
        $this->assertSame('timeout', $outcome->errorCategory);
        $this->assertSame(ObservationOutcome::Failed, $outcome->observationOutcome);
        $this->assertSame(VerificationOutcome::NotAttempted, $outcome->verificationOutcome);
        $this->assertSame('93.184.216.34', $outcome->contactedIp);
    }

    public function test_connection_refused_is_recorded_as_connect_failed(): void
    {
        $handshaker = new FakeTlsHandshaker([
            'observation' => TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_CONNECT_FAILED, 'Refused.'),
            'verified' => TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_CONNECT_FAILED, 'Refused.'),
        ]);

        $outcome = $this->runner(new FakeAddressResolver, $handshaker)->run($this->endpoint());

        $this->assertSame(NetworkOutcome::ConnectFailed, $outcome->networkOutcome);
        $this->assertSame('connect_failed', $outcome->errorCategory);
    }

    public function test_tls_handshake_error_after_tcp_connect_is_recorded_as_tls_error(): void
    {
        $handshaker = new FakeTlsHandshaker([
            'observation' => TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_TLS_HANDSHAKE_FAILED, 'Handshake failed.', true),
            'verified' => TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_TLS_HANDSHAKE_FAILED, 'Handshake failed.', true),
        ]);

        $outcome = $this->runner(new FakeAddressResolver, $handshaker)->run($this->endpoint());

        $this->assertSame(NetworkOutcome::Ok, $outcome->networkOutcome);
        $this->assertSame(ObservationOutcome::Failed, $outcome->observationOutcome);
        $this->assertSame(VerificationOutcome::Indeterminate, $outcome->verificationOutcome);
        $this->assertSame('tls_handshake_failed', $outcome->errorCategory);
    }

    public function test_unexpected_handshaker_exception_becomes_internal_failure(): void
    {
        $handshaker = new FakeTlsHandshaker([
            'observation' => new RuntimeException('boom'),
        ]);

        $outcome = $this->runner(new FakeAddressResolver, $handshaker)->run($this->endpoint());

        $this->assertSame(NetworkOutcome::Internal, $outcome->networkOutcome);
        $this->assertSame('internal_error', $outcome->errorCategory);
        $this->assertSame('93.184.216.34', $outcome->contactedIp);
        $this->assertSame(ObservationOutcome::NotAttempted, $outcome->observationOutcome);
        $this->assertSame(VerificationOutcome::NotAttempted, $outcome->verificationOutcome);
    }

    public function test_verified_handshake_with_incoherent_dates_is_not_verified(): void
    {
        $cert = $this->makeCertificate();
        $handshaker = new FakeTlsHandshaker([
            'observation' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.3'),
            'verified' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.3'),
        ]);

        $extractor = new class extends CertificateMetadataExtractor
        {
            public function extract(string $pem): ?CertificateMetadata
            {
                $meta = parent::extract($pem);

                return $meta === null ? null : new CertificateMetadata(
                    fingerprintSha256: $meta->fingerprintSha256,
                    subject: $meta->subject,
                    issuer: $meta->issuer,
                    serial: $meta->serial,
                    sanDnsNames: $meta->sanDnsNames,
                    validFrom: $meta->validUntil,
                    validUntil: $meta->validFrom,
                );
            }
        };

        $runner = new CheckRunner(
            new FakeAddressResolver,
            new AddressClassifier,
            $handshaker,
            $extractor,
            new FrozenClock($this->now),
        );

        $outcome = $runner->run($this->endpoint());

        $this->assertSame(VerificationOutcome::Indeterminate, $outcome->verificationOutcome);
        $this->assertSame('incoherent_metadata', $outcome->errorCategory);
    }
}
