<?php

namespace Tests\Feature\Alerts;

use App\Contracts\Clock;
use App\Enums\CheckTrigger;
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
use App\Services\Alerts\AlertDeliveryService;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class AlertDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    private User $user;

    private Endpoint $endpoint;

    private CheckResult $result;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
        $this->app->instance(Clock::class, new FrozenClock($this->now));
        Queue::fake();

        $this->user = User::factory()->create(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $this->endpoint = Endpoint::factory()->create([
            'user_id' => $this->user->id,
            'hostname' => 'example.com',
            'port' => 443,
            'label' => 'Main site',
        ]);

        $run = CheckRun::factory()->completed()->create(['endpoint_id' => $this->endpoint->id, 'trigger' => CheckTrigger::Scheduled]);
        $this->result = CheckResult::factory()->create([
            'check_run_id' => $run->id,
            'endpoint_id' => $this->endpoint->id,
            'observed_at' => $this->now,
            'network_outcome' => NetworkOutcome::Ok,
            'observation_outcome' => ObservationOutcome::Captured,
            'verification_outcome' => VerificationOutcome::Verified,
            'valid_from' => $this->now->subDays(10),
            'valid_until' => $this->now->addDays(10),
            'leaf_fingerprint_sha256' => str_repeat('a', 64),
        ]);
    }

    private function delivery(array $attributes = []): AlertDelivery
    {
        return AlertDelivery::factory()->create(array_merge([
            'user_id' => $this->user->id,
            'endpoint_id' => $this->endpoint->id,
            'check_result_id' => $this->result->id,
            'notification_type' => NotificationType::Threshold,
            'threshold_days' => 14,
            'state' => DeliveryState::Pending,
            'attempt_count' => 0,
        ], $attributes));
    }

    private function service(): AlertDeliveryService
    {
        return app(AlertDeliveryService::class);
    }

    private function fakeMailerThrowing(\Throwable $exception, int $expectedSends = 1): void
    {
        $pending = Mockery::mock(PendingMail::class);
        $pending->shouldReceive('send')->times($expectedSends)->andThrow($exception);

        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->times($expectedSends)->with('owner@example.test')->andReturn($pending);

        Mail::swap($mailer);
    }

    public function test_successful_handoff_marks_delivery_sent_to_transport(): void
    {
        Mail::fake();
        $delivery = $this->delivery();

        $this->service()->process($delivery->id);

        $delivery->refresh();
        $this->assertSame(DeliveryState::Sent, $delivery->state);
        $this->assertTrue($delivery->sent_at->equalTo($this->now));
        $this->assertNull($delivery->reserved_at);
        $this->assertNull($delivery->last_error_safe);
        $this->assertSame(1, $delivery->attempt_count);

        Mail::assertSent(AlertNotification::class, 1);
        Mail::assertSent(AlertNotification::class, fn (AlertNotification $mail): bool => $mail->hasTo('owner@example.test')
            && $mail->hasSubject('[CertWatch] Main site expires within 14 days'));
    }

    public function test_processing_is_idempotent_and_never_sends_twice(): void
    {
        Mail::fake();
        $delivery = $this->delivery();

        $this->service()->process($delivery->id);
        $this->service()->process($delivery->id);
        $this->service()->process($delivery->id);

        Mail::assertSent(AlertNotification::class, 1);
        $this->assertSame(1, $delivery->fresh()->attempt_count);
        $this->assertSame(DeliveryState::Sent, $delivery->fresh()->state);
    }

    public function test_deliver_alert_job_uses_the_service_and_failure_marks_unknown(): void
    {
        Mail::fake();
        $delivery = $this->delivery();

        app()->call([new DeliverAlertJob($delivery->id), 'handle']);
        $this->assertSame(DeliveryState::Sent, $delivery->fresh()->state);

        $sending = $this->delivery(['state' => DeliveryState::Sending, 'attempt_count' => 1, 'reserved_at' => $this->now]);
        $job = new DeliverAlertJob($sending->id);
        $job->failed(new \RuntimeException('worker died'));

        $this->assertSame(DeliveryState::Unknown, $sending->fresh()->state);
        $this->assertStringContainsString('unknown', (string) $sending->fresh()->last_error_safe);
    }

    public function test_definitely_pre_send_connection_failure_retries_with_backoff_then_fails(): void
    {
        $this->fakeMailerThrowing(new TransportException('Connection could not be established with host "127.0.0.1:1025": stream_socket_client(): Unable to connect'), 3);

        $delivery = $this->delivery();

        // Attempt 1 -> back to pending, retryable.
        $this->service()->process($delivery->id);
        $delivery->refresh();
        $this->assertSame(DeliveryState::Pending, $delivery->state);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertNull($delivery->reserved_at);
        $this->assertStringContainsString('before handoff', (string) $delivery->last_error_safe);

        // Attempt 2 -> still pending.
        $this->service()->process($delivery->id);
        $delivery->refresh();
        $this->assertSame(DeliveryState::Pending, $delivery->state);
        $this->assertSame(2, $delivery->attempt_count);

        // Attempt 3 -> max attempts exhausted, failed before handoff.
        $this->service()->process($delivery->id);
        $delivery->refresh();
        $this->assertSame(DeliveryState::Failed, $delivery->state);
        $this->assertSame(3, $delivery->attempt_count);
        $this->assertNull($delivery->sent_at);
        $this->assertStringContainsString('before handoff', (string) $delivery->last_error_safe);

        // A failed delivery is terminal and never auto-retried.
        $this->service()->process($delivery->id);
        $this->assertSame(3, $delivery->fresh()->attempt_count);
        $this->assertSame(DeliveryState::Failed, $delivery->fresh()->state);
    }

    public function test_ambiguous_failure_after_smtp_handoff_becomes_unknown_and_is_never_auto_retried(): void
    {
        $this->fakeMailerThrowing(
            new TransportException('Expected response code "250" but got code "451", with message "451 Temporary failure".'),
            1,
        );

        $delivery = $this->delivery();

        $this->service()->process($delivery->id);

        $delivery->refresh();
        $this->assertSame(DeliveryState::Unknown, $delivery->state);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertNull($delivery->sent_at);
        $this->assertNull($delivery->reserved_at);
        $this->assertNull($delivery->resolved_at);
        $this->assertStringContainsString('handoff', (string) $delivery->last_error_safe);

        // Neither a duplicate job nor a scheduler sweep may auto-retry an unknown delivery.
        $this->service()->process($delivery->id);
        $this->service()->sweepPending($this->now->addHours(2));
        $this->assertSame(DeliveryState::Unknown, $delivery->fresh()->state);
        $this->assertSame(1, $delivery->fresh()->attempt_count);
        Queue::assertNotPushed(DeliverAlertJob::class);
    }

    public function test_stale_sending_deliveries_become_unknown_and_fresh_ones_are_left_alone(): void
    {
        $stale = $this->delivery(['state' => DeliveryState::Sending, 'attempt_count' => 1, 'reserved_at' => $this->now->subSeconds(301)]);
        $noReservation = $this->delivery(['state' => DeliveryState::Sending, 'attempt_count' => 1, 'reserved_at' => null]);
        $fresh = $this->delivery(['state' => DeliveryState::Sending, 'attempt_count' => 1, 'reserved_at' => $this->now->subSeconds(60)]);

        $count = $this->service()->sweepStaleSending($this->now);

        $this->assertSame(2, $count);
        $this->assertSame(DeliveryState::Unknown, $stale->fresh()->state);
        $this->assertSame(DeliveryState::Unknown, $noReservation->fresh()->state);
        $this->assertNull($stale->fresh()->resolved_at);
        $this->assertSame(DeliveryState::Sending, $fresh->fresh()->state);
        $this->assertSame(0, $this->service()->sweepStaleSending($this->now));
    }

    public function test_pending_deliveries_are_redispatched_after_the_grace_window_only(): void
    {
        $old = $this->delivery();
        $recent = $this->delivery();

        DB::table('alert_deliveries')->where('id', $old->id)->update(['created_at' => $this->now->subSeconds(61)]);
        DB::table('alert_deliveries')->where('id', $recent->id)->update(['created_at' => $this->now->subSeconds(30)]);

        $count = $this->service()->sweepPending($this->now);

        $this->assertSame(1, $count);
        Queue::assertPushed(DeliverAlertJob::class, 1);
        Queue::assertPushed(DeliverAlertJob::class, fn (DeliverAlertJob $job): bool => $job->deliveryId === $old->id);
    }

    public function test_manual_resolution_of_unknown_delivery_is_audited_and_does_not_retry(): void
    {
        $delivery = $this->delivery(['state' => DeliveryState::Unknown, 'attempt_count' => 1]);

        $ok = $this->service()->resolveUnknown($delivery->id, $this->user, 'resolve', '  Checked mailbox; no alert arrived.  ');

        $this->assertTrue($ok);
        $delivery->refresh();
        $this->assertSame(DeliveryState::Unknown, $delivery->state);
        $this->assertTrue($delivery->resolved_at->equalTo($this->now));
        $this->assertSame($this->user->id, $delivery->resolved_by);
        $this->assertSame('Checked mailbox; no alert arrived.', $delivery->resolution_note);
        Queue::assertNotPushed(DeliverAlertJob::class);

        // A resolved unknown delivery can never be resolved or retried again.
        $this->assertFalse($this->service()->resolveUnknown($delivery->id, $this->user, 'retry', 'Again'));
        $this->assertSame(DeliveryState::Unknown, $delivery->fresh()->state);
        Queue::assertNotPushed(DeliverAlertJob::class);
    }

    public function test_manual_retry_resets_the_delivery_and_dispatches_a_new_job_with_a_duplicate_warning(): void
    {
        $delivery = $this->delivery(['state' => DeliveryState::Unknown, 'attempt_count' => 2, 'last_error_safe' => 'Unknown outcome.']);

        $ok = $this->service()->resolveUnknown($delivery->id, $this->user, 'retry', 'Confirmed missing in mail logs; safe to resend.');

        $this->assertTrue($ok);
        $delivery->refresh();
        $this->assertSame(DeliveryState::Pending, $delivery->state);
        $this->assertSame(0, $delivery->attempt_count);
        $this->assertNull($delivery->reserved_at);
        $this->assertTrue($delivery->resolved_at->equalTo($this->now));
        $this->assertSame($this->user->id, $delivery->resolved_by);
        $this->assertSame('Confirmed missing in mail logs; safe to resend.', $delivery->resolution_note);
        $this->assertStringContainsString('duplicate', (string) $delivery->last_error_safe);

        Queue::assertPushed(DeliverAlertJob::class, fn (DeliverAlertJob $job): bool => $job->deliveryId === $delivery->id);

        // It is now a normal pending delivery that can be processed again.
        Mail::fake();
        $this->service()->process($delivery->id);
        $this->assertSame(DeliveryState::Sent, $delivery->fresh()->state);
        $this->assertSame(1, $delivery->fresh()->attempt_count);
        // The audit trail of the manual resolution is preserved.
        $this->assertNotNull($delivery->fresh()->resolved_at);
        $this->assertSame($this->user->id, $delivery->fresh()->resolved_by);
    }

    public function test_non_owners_and_non_unknown_deliveries_cannot_be_resolved(): void
    {
        $other = User::factory()->create(['email' => 'other@example.test', 'email_verified_at' => now()]);

        $unknown = $this->delivery(['state' => DeliveryState::Unknown]);
        $this->assertFalse($this->service()->resolveUnknown($unknown->id, $other, 'resolve', null));
        $this->assertFalse($this->service()->resolveUnknown($unknown->id, $other, 'retry', null));
        $unknown->refresh();
        $this->assertSame(DeliveryState::Unknown, $unknown->state);
        $this->assertNull($unknown->resolved_at);
        $this->assertNull($unknown->resolved_by);

        $pending = $this->delivery(['state' => DeliveryState::Pending]);
        $this->assertFalse($this->service()->resolveUnknown($pending->id, $this->user, 'resolve', null));
        $this->assertNull($pending->fresh()->resolved_at);

        $sent = $this->delivery(['state' => DeliveryState::Sent, 'sent_at' => $this->now]);
        $this->assertFalse($this->service()->resolveUnknown($sent->id, $this->user, 'resolve', null));
        $this->assertNull($sent->fresh()->resolved_at);

        $this->assertFalse($this->service()->resolveUnknown(999999, $this->user, 'resolve', null));
    }

    public function test_alert_email_renders_honest_content_for_every_notification_type(): void
    {
        foreach ([
            NotificationType::Threshold->value => ['threshold_days' => 14, 'headline' => 'Certificate expires within 14 days'],
            NotificationType::Incident->value => ['threshold_days' => null, 'headline' => 'Certificate incident opened'],
            NotificationType::Recovery->value => ['threshold_days' => null, 'headline' => 'Certificate monitoring recovered'],
        ] as $type => $expected) {
            $delivery = $this->delivery([
                'notification_type' => NotificationType::from($type),
                'threshold_days' => $expected['threshold_days'],
                'state' => DeliveryState::Pending,
            ]);

            $mail = new AlertNotification($delivery->load(['user', 'endpoint', 'checkResult']));

            $html = $mail->render();
            $text = view('emails.alert-text', $mail->buildViewData())->render();
            $subject = $mail->envelope()->subject;

            $this->assertStringContainsString($expected['headline'], $html, $type);
            $this->assertStringContainsString('example.com', $html, $type);
            $this->assertStringContainsString('UTC', $html, $type);
            $this->assertStringContainsString('does not check revocation', $html, $type);
            $this->assertStringContainsString('SMTP acceptance is not proof of inbox delivery', $html, $type);
            $this->assertStringContainsString('CertWatch alert', $text, $type);
            $this->assertStringContainsString($expected['headline'], $text, $type);
            $this->assertStringContainsString('Main site', $subject, $type);
        }
    }
}
