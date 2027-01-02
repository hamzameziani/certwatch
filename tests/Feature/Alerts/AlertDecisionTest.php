<?php

namespace Tests\Feature\Alerts;

use App\Contracts\Clock;
use App\Enums\DeliveryState;
use App\Enums\NetworkOutcome;
use App\Enums\NotificationType;
use App\Enums\ObservationOutcome;
use App\Enums\ThresholdRecordState;
use App\Enums\VerificationOutcome;
use App\Jobs\DeliverAlertJob;
use App\Models\AlertDelivery;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\IncidentState;
use App\Models\ThresholdState;
use App\Models\User;
use App\Services\Checks\CheckLifecycleService;
use App\Services\Checks\CheckOutcome;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AlertDecisionTest extends TestCase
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

    /**
     * @param  array<int, int>|null  $thresholds
     */
    private function endpoint(array $prefs = [], array $attributes = []): Endpoint
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $preference = $user->ensureAlertPreference();

        $preference->fill(array_merge([
            'expiry_threshold_days' => [30, 14, 7, 1],
            'incident_alerts_enabled' => true,
            'recovery_alerts_enabled' => true,
        ], $prefs));
        $preference->save();

        return Endpoint::factory()->create(array_merge([
            'user_id' => $user->id,
            'hostname' => 'example.com',
            'port' => 443,
            'enabled' => true,
            'check_interval_minutes' => 60,
        ], $attributes));
    }

    private function verifiedOutcome(int $expiresInSeconds, string $fingerprint = 'a', ?CarbonImmutable $at = null): CheckOutcome
    {
        $at ??= $this->now;

        return new CheckOutcome(
            observedAt: $at,
            contactedIp: '93.184.216.34',
            networkOutcome: NetworkOutcome::Ok,
            verificationOutcome: VerificationOutcome::Verified,
            observationOutcome: ObservationOutcome::Captured,
            leafFingerprintSha256: hash('sha256', $fingerprint),
            subject: 'CN=example.com',
            issuer: 'CN=Test CA',
            serial: 'ABCD',
            sanDnsNames: ['example.com'],
            validFrom: $at->subDays(10),
            validUntil: $at->addSeconds($expiresInSeconds),
            tlsProtocol: 'TLSv1.3',
        );
    }

    private function expiredOutcome(?CarbonImmutable $at = null): CheckOutcome
    {
        $at ??= $this->now;

        return new CheckOutcome(
            observedAt: $at,
            contactedIp: '93.184.216.34',
            networkOutcome: NetworkOutcome::Ok,
            verificationOutcome: VerificationOutcome::Failed,
            observationOutcome: ObservationOutcome::Captured,
            errorCategory: 'verification_failed',
            safeErrorMessage: 'Certificate has expired.',
            leafFingerprintSha256: hash('sha256', 'expired'),
            subject: 'CN=example.com',
            issuer: 'CN=Test CA',
            sanDnsNames: ['example.com'],
            validFrom: $at->subDays(90),
            validUntil: $at->subSecond(),
            tlsProtocol: 'TLSv1.3',
        );
    }

    private function invalidOutcome(?CarbonImmutable $at = null): CheckOutcome
    {
        $at ??= $this->now;

        return new CheckOutcome(
            observedAt: $at,
            contactedIp: '93.184.216.34',
            networkOutcome: NetworkOutcome::Ok,
            verificationOutcome: VerificationOutcome::Failed,
            observationOutcome: ObservationOutcome::Captured,
            errorCategory: 'verification_failed',
            safeErrorMessage: 'Certificate verification failed.',
            leafFingerprintSha256: hash('sha256', 'invalid'),
            subject: 'CN=other.example.com',
            issuer: 'CN=Test CA',
            sanDnsNames: ['other.example.com'],
            validFrom: $at->subDays(1),
            validUntil: $at->addDays(60),
            tlsProtocol: 'TLSv1.3',
        );
    }

    private function notYetValidOutcome(?CarbonImmutable $at = null): CheckOutcome
    {
        $at ??= $this->now;

        return new CheckOutcome(
            observedAt: $at,
            contactedIp: '93.184.216.34',
            networkOutcome: NetworkOutcome::Ok,
            verificationOutcome: VerificationOutcome::Failed,
            observationOutcome: ObservationOutcome::Captured,
            errorCategory: 'verification_failed',
            safeErrorMessage: 'Certificate is not yet valid.',
            leafFingerprintSha256: hash('sha256', 'notyet'),
            subject: 'CN=example.com',
            issuer: 'CN=Test CA',
            sanDnsNames: ['example.com'],
            validFrom: $at->addDay(),
            validUntil: $at->addDays(60),
            tlsProtocol: 'TLSv1.3',
        );
    }

    private function failedOutcome(?CarbonImmutable $at = null, string $category = 'dns_failed', NetworkOutcome $network = NetworkOutcome::DnsFailed): CheckOutcome
    {
        return CheckOutcome::networkFailure($at ?? $this->now, $network, $category, 'The check failed.');
    }

    private function runCheck(Endpoint $endpoint, CheckOutcome $outcome, ?CarbonImmutable $at = null): CheckResult
    {
        $at ??= $this->now;

        $run = CheckRun::factory()->running()->create([
            'endpoint_id' => $endpoint->id,
            'started_at' => $at,
        ]);

        $result = app(CheckLifecycleService::class)->finalizeSuccess($run->id, $outcome, $at);

        $this->assertNotNull($result, 'The check should have been finalized.');

        return $result;
    }

    public function test_only_the_smallest_eligible_threshold_is_sent_and_larger_configured_thresholds_are_superseded(): void
    {
        $endpoint = $this->endpoint();
        $fingerprint = hash('sha256', 'a');

        // 10 days remaining with thresholds [30, 14, 7, 1]: 14 and 30 are crossed; 14 is the most urgent.
        $this->runCheck($endpoint, $this->verifiedOutcome(10 * 86400));

        $deliveries = AlertDelivery::query()->where('endpoint_id', $endpoint->id)->get();
        $this->assertCount(1, $deliveries);
        $delivery = $deliveries->first();
        $this->assertSame(NotificationType::Threshold, $delivery->notification_type);
        $this->assertSame(14, $delivery->threshold_days);
        $this->assertSame(DeliveryState::Pending, $delivery->state);
        $this->assertSame($fingerprint, $delivery->fingerprint);
        $this->assertNotNull($delivery->check_result_id);
        Queue::assertPushed(DeliverAlertJob::class, fn (DeliverAlertJob $job): bool => $job->deliveryId === $delivery->id);

        $states = ThresholdState::query()->where('endpoint_id', $endpoint->id)->pluck('state', 'threshold_days')->all();
        $this->assertSame([
            14 => ThresholdRecordState::Sent,
            30 => ThresholdRecordState::Superseded,
        ], $states);

        // Same certificate, 9 days remaining: 14 was already sent, 7 is not yet crossed, nothing new.
        $this->runCheck($endpoint, $this->verifiedOutcome(9 * 86400));
        $this->assertSame(1, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());

        // Same certificate, 5 days remaining: the next more urgent threshold (7) is sent.
        $this->runCheck($endpoint, $this->verifiedOutcome(5 * 86400));
        $second = AlertDelivery::query()->where('endpoint_id', $endpoint->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame(7, $second->threshold_days);
        $this->assertSame(2, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());

        // Same certificate, 20 hours remaining: threshold 1 is sent.
        $this->runCheck($endpoint, $this->verifiedOutcome(20 * 3600));
        $third = AlertDelivery::query()->where('endpoint_id', $endpoint->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame(1, $third->threshold_days);
        $this->assertSame(3, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());

        // A fourth check within the last hour does not duplicate any threshold.
        $this->runCheck($endpoint, $this->verifiedOutcome(10 * 3600));
        $this->assertSame(3, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());

        $states = ThresholdState::query()->where('endpoint_id', $endpoint->id)->pluck('state', 'threshold_days')->all();
        ksort($states);
        $this->assertSame([
            1 => ThresholdRecordState::Sent,
            7 => ThresholdRecordState::Sent,
            14 => ThresholdRecordState::Sent,
            30 => ThresholdRecordState::Superseded,
        ], $states);
    }

    public function test_threshold_boundary_is_inclusive_at_exactly_n_days_and_not_triggered_one_second_later(): void
    {
        $eligibleEndpoint = $this->endpoint(['expiry_threshold_days' => [7]]);
        $this->runCheck($eligibleEndpoint, $this->verifiedOutcome(7 * 86400));
        $delivery = AlertDelivery::query()->where('endpoint_id', $eligibleEndpoint->id)->first();
        $this->assertNotNull($delivery);
        $this->assertSame(7, $delivery->threshold_days);

        $notEligibleEndpoint = $this->endpoint(['expiry_threshold_days' => [7]]);
        $this->runCheck($notEligibleEndpoint, $this->verifiedOutcome(7 * 86400 + 1));
        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $notEligibleEndpoint->id)->count());
        $this->assertSame(0, ThresholdState::query()->where('endpoint_id', $notEligibleEndpoint->id)->count());
    }

    public function test_threshold_state_is_tracked_per_certificate_fingerprint(): void
    {
        $endpoint = $this->endpoint();
        $this->runCheck($endpoint, $this->verifiedOutcome(10 * 86400, 'cert-a'));
        $this->assertSame(1, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());

        // Certificate renewed (new fingerprint) and again inside 14 days: the new certificate gets its own alert.
        $this->runCheck($endpoint, $this->verifiedOutcome(10 * 86400, 'cert-b'));

        $deliveries = AlertDelivery::query()
            ->where('endpoint_id', $endpoint->id)
            ->where('notification_type', NotificationType::Threshold)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $deliveries);
        $this->assertSame(hash('sha256', 'cert-a'), $deliveries[0]->fingerprint);
        $this->assertSame(hash('sha256', 'cert-b'), $deliveries[1]->fingerprint);
        $this->assertSame(14, $deliveries[1]->threshold_days);

        // The fingerprint change itself also records one certificate-change alert.
        $changes = AlertDelivery::query()
            ->where('endpoint_id', $endpoint->id)
            ->where('notification_type', NotificationType::CertificateChange)
            ->get();
        $this->assertCount(1, $changes);
        $this->assertSame(hash('sha256', 'cert-b'), $changes[0]->fingerprint);

        // Going back to the old certificate does not repeat thresholds already recorded for it,
        // but it is a new observed certificate change compared with the previous result.
        $this->runCheck($endpoint, $this->verifiedOutcome(10 * 86400, 'cert-a'));
        $this->assertSame(2, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Threshold)->count());
        $this->assertSame(2, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::CertificateChange)->count());
    }

    public function test_unverified_or_expired_results_never_trigger_threshold_alerts(): void
    {
        $invalidEndpoint = $this->endpoint();
        $this->runCheck($invalidEndpoint, $this->invalidOutcome());
        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $invalidEndpoint->id)->where('notification_type', NotificationType::Threshold)->count());
        $this->assertSame(0, ThresholdState::query()->where('endpoint_id', $invalidEndpoint->id)->count());

        $expiredEndpoint = $this->endpoint();
        $this->runCheck($expiredEndpoint, $this->expiredOutcome());
        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $expiredEndpoint->id)->where('notification_type', NotificationType::Threshold)->count());
        $this->assertSame(0, ThresholdState::query()->where('endpoint_id', $expiredEndpoint->id)->count());

        $failedEndpoint = $this->endpoint();
        $this->runCheck($failedEndpoint, $this->failedOutcome());
        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $failedEndpoint->id)->where('notification_type', NotificationType::Threshold)->count());
    }

    public function test_empty_threshold_list_disables_expiry_alerts(): void
    {
        $endpoint = $this->endpoint(['expiry_threshold_days' => []]);
        $this->runCheck($endpoint, $this->verifiedOutcome(3600));

        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());
        $this->assertSame(0, ThresholdState::query()->where('endpoint_id', $endpoint->id)->count());
    }

    public function test_incident_opens_once_and_recovery_is_sent_only_after_a_later_verified_healthy_or_expiring_result(): void
    {
        $endpoint = $this->endpoint();

        // 1. Problem opens an incident and sends one incident alert.
        $this->runCheck($endpoint, $this->failedOutcome());

        $incident = IncidentState::query()->where('endpoint_id', $endpoint->id)->firstOrFail();
        $this->assertTrue($incident->currently_open);
        $this->assertSame(1, $incident->generation);
        $this->assertSame('check_failed', $incident->last_problem_category);
        $this->assertNotNull($incident->opened_at);
        $this->assertNull($incident->closed_at);

        $incidentDelivery = AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Incident)->firstOrFail();
        $this->assertSame(1, $incidentDelivery->incident_generation);

        // 2. Another problem does not open a second incident or send another alert.
        $this->runCheck($endpoint, $this->invalidOutcome());
        $this->assertSame(1, IncidentState::query()->where('endpoint_id', $endpoint->id)->firstOrFail()->generation);
        $this->assertSame(1, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Incident)->count());
        $this->assertSame('invalid', IncidentState::query()->where('endpoint_id', $endpoint->id)->firstOrFail()->last_problem_category);

        // 3. A non-recovery result (not yet valid) keeps the incident open.
        $this->runCheck($endpoint, $this->notYetValidOutcome());
        $this->assertTrue(IncidentState::query()->where('endpoint_id', $endpoint->id)->firstOrFail()->currently_open);
        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Recovery)->count());

        // 4. A verified expiring result (verified healthy) closes the incident and sends one recovery.
        $this->runCheck($endpoint, $this->verifiedOutcome(20 * 86400, 'recovered'));

        $incident = IncidentState::query()->where('endpoint_id', $endpoint->id)->firstOrFail();
        $this->assertFalse($incident->currently_open);
        $this->assertNotNull($incident->closed_at);
        $this->assertSame(1, $incident->generation);

        $recovery = AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Recovery)->firstOrFail();
        $this->assertSame(1, $recovery->incident_generation);
        $this->assertSame(1, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Recovery)->count());

        // 5. Staying healthy sends no further recovery.
        $this->runCheck($endpoint, $this->verifiedOutcome(20 * 86400, 'recovered'));
        $this->assertSame(1, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Recovery)->count());

        // 6. A new problem opens a new incident generation.
        $this->runCheck($endpoint, $this->expiredOutcome());
        $incident = IncidentState::query()->where('endpoint_id', $endpoint->id)->firstOrFail();
        $this->assertTrue($incident->currently_open);
        $this->assertSame(2, $incident->generation);
        $this->assertSame(2, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Incident)->count());
        $this->assertSame(2, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Incident)->orderByDesc('id')->firstOrFail()->incident_generation);
    }

    public function test_each_problem_status_opens_an_incident(): void
    {
        $cases = [
            'expired' => fn () => $this->expiredOutcome(),
            'not_yet_valid' => fn () => $this->notYetValidOutcome(),
            'invalid' => fn () => $this->invalidOutcome(),
            'check_failed' => fn () => $this->failedOutcome(),
        ];

        foreach ($cases as $label => $factory) {
            $endpoint = $this->endpoint();
            $this->runCheck($endpoint, $factory());

            $incident = IncidentState::query()->where('endpoint_id', $endpoint->id)->first();
            $this->assertNotNull($incident, "Incident should open for {$label}");
            $this->assertTrue($incident->currently_open, "Incident should be open for {$label}");
            $this->assertSame($label, $incident->last_problem_category);
            $this->assertSame(1, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Incident)->count(), "Incident alert should be created for {$label}");
        }
    }

    public function test_incident_and_recovery_toggles_suppress_only_their_own_email_while_state_still_transitions(): void
    {
        $endpoint = $this->endpoint(['incident_alerts_enabled' => false, 'recovery_alerts_enabled' => true]);

        $this->runCheck($endpoint, $this->failedOutcome());
        $incident = IncidentState::query()->where('endpoint_id', $endpoint->id)->firstOrFail();
        $this->assertTrue($incident->currently_open);
        $this->assertSame(1, $incident->generation);
        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());

        // Recovery is enabled: the later verified result closes the incident and emails the recovery.
        $this->runCheck($endpoint, $this->verifiedOutcome(100 * 86400, 'ok'));
        $this->assertFalse(IncidentState::query()->where('endpoint_id', $endpoint->id)->firstOrFail()->currently_open);
        $this->assertSame(1, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->where('notification_type', NotificationType::Recovery)->count());

        // Recovery disabled: incident still closes without email.
        $silent = $this->endpoint(['incident_alerts_enabled' => true, 'recovery_alerts_enabled' => false]);
        $this->runCheck($silent, $this->failedOutcome());
        $this->assertSame(1, AlertDelivery::query()->where('endpoint_id', $silent->id)->where('notification_type', NotificationType::Incident)->count());

        $this->runCheck($silent, $this->verifiedOutcome(100 * 86400, 'ok'));
        $this->assertFalse(IncidentState::query()->where('endpoint_id', $silent->id)->firstOrFail()->currently_open);
        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $silent->id)->where('notification_type', NotificationType::Recovery)->count());
    }

    public function test_paused_endpoints_do_not_open_incidents(): void
    {
        $endpoint = $this->endpoint([], ['enabled' => false]);

        $this->runCheck($endpoint, $this->failedOutcome());

        $this->assertSame(0, IncidentState::query()->where('endpoint_id', $endpoint->id)->count());
        $this->assertSame(0, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());
    }

    public function test_expired_result_opens_an_incident_but_sends_no_threshold_alert(): void
    {
        $endpoint = $this->endpoint();

        $this->runCheck($endpoint, $this->expiredOutcome());

        $this->assertSame(1, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->count());
        $this->assertSame(NotificationType::Incident, AlertDelivery::query()->where('endpoint_id', $endpoint->id)->firstOrFail()->notification_type);
        $this->assertSame(0, ThresholdState::query()->where('endpoint_id', $endpoint->id)->count());
    }
}
