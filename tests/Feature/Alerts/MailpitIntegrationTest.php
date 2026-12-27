<?php

namespace Tests\Feature\Alerts;

use App\Contracts\Clock;
use App\Enums\CheckTrigger;
use App\Enums\DeliveryState;
use App\Enums\NetworkOutcome;
use App\Enums\NotificationType;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Models\AlertDelivery;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\User;
use App\Services\Alerts\AlertDeliveryService;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Optional integration check against a local Mailpit instance.
 *
 * Skipped automatically when nothing is listening on 127.0.0.1:1025. This is the
 * only test that performs real SMTP I/O; it always talks to loopback Mailpit,
 * never the public internet.
 */
class MailpitIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $socket = @fsockopen('127.0.0.1', 1025, $errno, $errstr, 0.5);

        if ($socket === false) {
            $this->markTestSkipped('Mailpit SMTP is not listening on 127.0.0.1:1025.');
        }

        fclose($socket);

        $this->app->instance(Clock::class, new FrozenClock(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC')));

        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp.transport', 'smtp');
        config()->set('mail.mailers.smtp.scheme', null);
        config()->set('mail.mailers.smtp.host', '127.0.0.1');
        config()->set('mail.mailers.smtp.port', 1025);
        config()->set('mail.mailers.smtp.username', null);
        config()->set('mail.mailers.smtp.password', null);
        config()->set('mail.mailers.smtp.timeout', 5);
        config()->set('mail.from.address', 'alerts@certwatch.local');
        config()->set('mail.from.name', 'CertWatch');
    }

    public function test_alert_is_handed_off_to_mailpit_over_real_smtp_and_recorded_as_sent(): void
    {
        $recipient = 'certwatch-test-'.Str::lower(Str::random(10)).'@example.test';
        $user = User::factory()->create(['email' => $recipient, 'email_verified_at' => now()]);
        $endpoint = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'example.com', 'port' => 443, 'label' => 'Mailpit check']);

        $run = CheckRun::factory()->completed()->create(['endpoint_id' => $endpoint->id, 'trigger' => CheckTrigger::Scheduled]);
        $result = CheckResult::factory()->create([
            'check_run_id' => $run->id,
            'endpoint_id' => $endpoint->id,
            'observed_at' => now(),
            'network_outcome' => NetworkOutcome::Ok,
            'observation_outcome' => ObservationOutcome::Captured,
            'verification_outcome' => VerificationOutcome::Verified,
            'valid_from' => now()->subDays(10),
            'valid_until' => now()->addDays(10),
            'leaf_fingerprint_sha256' => str_repeat('a', 64),
        ]);

        $delivery = AlertDelivery::factory()->create([
            'user_id' => $user->id,
            'endpoint_id' => $endpoint->id,
            'check_result_id' => $result->id,
            'notification_type' => NotificationType::Threshold,
            'threshold_days' => 14,
            'state' => DeliveryState::Pending,
            'attempt_count' => 0,
        ]);

        app(AlertDeliveryService::class)->process($delivery->id);

        $delivery->refresh();
        $this->assertSame(DeliveryState::Sent, $delivery->state, 'Mailpit should accept the message; error: '.$delivery->last_error_safe);
        $this->assertNotNull($delivery->sent_at);

        // Confirm through the Mailpit HTTP API that the message really arrived.
        try {
            $response = Http::timeout(3)->get('http://127.0.0.1:8025/api/v1/messages');
        } catch (\Throwable $e) {
            $this->markTestSkipped('Mailpit API is not reachable: '.$e->getMessage());
        }

        if (! $response->successful()) {
            $this->markTestSkipped('Mailpit API returned HTTP '.$response->status());
        }

        $message = collect($response->json('messages') ?? [])->first(
            fn (array $m): bool => collect($m['To'] ?? [])->contains(
                fn (array $to): bool => strcasecmp((string) ($to['Address'] ?? ''), $recipient) === 0,
            ),
        );

        $this->assertNotNull($message, 'Mailpit should contain the message addressed to '.$recipient);
        $this->assertStringContainsString('Mailpit check expires within 14 days', (string) $message['Subject']);
    }
}
