<?php

namespace Tests\Feature;

use App\Contracts\Clock;
use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\User;
use App\Services\Dashboard\DashboardInsights;
use App\Services\Endpoints\EndpointListing;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardInsightsTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
        $this->app->instance(Clock::class, new FrozenClock($this->now));
    }

    private function verifiedUser(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    private function addResult(Endpoint $endpoint, array $overrides = [], bool $project = true): CheckResult
    {
        $run = CheckRun::factory()->completed()->create(['endpoint_id' => $endpoint->id]);

        $result = CheckResult::factory()->create(array_merge([
            'check_run_id' => $run->id,
            'endpoint_id' => $endpoint->id,
            'observed_at' => $this->now->subMinutes(5),
            'network_outcome' => NetworkOutcome::Ok,
            'observation_outcome' => ObservationOutcome::Captured,
            'verification_outcome' => VerificationOutcome::Verified,
            'valid_from' => $this->now->subDays(10),
            'valid_until' => $this->now->addDays(120),
        ], $overrides));

        if ($project) {
            $endpoint->update(['latest_check_id' => $result->id, 'last_checked_at' => $result->observed_at]);
        }

        return $result;
    }

    public function test_dashboard_insights_bucket_expiries_coverage_and_check_reliability(): void
    {
        $user = $this->verifiedUser();

        $healthy = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'healthy.example.test', 'enabled' => true, 'check_interval_minutes' => 60]);
        $this->addResult($healthy, ['valid_until' => $this->now->addDays(120)]);

        $expiring20 = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'expiring20.example.test', 'enabled' => true, 'check_interval_minutes' => 60]);
        $this->addResult($expiring20, ['valid_until' => $this->now->addDays(20)]);

        $expiring5 = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'expiring5.example.test', 'enabled' => true, 'check_interval_minutes' => 60]);
        $this->addResult($expiring5, ['valid_until' => $this->now->addDays(5)]);

        $expired = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'expired.example.test', 'enabled' => true, 'check_interval_minutes' => 60]);
        $this->addResult($expired, [
            'verification_outcome' => VerificationOutcome::Failed,
            'valid_until' => $this->now->subDay(),
            'valid_from' => $this->now->subDays(30),
        ]);

        $invalid = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'invalid.example.test', 'enabled' => true, 'check_interval_minutes' => 60]);
        $this->addResult($invalid, [
            'verification_outcome' => VerificationOutcome::Failed,
            'valid_until' => $this->now->addDays(60),
        ]);

        $stale = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'stale.example.test', 'enabled' => true, 'check_interval_minutes' => 60]);
        $this->addResult($stale, [
            'observed_at' => $this->now->subHours(5),
            'valid_until' => $this->now->addDays(100),
        ]);

        $pending = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'pending.example.test', 'enabled' => true, 'check_interval_minutes' => 60]);
        $paused = Endpoint::factory()->disabled()->create(['user_id' => $user->id, 'hostname' => 'paused.example.test']);

        // Other user's data must not affect this user's analytics.
        $other = $this->verifiedUser();
        $otherEndpoint = Endpoint::factory()->create(['user_id' => $other->id, 'hostname' => 'other.example.test', 'enabled' => true, 'check_interval_minutes' => 60]);
        $this->addResult($otherEndpoint, ['valid_until' => $this->now->addDays(1)]);

        $listing = app(EndpointListing::class);
        $views = $listing->views($user);
        $summary = $listing->summary($user, $views);
        $insights = app(DashboardInsights::class)->build($user, $views, $summary);

        $buckets = collect($insights['expiryBuckets'])->keyBy('key');

        $this->assertSame(1, $buckets['expired']['count']);
        $this->assertSame(1, $buckets['within_7']['count']);
        $this->assertSame(1, $buckets['within_30']['count']);
        $this->assertSame(1, $buckets['within_90']['count']);
        $this->assertSame(2, $buckets['later']['count']);
        $this->assertSame(2, $buckets['unknown']['count']);
        $this->assertSame(12.5, $buckets['expired']['percent']);
        $this->assertSame(25.0, $buckets['later']['percent']);

        $this->assertSame(8, $summary['total']);
        $this->assertSame(3, $summary['verified_ok']);
        $this->assertSame(7, $insights['coverage']['enabled']);
        $this->assertSame(38, $insights['coverage']['percent']);

        // Upcoming lists only fresh, verified certificates that have not expired, soonest first.
        $this->assertSame(
            ['expiring5.example.test', 'expiring20.example.test', 'healthy.example.test'],
            $insights['upcoming']->pluck('endpoint.hostname')->all(),
        );

        $this->assertSame(6, $insights['checks24h']['total']);
        $this->assertSame(4, $insights['checks24h']['verified']);
        $this->assertSame(2, $insights['checks24h']['failed']);
        $this->assertSame(67, $insights['checks24h']['success_rate']);

        // An old result outside 24h still counts in the 30-day change history only.
        $this->addResult($healthy, ['observed_at' => $this->now->subDays(2), 'certificate_changed' => true, 'previous_leaf_fingerprint_sha256' => str_repeat('0', 64)], false);
        $this->addResult($healthy, ['observed_at' => $this->now->subDays(10), 'certificate_changed' => true, 'previous_leaf_fingerprint_sha256' => str_repeat('1', 64)], false);
        $this->addResult($healthy, ['observed_at' => $this->now->subDays(40), 'certificate_changed' => true, 'previous_leaf_fingerprint_sha256' => str_repeat('2', 64)], false);

        $insights = app(DashboardInsights::class)->build($user, $views, $summary);

        $this->assertSame(2, $insights['changes']['count_30d']);
        $this->assertCount(2, $insights['changes']['items']);
        $this->assertSame($healthy->id, $insights['changes']['items'][0]->endpoint_id);
        $this->assertTrue($insights['changes']['items'][0]->observed_at->greaterThan($insights['changes']['items'][1]->observed_at));
    }

    public function test_dashboard_insights_handle_an_empty_portfolio(): void
    {
        $user = $this->verifiedUser();
        $listing = app(EndpointListing::class);
        $views = $listing->views($user);
        $summary = $listing->summary($user, $views);

        $insights = app(DashboardInsights::class)->build($user, $views, $summary);

        $this->assertSame(0, $summary['total']);
        $this->assertSame(0, $insights['coverage']['percent']);
        $this->assertNull($insights['checks24h']['success_rate']);
        $this->assertCount(0, $insights['upcoming']);
        $this->assertSame(0, $insights['changes']['count_30d']);

        foreach ($insights['expiryBuckets'] as $bucket) {
            $this->assertSame(0, $bucket['count']);
            $this->assertSame(0.0, $bucket['percent']);
        }
    }

    public function test_dashboard_page_renders_insights_and_hides_other_users_changes(): void
    {
        $me = $this->verifiedUser();
        $other = $this->verifiedUser();
        $this->actingAs($me);

        $mine = Endpoint::factory()->create(['user_id' => $me->id, 'label' => 'My API', 'hostname' => 'mine.example.test', 'enabled' => true, 'check_interval_minutes' => 60]);
        $this->addResult($mine, ['valid_until' => $this->now->addDays(20)]);

        $otherEndpoint = Endpoint::factory()->create(['user_id' => $other->id, 'label' => 'Secret API', 'hostname' => 'secret-other.example.test', 'enabled' => true, 'check_interval_minutes' => 60]);
        $this->addResult($otherEndpoint, [
            'valid_until' => $this->now->addDays(3),
            'certificate_changed' => true,
            'previous_leaf_fingerprint_sha256' => hash('sha256', 'theirs-old'),
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Dashboard')
            ->assertSee('Monitored')
            ->assertSee('Portfolio health')
            ->assertSee('Expiry horizon')
            ->assertSee('Upcoming expirations')
            ->assertSee('Certificate changes')
            ->assertSee('Recent check results')
            ->assertSee('My API')
            ->assertSee('mine.example.test')
            ->assertDontSee('Secret API')
            ->assertDontSee('secret-other.example.test')
            // Only the owner's endpoint counts: one fresh, verified certificate is 100% coverage.
            ->assertSee('100%');
    }
}
