<?php

namespace Tests\Feature\Checks;

use App\Contracts\Clock;
use App\Enums\CheckRunState;
use App\Enums\CheckTrigger;
use App\Jobs\RunCheckJob;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\User;
use App\Services\Checks\ManualCheckOutcome;
use App\Services\Checks\ManualCheckService;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class ManualCheckTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
        $this->app->instance(Clock::class, new FrozenClock($this->now));
        Queue::fake();
        RateLimiter::clear('certwatch:manual-check:user:1');
        $this->user = User::factory()->create(['email_verified_at' => now()]);
    }

    private function endpoint(array $attributes = []): Endpoint
    {
        return Endpoint::factory()->create(array_merge(['user_id' => $this->user->id], $attributes));
    }

    private function service(): ManualCheckService
    {
        return app(ManualCheckService::class);
    }

    private function completeActiveRun(Endpoint $endpoint): void
    {
        $endpoint->checkRuns()->whereIn('state', ['queued', 'running'])->update([
            'state' => CheckRunState::Completed->value,
            'completed_at' => $this->now,
        ]);
    }

    public function test_request_creates_one_manual_run_and_dispatches_a_job(): void
    {
        $endpoint = $this->endpoint();

        $outcome = $this->service()->request($endpoint, $this->user);

        $this->assertSame(ManualCheckOutcome::STATUS_QUEUED, $outcome->status);
        $this->assertNotNull($outcome->runId);

        $run = CheckRun::query()->findOrFail($outcome->runId);
        $this->assertSame(CheckTrigger::Manual, $run->trigger);
        $this->assertSame($this->user->id, $run->requested_by);
        $this->assertSame($endpoint->id, $run->endpoint_id);
        $this->assertSame(CheckRunState::Queued, $run->state);
        $this->assertSame(0, $run->attempt_count);
        Queue::assertPushed(RunCheckJob::class, fn (RunCheckJob $job): bool => $job->runId === $run->id);
    }

    public function test_active_run_is_reused_without_creating_a_duplicate_or_consuming_quota(): void
    {
        $endpoint = $this->endpoint();
        $first = $this->service()->request($endpoint, $this->user);

        $second = $this->service()->request($endpoint->fresh(), $this->user);
        $this->assertSame(ManualCheckOutcome::STATUS_ALREADY_ACTIVE, $second->status);
        $this->assertSame($first->runId, $second->runId);
        $this->assertSame(1, $endpoint->checkRuns()->count());

        // The active check finished; the repeated request did not consume quota, so two more
        // accepted checks fit within the per-endpoint limit of 2 per minute.
        $this->completeActiveRun($endpoint);
        $third = $this->service()->request($endpoint->fresh(), $this->user);
        $this->assertSame(ManualCheckOutcome::STATUS_QUEUED, $third->status);

        $this->completeActiveRun($endpoint);
        $fourth = $this->service()->request($endpoint->fresh(), $this->user);
        $this->assertSame(ManualCheckOutcome::STATUS_RATE_LIMITED, $fourth->status);
        $this->assertGreaterThan(0, $fourth->retryAfterSeconds);
        $this->assertSame(2, $endpoint->checkRuns()->count());
    }

    public function test_running_active_run_is_also_reused(): void
    {
        $endpoint = $this->endpoint();
        CheckRun::factory()->running()->create(['endpoint_id' => $endpoint->id]);

        $outcome = $this->service()->request($endpoint, $this->user);

        $this->assertSame(ManualCheckOutcome::STATUS_ALREADY_ACTIVE, $outcome->status);
        $this->assertSame(1, $endpoint->checkRuns()->count());
        Queue::assertNothingPushed();
    }

    public function test_per_user_rate_limit_applies_across_endpoints(): void
    {
        $endpoints = [];
        for ($i = 0; $i < 7; $i++) {
            $endpoints[] = $this->endpoint(['hostname' => 'host'.$i.'.example.com']);
        }

        for ($i = 0; $i < 6; $i++) {
            $outcome = $this->service()->request($endpoints[$i], $this->user);
            $this->assertSame(ManualCheckOutcome::STATUS_QUEUED, $outcome->status, 'Request '.($i + 1).' should be queued.');
        }

        $limited = $this->service()->request($endpoints[6], $this->user);
        $this->assertSame(ManualCheckOutcome::STATUS_RATE_LIMITED, $limited->status);
        $this->assertSame(0, $endpoints[6]->checkRuns()->count());
    }

    public function test_paused_endpoint_is_not_checked_and_consumes_no_quota(): void
    {
        $endpoint = $this->endpoint(['enabled' => false]);

        $outcome = $this->service()->request($endpoint, $this->user);

        $this->assertSame(ManualCheckOutcome::STATUS_PAUSED, $outcome->status);
        $this->assertSame(0, $endpoint->checkRuns()->count());
        Queue::assertNothingPushed();

        // Re-enabling still allows a normal check.
        $endpoint->update(['enabled' => true]);
        $this->assertSame(ManualCheckOutcome::STATUS_QUEUED, $this->service()->request($endpoint->fresh(), $this->user)->status);
    }

    public function test_limits_are_per_user_and_per_endpoint(): void
    {
        $other = User::factory()->create(['email_verified_at' => now()]);
        $endpoint = $this->endpoint();

        $this->assertSame(ManualCheckOutcome::STATUS_QUEUED, $this->service()->request($endpoint, $this->user)->status);
        $this->completeActiveRun($endpoint);

        // Another user gets their own per-user quota, but the endpoint limit is shared.
        $otherUserOutcome = $this->service()->request($endpoint->fresh(), $other);
        $this->assertSame(ManualCheckOutcome::STATUS_QUEUED, $otherUserOutcome->status);
        $this->completeActiveRun($endpoint);

        // Per-endpoint limit (2/min) reached for everyone.
        $this->assertSame(ManualCheckOutcome::STATUS_RATE_LIMITED, $this->service()->request($endpoint->fresh(), $this->user)->status);
        $this->assertSame(ManualCheckOutcome::STATUS_RATE_LIMITED, $this->service()->request($endpoint->fresh(), $other)->status);
    }
}
