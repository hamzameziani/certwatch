<?php

namespace Tests\Feature\Checks;

use App\Contracts\AddressResolver;
use App\Contracts\Clock;
use App\Contracts\TlsHandshaker;
use App\Enums\CheckRunState;
use App\Enums\CheckTrigger;
use App\Enums\DeliveryState;
use App\Enums\EndpointStatus;
use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Jobs\DeliverAlertJob;
use App\Jobs\RunCheckJob;
use App\Models\AlertDelivery;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\User;
use App\Services\Checks\CheckLifecycleService;
use App\Services\Checks\CheckOutcome;
use App\Services\Checks\CheckRunner;
use App\Services\Endpoints\EndpointService;
use App\Services\Network\AddressClassifier;
use App\Services\Status\StatusEngine;
use App\Services\Tls\CertificateMetadataExtractor;
use App\Services\Tls\TlsHandshakeResult;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\CertFixtures;
use Tests\Support\FakeAddressResolver;
use Tests\Support\FakeTlsHandshaker;
use Tests\TestCase;

class CheckLifecycleTest extends TestCase
{
    use CertFixtures;
    use RefreshDatabase;

    private CarbonImmutable $now;

    private FrozenClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
        $this->clock = new FrozenClock($this->now);
        $this->app->instance(Clock::class, $this->clock);
        Queue::fake();
    }

    private function endpoint(array $attributes = []): Endpoint
    {
        return Endpoint::factory()->create(array_merge([
            'enabled' => true,
            'next_check_at' => $this->now->subMinute(),
            'check_interval_minutes' => 60,
        ], $attributes));
    }

    private function outcome(array $overrides = []): CheckOutcome
    {
        return new CheckOutcome(...array_merge([
            'observedAt' => $this->now,
            'contactedIp' => '93.184.216.34',
            'networkOutcome' => NetworkOutcome::Ok,
            'verificationOutcome' => VerificationOutcome::Verified,
            'observationOutcome' => ObservationOutcome::Captured,
            'leafFingerprintSha256' => hash('sha256', 'leaf'),
            'subject' => 'CN=example.com',
            'issuer' => 'CN=Test CA',
            'serial' => 'ABCD',
            'sanDnsNames' => ['example.com'],
            'validFrom' => $this->now->subDays(5),
            'validUntil' => $this->now->addDays(60),
            'tlsProtocol' => 'TLSv1.3',
        ], $overrides));
    }

    public function test_scheduler_reserves_only_due_enabled_endpoints_without_active_runs(): void
    {
        $due = $this->endpoint();
        $dueSoon = $this->endpoint(['next_check_at' => $this->now]);
        $future = $this->endpoint(['next_check_at' => $this->now->addMinute()]);
        $paused = $this->endpoint(['enabled' => false, 'next_check_at' => $this->now->subHour()]);
        $busy = $this->endpoint();
        CheckRun::factory()->for($busy)->create(['state' => CheckRunState::Queued, 'queued_at' => $this->now]);

        $lifecycle = app(CheckLifecycleService::class);
        $runs = $lifecycle->reserveScheduled($this->now);

        $this->assertCount(2, $runs);
        $this->assertEqualsCanonicalizing([$due->id, $dueSoon->id], $runs->pluck('endpoint_id')->all());

        foreach ($runs as $run) {
            $this->assertSame(CheckRunState::Queued, $run->state);
            $this->assertSame(CheckTrigger::Scheduled, $run->trigger);
            $this->assertTrue($run->queued_at->equalTo($this->now));
            $this->assertSame(0, $run->attempt_count);
            Queue::assertPushed(RunCheckJob::class, fn (RunCheckJob $job): bool => $job->runId === $run->id);
        }

        // next_check_at is moved forward by the interval; paused/future/busy untouched.
        $this->assertTrue($due->fresh()->next_check_at->equalTo($this->now->addMinutes(60)));
        $this->assertTrue($dueSoon->fresh()->next_check_at->equalTo($this->now->addMinutes(60)));
        $this->assertTrue($future->fresh()->next_check_at->equalTo($this->now->addMinute()));
        $this->assertTrue($paused->fresh()->next_check_at->equalTo($this->now->subHour()));
        $this->assertSame(1, $busy->checkRuns()->count());

        // Running again in the same minute does not create duplicates.
        $this->assertCount(0, $lifecycle->reserveScheduled($this->now));
    }

    public function test_scheduler_respects_batch_limit_and_orders_by_next_check_at(): void
    {
        $later = $this->endpoint(['next_check_at' => $this->now->subMinutes(5)]);
        $earlier = $this->endpoint(['next_check_at' => $this->now->subMinutes(30)]);

        $runs = app(CheckLifecycleService::class)->reserveScheduled($this->now, 1);

        $this->assertCount(1, $runs);
        $this->assertSame($earlier->id, $runs->first()->endpoint_id);
        $this->assertSame(0, $later->checkRuns()->count());
    }

    public function test_claim_run_sets_running_and_lease_prevents_double_claim(): void
    {
        $run = CheckRun::factory()->create(['state' => CheckRunState::Queued, 'queued_at' => $this->now]);
        $lifecycle = app(CheckLifecycleService::class);

        $claimed = $lifecycle->claimRun($run->id, $this->now);

        $this->assertNotNull($claimed);
        $this->assertSame(CheckRunState::Running, $claimed->state);
        $this->assertSame(1, $claimed->attempt_count);
        $this->assertTrue($claimed->started_at->equalTo($this->now));

        // A second worker cannot claim a run whose lease is still valid.
        $this->assertNull($lifecycle->claimRun($run->id, $this->now->addSeconds(60)));

        // After the lease expires the run can be reclaimed.
        $reclaimed = $lifecycle->claimRun($run->id, $this->now->addSeconds(121));
        $this->assertNotNull($reclaimed);
        $this->assertSame(2, $reclaimed->attempt_count);
    }

    public function test_claim_run_refuses_terminal_runs_and_exhausted_attempts(): void
    {
        $lifecycle = app(CheckLifecycleService::class);
        $completed = CheckRun::factory()->completed()->create();
        $this->assertNull($lifecycle->claimRun($completed->id, $this->now));

        $failed = CheckRun::factory()->failed()->create();
        $this->assertNull($lifecycle->claimRun($failed->id, $this->now));

        $exhausted = CheckRun::factory()->create([
            'state' => CheckRunState::Queued,
            'attempt_count' => (int) config('certwatch.max_check_attempts', 3),
        ]);
        $this->assertNull($lifecycle->claimRun($exhausted->id, $this->now));
    }

    public function test_finalize_success_creates_exactly_one_immutable_result_and_updates_projection(): void
    {
        $endpoint = $this->endpoint();
        $run = CheckRun::factory()->create(['endpoint_id' => $endpoint->id, 'state' => CheckRunState::Running, 'started_at' => $this->now, 'attempt_count' => 1]);
        $lifecycle = app(CheckLifecycleService::class);

        $result = $lifecycle->finalizeSuccess($run->id, $this->outcome(), $this->now);

        $this->assertNotNull($result);
        $this->assertSame(1, CheckResult::query()->where('check_run_id', $run->id)->count());
        $this->assertSame(CheckRunState::Completed, $run->fresh()->state);
        $this->assertTrue($run->fresh()->completed_at->equalTo($this->now));

        $fresh = $endpoint->fresh();
        $this->assertSame($result->id, $fresh->latest_check_id);
        $this->assertTrue($fresh->last_checked_at->equalTo($this->now));
        $this->assertTrue($fresh->next_check_at->equalTo($this->now->addMinutes(60)), 'A completed check advances next_check_at by the interval.');

        $this->assertSame(EndpointStatus::Healthy, app(StatusEngine::class)->evaluate($fresh, $result, [30, 14, 7, 1], $this->now)->status);

        // A duplicate finalization (e.g. a redelivered job) must be a no-op.
        $second = $lifecycle->finalizeSuccess($run->id, $this->outcome(['validUntil' => $this->now->addDays(5)]), $this->now);
        $this->assertNull($second);
        $this->assertSame(1, CheckResult::query()->where('check_run_id', $run->id)->count());

        // A queued run that was never claimed cannot be finalized.
        $queued = CheckRun::factory()->create(['endpoint_id' => $endpoint->id, 'state' => CheckRunState::Queued]);
        $this->assertNull($lifecycle->finalizeSuccess($queued->id, $this->outcome(), $this->now));
        $this->assertSame(0, CheckResult::query()->where('check_run_id', $queued->id)->count());
    }

    public function test_failures_are_persisted_as_completed_runs_with_one_result(): void
    {
        $endpoint = $this->endpoint();
        $run = CheckRun::factory()->running()->create(['endpoint_id' => $endpoint->id]);
        $lifecycle = app(CheckLifecycleService::class);

        $result = $lifecycle->finalizeSuccess($run->id, CheckOutcome::networkFailure(
            $this->now,
            NetworkOutcome::DnsFailed,
            'dns_failed',
            'DNS lookup failed.',
        ), $this->now);

        $this->assertNotNull($result);
        $this->assertSame(CheckRunState::Completed, $run->fresh()->state);
        $this->assertSame('dns_failed', $run->fresh()->error_category);
        $this->assertSame(NetworkOutcome::DnsFailed, $result->network_outcome);
        $this->assertSame($result->id, $endpoint->fresh()->latest_check_id);
        $this->assertSame(EndpointStatus::CheckFailed, app(StatusEngine::class)->evaluate($endpoint->fresh(), $result, [30, 14, 7, 1], $this->now)->status);
    }

    public function test_finalize_internal_failure_marks_run_completed_with_check_failed_result(): void
    {
        $endpoint = $this->endpoint();
        $run = CheckRun::factory()->running()->create(['endpoint_id' => $endpoint->id]);
        $lifecycle = app(CheckLifecycleService::class);

        $result = $lifecycle->finalizeInternalFailure($run->id, 'Worker crashed.', $this->now);

        $this->assertNotNull($result);
        $this->assertSame(NetworkOutcome::Internal, $result->network_outcome);
        $this->assertSame('internal_error', $result->error_category);
        $this->assertSame(CheckRunState::Completed, $run->fresh()->state);
        $this->assertSame(1, CheckResult::query()->count());

        // Idempotent.
        $this->assertNull($lifecycle->finalizeInternalFailure($run->id, 'Again.', $this->now));
        $this->assertSame(1, CheckResult::query()->count());
    }

    public function test_older_result_never_replaces_a_newer_projection(): void
    {
        $endpoint = $this->endpoint();
        $lifecycle = app(CheckLifecycleService::class);

        // First run produces the newest projection.
        $newerRun = CheckRun::factory()->running()->create(['endpoint_id' => $endpoint->id]);
        $newer = $lifecycle->finalizeSuccess($newerRun->id, $this->outcome(['observedAt' => $this->now]), $this->now);

        // A later-completing run with an older observed_at must not replace the projection.
        $olderRun = CheckRun::factory()->running()->create(['endpoint_id' => $endpoint->id]);
        $older = $lifecycle->finalizeSuccess($olderRun->id, $this->outcome(['observedAt' => $this->now->subMinutes(10), 'validUntil' => $this->now->addDays(2)]), $this->now);

        $this->assertNotNull($older);
        // Both results exist as immutable history, but the projection keeps the newest observed_at.
        $this->assertSame(2, CheckResult::query()->where('endpoint_id', $endpoint->id)->count());
        $this->assertSame($newer->id, $endpoint->fresh()->latest_check_id);
        $this->assertTrue($endpoint->fresh()->last_checked_at->equalTo($this->now));
        $this->assertTrue($endpoint->fresh()->next_check_at->equalTo($this->now->addMinutes(60)), 'An older result must not move the schedule backwards or forwards.');
    }

    public function test_completed_check_never_moves_a_later_schedule_backwards(): void
    {
        $endpoint = $this->endpoint([
            'check_interval_minutes' => 60,
            'next_check_at' => $this->now->addHours(5),
        ]);
        $run = CheckRun::factory()->running()->create(['endpoint_id' => $endpoint->id]);

        app(CheckLifecycleService::class)->finalizeSuccess($run->id, $this->outcome(['observedAt' => $this->now]), $this->now);

        // observed_at + 60 minutes is earlier than the existing next_check_at, so
        // the later schedule (for example a reservation under a longer interval) wins.
        $fresh = $endpoint->fresh();
        $this->assertTrue($fresh->last_checked_at->equalTo($this->now));
        $this->assertTrue($fresh->next_check_at->equalTo($this->now->addHours(5)));
    }

    public function test_deleting_endpoint_abandons_active_runs_without_result_and_cascades_history(): void
    {
        $user = User::factory()->create();
        $endpoint = $this->endpoint(['user_id' => $user->id]);
        $completed = CheckRun::factory()->completed()->create(['endpoint_id' => $endpoint->id]);
        $result = CheckResult::factory()->create(['check_run_id' => $completed->id, 'endpoint_id' => $endpoint->id]);
        $endpoint->update(['latest_check_id' => $result->id, 'last_checked_at' => $this->now]);
        $active = CheckRun::factory()->running()->create(['endpoint_id' => $endpoint->id]);

        app(EndpointService::class)->delete($endpoint->fresh());

        $this->assertNull(Endpoint::query()->find($endpoint->id));
        $this->assertNull(CheckRun::query()->find($completed->id));
        $this->assertNull(CheckResult::query()->find($result->id));
        $this->assertNull(CheckRun::query()->find($active->id));
        $this->assertSame(0, CheckResult::query()->count());
    }

    public function test_run_check_job_completes_a_queued_run_end_to_end_with_fake_network(): void
    {
        $cert = $this->makeCertificate();
        $this->app->instance(AddressResolver::class, new FakeAddressResolver(['93.184.216.34']));
        $this->app->instance(TlsHandshaker::class, new FakeTlsHandshaker([
            'observation' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.3'),
            'verified' => TlsHandshakeResult::success($cert['pem'], 'TLSv1.3'),
        ]));

        $endpoint = $this->endpoint(['hostname' => 'example.com']);
        $run = CheckRun::factory()->create(['endpoint_id' => $endpoint->id, 'state' => CheckRunState::Queued, 'queued_at' => $this->now]);

        app()->call([new RunCheckJob($run->id), 'handle']);

        $run->refresh();
        $this->assertSame(CheckRunState::Completed, $run->state);
        $this->assertSame(1, $run->attempt_count);

        $result = CheckResult::query()->where('check_run_id', $run->id)->firstOrFail();
        $this->assertSame(VerificationOutcome::Verified, $result->verification_outcome);
        $this->assertSame(ObservationOutcome::Captured, $result->observation_outcome);
        $this->assertSame(NetworkOutcome::Ok, $result->network_outcome);
        $this->assertSame($cert['fingerprint'], $result->leaf_fingerprint_sha256);
        $this->assertSame($result->id, $endpoint->fresh()->latest_check_id);
    }

    public function test_run_check_job_releases_for_retry_then_finalizes_internal_failure(): void
    {
        $this->app->instance(AddressResolver::class, new FakeAddressResolver(['93.184.216.34']));
        $crashingRunner = new class(new FakeAddressResolver(['93.184.216.34']), new AddressClassifier, new FakeTlsHandshaker, new CertificateMetadataExtractor, $this->clock) extends CheckRunner
        {
            public function run(Endpoint $endpoint): CheckOutcome
            {
                throw new RuntimeException('Simulated runner crash.');
            }
        };
        $this->app->instance(CheckRunner::class, $crashingRunner);

        $endpoint = $this->endpoint();
        $run = CheckRun::factory()->create(['endpoint_id' => $endpoint->id, 'state' => CheckRunState::Queued, 'queued_at' => $this->now]);

        // Attempt 1 of 3: exception during the check releases the run back to queued.
        app()->call([new RunCheckJob($run->id), 'handle']);
        $run->refresh();
        $this->assertSame(CheckRunState::Queued, $run->state);
        $this->assertSame(1, $run->attempt_count);
        $this->assertSame('internal_error', $run->error_category);
        $this->assertSame(0, CheckResult::query()->count());

        // Attempt 2.
        app()->call([new RunCheckJob($run->id), 'handle']);
        $this->assertSame(CheckRunState::Queued, $run->fresh()->state);
        $this->assertSame(2, $run->fresh()->attempt_count);

        // Attempt 3 exhausts attempts: one completed run with an internal-failure result.
        app()->call([new RunCheckJob($run->id), 'handle']);
        $run->refresh();
        $this->assertSame(CheckRunState::Completed, $run->state);
        $this->assertSame(3, $run->attempt_count);
        $this->assertSame(1, CheckResult::query()->where('check_run_id', $run->id)->count());
        $this->assertSame(NetworkOutcome::Internal, CheckResult::query()->firstOrFail()->network_outcome);
    }

    public function test_recover_runs_requeues_stale_claims_and_fails_exhausted_ones(): void
    {
        $lifecycle = app(CheckLifecycleService::class);

        $recoverable = CheckRun::factory()->create([
            'state' => CheckRunState::Running,
            'started_at' => $this->now->subSeconds(300),
            'attempt_count' => 1,
        ]);
        $exhausted = CheckRun::factory()->create([
            'state' => CheckRunState::Running,
            'started_at' => $this->now->subSeconds(300),
            'attempt_count' => (int) config('certwatch.max_check_attempts', 3),
        ]);
        $undispatched = CheckRun::factory()->create([
            'state' => CheckRunState::Queued,
            'queued_at' => $this->now->subSeconds(300),
        ]);
        $freshRunning = CheckRun::factory()->create([
            'state' => CheckRunState::Running,
            'started_at' => $this->now->subSeconds(10),
            'attempt_count' => 1,
        ]);

        $stats = $lifecycle->recoverRuns($this->now);

        $this->assertSame(1, $stats['recovered']);
        $this->assertSame(1, $stats['failed']);
        $this->assertSame(1, $stats['redispatched']);

        $this->assertSame(CheckRunState::Queued, $recoverable->fresh()->state);
        $this->assertSame('worker_lost', $recoverable->fresh()->error_category);

        $this->assertSame(CheckRunState::Completed, $exhausted->fresh()->state);
        $this->assertSame(1, CheckResult::query()->where('check_run_id', $exhausted->id)->count());

        $this->assertSame(CheckRunState::Running, $freshRunning->fresh()->state);
        Queue::assertPushed(RunCheckJob::class, 2);
        Queue::assertPushed(RunCheckJob::class, fn (RunCheckJob $job): bool => $job->runId === $recoverable->id);
        Queue::assertPushed(RunCheckJob::class, fn (RunCheckJob $job): bool => $job->runId === $undispatched->id);
    }

    public function test_schedule_command_reserves_due_runs_and_records_heartbeat(): void
    {
        Cache::flush();
        $endpoint = $this->endpoint();

        $this->artisan('certwatch:schedule')->assertSuccessful();

        $this->assertSame(1, $endpoint->checkRuns()->where('state', CheckRunState::Queued)->count());
        $this->assertSame($this->now->toIso8601String(), Cache::get('certwatch:scheduler:last_tick'));
        Queue::assertPushed(RunCheckJob::class);
    }

    public function test_schedule_command_redispatches_pending_alert_deliveries_after_grace(): void
    {
        $delivery = AlertDelivery::factory()->create([
            'state' => DeliveryState::Pending,
            'created_at' => $this->now->subSeconds(300),
        ]);

        $this->artisan('certwatch:schedule')->assertSuccessful();

        Queue::assertPushed(DeliverAlertJob::class, fn (DeliverAlertJob $job): bool => $job->deliveryId === $delivery->id);
    }
}
