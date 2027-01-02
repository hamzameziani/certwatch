<?php

namespace Tests\Feature;

use App\Contracts\Clock;
use App\Enums\DeliveryState;
use App\Enums\NetworkOutcome;
use App\Enums\NotificationType;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Jobs\DeliverAlertJob;
use App\Mail\AlertNotification;
use App\Models\AlertDelivery;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\User;
use App\Services\Checks\CheckLifecycleService;
use App\Services\Checks\CheckOutcome;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CertificateChangeTrackingTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
        $this->app->instance(Clock::class, new FrozenClock($this->now));
        Queue::fake();
    }

    private function endpoint(bool $changeAlerts = true): Endpoint
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $prefs = $user->ensureAlertPreference();
        $prefs->certificate_change_alerts_enabled = $changeAlerts;
        $prefs->save();

        return Endpoint::factory()->create([
            'user_id' => $user->id,
            'label' => 'Example API',
            'hostname' => 'example.com',
            'port' => 443,
            'enabled' => true,
            'check_interval_minutes' => 60,
        ]);
    }

    private function outcome(?string $fingerprint, ?CarbonImmutable $validUntil = null, bool $verified = true, ?CarbonImmutable $observedAt = null): CheckOutcome
    {
        $observedAt ??= $this->now;

        if ($fingerprint === null) {
            return new CheckOutcome(
                observedAt: $observedAt,
                contactedIp: '93.184.216.34',
                networkOutcome: NetworkOutcome::Ok,
                verificationOutcome: VerificationOutcome::Failed,
                observationOutcome: ObservationOutcome::Failed,
                errorCategory: 'tls_failed',
                safeErrorMessage: 'TLS handshake failed before a certificate could be captured.',
                tlsProtocol: null,
            );
        }

        return new CheckOutcome(
            observedAt: $observedAt,
            contactedIp: '93.184.216.34',
            networkOutcome: NetworkOutcome::Ok,
            verificationOutcome: $verified ? VerificationOutcome::Verified : VerificationOutcome::Failed,
            observationOutcome: ObservationOutcome::Captured,
            errorCategory: $verified ? null : 'verification_failed',
            safeErrorMessage: $verified ? null : 'Certificate hostname did not match.',
            leafFingerprintSha256: hash('sha256', $fingerprint),
            subject: 'CN=example.com',
            issuer: 'CN=Test CA',
            serial: 'ABCD',
            sanDnsNames: ['example.com'],
            validFrom: $observedAt->subDays(10),
            validUntil: $validUntil ?? $observedAt->addDays(60),
            tlsProtocol: 'TLSv1.3',
        );
    }

    private function runCheck(Endpoint $endpoint, CheckOutcome $outcome, ?CarbonImmutable $at = null): CheckResult
    {
        $at ??= $this->now;

        $run = CheckRun::factory()->running()->create([
            'endpoint_id' => $endpoint->id,
            'scheduled_for' => $at,
            'queued_at' => $at,
            'started_at' => $at,
        ]);

        $result = app(CheckLifecycleService::class)->finalizeSuccess($run->id, $outcome, $at);

        $this->assertNotNull($result);

        return $result;
    }

    /**
     * @return Collection<int, AlertDelivery>
     */
    private function changeDeliveries(Endpoint $endpoint)
    {
        return AlertDelivery::query()
            ->where('endpoint_id', $endpoint->id)
            ->where('notification_type', NotificationType::CertificateChange)
            ->orderBy('id')
            ->get();
    }

    public function test_fingerprint_changes_are_recorded_and_the_first_observation_is_not_a_change(): void
    {
        $endpoint = $this->endpoint();

        $first = $this->runCheck($endpoint, $this->outcome('cert-a'));
        $this->assertFalse($first->certificate_changed);
        $this->assertNull($first->previous_leaf_fingerprint_sha256);
        $this->assertCount(0, $this->changeDeliveries($endpoint));

        $same = $this->runCheck($endpoint, $this->outcome('cert-a'), $this->now->addHour());
        $this->assertFalse($same->certificate_changed);
        $this->assertNull($same->previous_leaf_fingerprint_sha256);
        $this->assertCount(0, $this->changeDeliveries($endpoint));

        $changed = $this->runCheck($endpoint, $this->outcome('cert-b'), $this->now->addHours(2));
        $this->assertTrue($changed->certificate_changed);
        $this->assertSame(hash('sha256', 'cert-a'), $changed->previous_leaf_fingerprint_sha256);
        $this->assertSame(hash('sha256', 'cert-b'), $changed->leaf_fingerprint_sha256);

        $deliveries = $this->changeDeliveries($endpoint);
        $this->assertCount(1, $deliveries);
        $delivery = $deliveries->first();
        $this->assertSame($changed->id, $delivery->check_result_id);
        $this->assertSame(hash('sha256', 'cert-b'), $delivery->fingerprint);
        $this->assertSame(DeliveryState::Pending, $delivery->state);
        $this->assertSame($endpoint->user_id, $delivery->user_id);
        Queue::assertPushed(DeliverAlertJob::class, fn (DeliverAlertJob $job): bool => $job->deliveryId === $delivery->id);

        // Observing the same new certificate again does not create another change alert.
        $again = $this->runCheck($endpoint, $this->outcome('cert-b'), $this->now->addHours(3));
        $this->assertFalse($again->certificate_changed);
        $this->assertCount(1, $this->changeDeliveries($endpoint));
    }

    public function test_certificate_change_alert_can_be_disabled_while_changes_are_still_recorded(): void
    {
        $endpoint = $this->endpoint(changeAlerts: false);

        $this->runCheck($endpoint, $this->outcome('cert-a'));
        $changed = $this->runCheck($endpoint, $this->outcome('cert-b'), $this->now->addHour());

        $this->assertTrue($changed->certificate_changed);
        $this->assertSame(hash('sha256', 'cert-a'), $changed->previous_leaf_fingerprint_sha256);
        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());
    }

    public function test_failed_checks_without_a_certificate_do_not_reset_the_comparison_baseline(): void
    {
        $endpoint = $this->endpoint();

        $this->runCheck($endpoint, $this->outcome('cert-a'));

        $failed = $this->runCheck($endpoint, $this->outcome(null), $this->now->addHour());
        $this->assertFalse($failed->certificate_changed);
        $this->assertNull($failed->previous_leaf_fingerprint_sha256);
        $this->assertNull($failed->leaf_fingerprint_sha256);

        $sameAgain = $this->runCheck($endpoint, $this->outcome('cert-a'), $this->now->addHours(2));
        $this->assertFalse($sameAgain->certificate_changed);
        $this->assertCount(0, $this->changeDeliveries($endpoint));

        $changed = $this->runCheck($endpoint, $this->outcome('cert-b'), $this->now->addHours(3));
        $this->assertTrue($changed->certificate_changed);
        $this->assertSame(hash('sha256', 'cert-a'), $changed->previous_leaf_fingerprint_sha256);
        $this->assertCount(1, $this->changeDeliveries($endpoint));
    }

    public function test_observed_change_is_recorded_even_when_the_new_certificate_fails_verification(): void
    {
        $endpoint = $this->endpoint();

        $this->runCheck($endpoint, $this->outcome('cert-a'));
        $changed = $this->runCheck($endpoint, $this->outcome('cert-b', verified: false), $this->now->addHour());

        $this->assertTrue($changed->certificate_changed);
        $this->assertSame(hash('sha256', 'cert-a'), $changed->previous_leaf_fingerprint_sha256);
        $this->assertSame(VerificationOutcome::Failed, $changed->verification_outcome);

        $deliveries = $this->changeDeliveries($endpoint);
        $this->assertCount(1, $deliveries);
        $this->assertSame(hash('sha256', 'cert-b'), $deliveries[0]->fingerprint);
    }

    public function test_paused_endpoint_records_changes_without_sending_change_alerts(): void
    {
        $endpoint = $this->endpoint();

        $this->runCheck($endpoint, $this->outcome('cert-a'));

        // Pause while a check is already in flight; the completed result is still stored.
        $endpoint->update(['enabled' => false]);

        $changed = $this->runCheck($endpoint, $this->outcome('cert-b'), $this->now->addHour());

        $this->assertTrue($changed->certificate_changed);
        $this->assertSame(hash('sha256', 'cert-a'), $changed->previous_leaf_fingerprint_sha256);
        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());
    }

    public function test_older_result_finalized_late_is_not_compared_against_a_newer_observation(): void
    {
        $endpoint = $this->endpoint();

        $newer = $this->runCheck($endpoint, $this->outcome('cert-b', observedAt: $this->now), $this->now);
        $older = $this->runCheck($endpoint, $this->outcome('cert-a', observedAt: $this->now->subHour()), $this->now);

        $this->assertFalse($newer->certificate_changed);
        $this->assertFalse($older->certificate_changed);
        $this->assertNull($older->previous_leaf_fingerprint_sha256);
        $this->assertSame($newer->id, $endpoint->fresh()->latest_check_id);
        $this->assertCount(0, $this->changeDeliveries($endpoint));
    }

    public function test_certificate_change_email_names_both_fingerprints(): void
    {
        $endpoint = $this->endpoint();

        $this->runCheck($endpoint, $this->outcome('cert-a'));
        $changed = $this->runCheck($endpoint, $this->outcome('cert-b'), $this->now->addHour());

        $delivery = AlertDelivery::query()
            ->where('endpoint_id', $endpoint->id)
            ->where('notification_type', NotificationType::CertificateChange)
            ->firstOrFail();

        $mail = new AlertNotification($delivery->load(['endpoint', 'checkResult', 'user']));

        $this->assertSame('[CertWatch] Certificate changed for Example API', $mail->envelope()->subject);

        $html = $mail->render();
        $this->assertStringContainsString('Certificate presented by the endpoint changed', $html);
        $this->assertStringContainsString($changed->leaf_fingerprint_sha256, $html);
        $this->assertStringContainsString(hash('sha256', 'cert-a'), $html);
        $this->assertStringContainsString('Previous fingerprint', $html);
    }
}
