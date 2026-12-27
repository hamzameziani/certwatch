<?php

namespace Tests\Feature\Operations;

use App\Contracts\Clock;
use App\Enums\CheckRunState;
use App\Enums\DeliveryState;
use App\Enums\NetworkOutcome;
use App\Enums\NotificationType;
use App\Enums\ObservationOutcome;
use App\Enums\ThresholdRecordState;
use App\Enums\VerificationOutcome;
use App\Models\AlertDelivery;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\IncidentState;
use App\Models\ThresholdState;
use App\Models\User;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PruneCommandTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
        $this->app->instance(Clock::class, new FrozenClock($this->now));
    }

    private function user(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    private function makeResult(Endpoint $endpoint, CarbonImmutable $observedAt, array $overrides = []): CheckResult
    {
        $run = CheckRun::factory()->completed()->create([
            'endpoint_id' => $endpoint->id,
            'completed_at' => $observedAt,
            'created_at' => $observedAt,
            'updated_at' => $observedAt,
        ]);

        return CheckResult::factory()->create(array_merge([
            'check_run_id' => $run->id,
            'endpoint_id' => $endpoint->id,
            'observed_at' => $observedAt,
            'created_at' => $observedAt,
            'network_outcome' => NetworkOutcome::Ok,
            'observation_outcome' => ObservationOutcome::Captured,
            'verification_outcome' => VerificationOutcome::Verified,
            'valid_from' => $observedAt->subDays(10),
            'valid_until' => $this->now->addDays(60),
            'leaf_fingerprint_sha256' => str_repeat('b', 64),
        ], $overrides));
    }

    private function delivery(Endpoint $endpoint, User $user, DeliveryState $state, CarbonImmutable $createdAt, array $overrides = []): AlertDelivery
    {
        $delivery = AlertDelivery::factory()->create(array_merge([
            'endpoint_id' => $endpoint->id,
            'user_id' => $user->id,
            'state' => $state,
            'notification_type' => NotificationType::Threshold,
        ], $overrides));

        DB::table('alert_deliveries')->where('id', $delivery->id)->update(['created_at' => $createdAt, 'updated_at' => $createdAt]);

        return $delivery->fresh();
    }

    public function test_prune_enforces_retention_while_preserving_protected_records(): void
    {
        $user = $this->user();
        $endpoint = Endpoint::factory()->create(['user_id' => $user->id]);

        // --- Check results and runs ---
        $latestOld = $this->makeResult($endpoint, $this->now->subDays(200), ['leaf_fingerprint_sha256' => str_repeat('c', 64)]);
        $oldNonLatest = $this->makeResult($endpoint, $this->now->subDays(150), ['leaf_fingerprint_sha256' => str_repeat('d', 64)]);
        $recent = $this->makeResult($endpoint, $this->now->subDays(10), ['leaf_fingerprint_sha256' => str_repeat('e', 64)]);
        $endpoint->update(['latest_check_id' => $latestOld->id, 'last_checked_at' => $latestOld->observed_at]);

        $oldCompletedWithoutResult = CheckRun::factory()->completed()->create([
            'endpoint_id' => $endpoint->id,
            'completed_at' => $this->now->subDays(150),
            'created_at' => $this->now->subDays(150),
        ]);
        $oldFailedWithoutResult = CheckRun::factory()->failed()->create([
            'endpoint_id' => $endpoint->id,
            'completed_at' => $this->now->subDays(150),
            'created_at' => $this->now->subDays(150),
        ]);

        $secondEndpoint = Endpoint::factory()->create(['user_id' => $user->id]);
        $oldActiveRun = CheckRun::factory()->running()->create([
            'endpoint_id' => $secondEndpoint->id,
            'started_at' => $this->now->subDays(150),
            'created_at' => $this->now->subDays(150),
        ]);
        $thirdEndpoint = Endpoint::factory()->create(['user_id' => $user->id]);
        $oldQueuedRun = CheckRun::factory()->create([
            'endpoint_id' => $thirdEndpoint->id,
            'state' => CheckRunState::Queued,
            'queued_at' => $this->now->subDays(150),
            'created_at' => $this->now->subDays(150),
        ]);

        // --- Alert deliveries ---
        $oldSent = $this->delivery($endpoint, $user, DeliveryState::Sent, $this->now->subDays(200));
        $oldFailed = $this->delivery($endpoint, $user, DeliveryState::Failed, $this->now->subDays(200));
        $oldResolvedUnknown = $this->delivery($endpoint, $user, DeliveryState::Unknown, $this->now->subDays(200), ['resolved_at' => $this->now->subDays(190)]);
        $recentSent = $this->delivery($endpoint, $user, DeliveryState::Sent, $this->now->subDays(10));
        $oldPending = $this->delivery($endpoint, $user, DeliveryState::Pending, $this->now->subDays(200));
        $oldSending = $this->delivery($endpoint, $user, DeliveryState::Sending, $this->now->subDays(200), ['reserved_at' => $this->now->subDays(200)]);
        $oldUnresolvedUnknown = $this->delivery($endpoint, $user, DeliveryState::Unknown, $this->now->subDays(200));

        // --- Threshold state ---
        $matchingThreshold = ThresholdState::query()->create([
            'endpoint_id' => $endpoint->id,
            'fingerprint_sha256' => $latestOld->leaf_fingerprint_sha256,
            'threshold_days' => 30,
            'state' => ThresholdRecordState::Sent,
        ]);
        $obsoleteThreshold = ThresholdState::query()->create([
            'endpoint_id' => $endpoint->id,
            'fingerprint_sha256' => str_repeat('f', 64),
            'threshold_days' => 7,
            'state' => ThresholdRecordState::Sent,
        ]);

        // --- Incident state (must be preserved) ---
        $incident = IncidentState::query()->create([
            'endpoint_id' => $endpoint->id,
            'currently_open' => true,
            'generation' => 1,
            'opened_at' => $this->now->subDays(200),
        ]);

        // Dry run reports but deletes nothing.
        $this->artisan('certwatch:prune', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(3, CheckResult::query()->count());
        $this->assertSame(7, AlertDelivery::query()->count());
        $this->assertSame(2, ThresholdState::query()->count());

        $this->artisan('certwatch:prune')->assertSuccessful();

        // Results: the latest result is kept even though it is older than 90 days; recent is kept.
        $this->assertNotNull(CheckResult::query()->find($latestOld->id));
        $this->assertNotNull(CheckResult::query()->find($recent->id));
        $this->assertNull(CheckResult::query()->find($oldNonLatest->id));

        // Runs: old terminal runs without results are pruned; runs that own a preserved result stay.
        $this->assertNull(CheckRun::query()->find($oldCompletedWithoutResult->id));
        $this->assertNull(CheckRun::query()->find($oldFailedWithoutResult->id));
        $this->assertNotNull(CheckRun::query()->find($oldActiveRun->id));
        $this->assertNotNull(CheckRun::query()->find($oldQueuedRun->id));
        $this->assertNotNull(CheckRun::query()->find($latestOld->check_run_id));

        // Deliveries: only old terminal/resolved history is pruned.
        $this->assertNull(AlertDelivery::query()->find($oldSent->id));
        $this->assertNull(AlertDelivery::query()->find($oldFailed->id));
        $this->assertNull(AlertDelivery::query()->find($oldResolvedUnknown->id));
        $this->assertNotNull(AlertDelivery::query()->find($recentSent->id));
        $this->assertNotNull(AlertDelivery::query()->find($oldPending->id));
        $this->assertNotNull(AlertDelivery::query()->find($oldSending->id));
        $this->assertNotNull(AlertDelivery::query()->find($oldUnresolvedUnknown->id));

        // Threshold state: only rows matching the endpoint's latest result fingerprint remain.
        $this->assertNotNull(ThresholdState::query()->find($matchingThreshold->id));
        $this->assertNull(ThresholdState::query()->find($obsoleteThreshold->id));

        // Incident state is preserved.
        $this->assertNotNull(IncidentState::query()->find($incident->id));
        $this->assertTrue(IncidentState::query()->find($incident->id)->currently_open);
    }

    public function test_prune_deletes_all_old_non_latest_results_in_bounded_chunks(): void
    {
        config()->set('certwatch.retention.chunk_size', 1);

        $user = $this->user();
        $endpoint = Endpoint::factory()->create(['user_id' => $user->id]);

        $latest = $this->makeResult($endpoint, $this->now->subDays(200), ['leaf_fingerprint_sha256' => str_repeat('a', 64)]);
        $endpoint->update(['latest_check_id' => $latest->id]);

        $old = [];
        for ($i = 0; $i < 4; $i++) {
            $old[] = $this->makeResult($endpoint, $this->now->subDays(120 + $i), ['leaf_fingerprint_sha256' => str_repeat('b', 64)]);
        }

        $this->artisan('certwatch:prune')->assertSuccessful();

        $this->assertSame(1, CheckResult::query()->count());
        $this->assertNotNull(CheckResult::query()->find($latest->id));

        foreach ($old as $result) {
            $this->assertNull(CheckResult::query()->find($result->id));
        }
    }
}
