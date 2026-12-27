<?php

namespace Tests\Feature\Endpoints;

use App\Contracts\Clock;
use App\Models\AlertDelivery;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\IncidentState;
use App\Models\ThresholdState;
use App\Models\User;
use App\Services\Endpoints\EndpointListing;
use App\Services\Endpoints\EndpointService;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EndpointServiceTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
        $this->app->instance(Clock::class, new FrozenClock($this->now));
    }

    private function service(): EndpointService
    {
        return app(EndpointService::class);
    }

    private function user(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    private function validationErrors(User $user, array $input): array
    {
        try {
            $this->service()->create($user, $input);
            $this->fail('Expected validation failure.');
        } catch (ValidationException $e) {
            return $e->errors();
        }
    }

    public function test_create_normalizes_hostname_and_starts_immediately(): void
    {
        $user = $this->user();

        $endpoint = $this->service()->create($user, [
            'label' => '  Main   site ',
            'hostname' => '  EXAMPLE.com. ',
            'port' => '443',
            'check_interval_minutes' => '30',
            'enabled' => true,
        ]);

        $this->assertSame($user->id, $endpoint->user_id);
        $this->assertSame('Main site', $endpoint->label);
        $this->assertSame('example.com', $endpoint->hostname);
        $this->assertSame(443, $endpoint->port);
        $this->assertSame(30, $endpoint->check_interval_minutes);
        $this->assertTrue($endpoint->enabled);
        $this->assertTrue($endpoint->next_check_at->equalTo($this->now));
        $this->assertNull($endpoint->latest_check_id);
    }

    public function test_create_rejects_invalid_hostnames_and_never_creates_a_row(): void
    {
        $user = $this->user();

        foreach (['https://example.com', 'localhost', '127.0.0.1', 'exa mple.com', '*.example.com', ''] as $hostname) {
            $errors = $this->validationErrors($user, ['hostname' => $hostname, 'port' => 443, 'check_interval_minutes' => 60]);
            $this->assertArrayHasKey('hostname', $errors, 'Hostname should be rejected: '.$hostname);
        }

        $this->assertSame(0, Endpoint::query()->count());
    }

    public function test_create_rejects_disallowed_port_and_interval(): void
    {
        $user = $this->user();

        $portErrors = $this->validationErrors($user, ['hostname' => 'example.com', 'port' => 8444, 'check_interval_minutes' => 60]);
        $this->assertArrayHasKey('port', $portErrors);

        $intervalErrors = $this->validationErrors($user, ['hostname' => 'example.com', 'port' => 443, 'check_interval_minutes' => 45]);
        $this->assertArrayHasKey('check_interval_minutes', $intervalErrors);

        $this->assertSame(0, Endpoint::query()->count());
    }

    public function test_create_rejects_duplicate_target_for_same_user_but_allows_other_users(): void
    {
        $alice = $this->user();
        $bob = $this->user();

        $this->service()->create($alice, ['hostname' => 'example.com', 'port' => 443, 'check_interval_minutes' => 60]);

        $errors = $this->validationErrors($alice, ['hostname' => 'EXAMPLE.com.', 'port' => '443', 'check_interval_minutes' => 60]);
        $this->assertArrayHasKey('hostname', $errors);

        $other = $this->service()->create($bob, ['hostname' => 'example.com', 'port' => 443, 'check_interval_minutes' => 60]);
        $this->assertSame($bob->id, $other->user_id);

        // Same hostname on a second allowed port is a distinct target.
        $secondPort = $this->service()->create($alice, ['hostname' => 'example.com', 'port' => 8443, 'check_interval_minutes' => 60]);
        $this->assertSame(8443, $secondPort->port);
    }

    public function test_label_validation(): void
    {
        $user = $this->user();

        $errors = $this->validationErrors($user, ['label' => str_repeat('a', 101), 'hostname' => 'example.com', 'port' => 443, 'check_interval_minutes' => 60]);
        $this->assertArrayHasKey('label', $errors);

        $errors = $this->validationErrors($user, ['label' => "bad\x00label", 'hostname' => 'example.com', 'port' => 443, 'check_interval_minutes' => 60]);
        $this->assertArrayHasKey('label', $errors);

        $endpoint = $this->service()->create($user, ['label' => '   ', 'hostname' => 'example.com', 'port' => 443, 'check_interval_minutes' => 60]);
        $this->assertNull($endpoint->label);
    }

    public function test_ownership_and_target_cannot_be_tampered_through_service_input(): void
    {
        $alice = $this->user();
        $bob = $this->user();

        $endpoint = $this->service()->create($alice, [
            'user_id' => $bob->id,
            'hostname' => 'example.com',
            'port' => 443,
            'check_interval_minutes' => 60,
            'enabled' => true,
        ]);

        $this->assertSame($alice->id, $endpoint->user_id);

        $updated = $this->service()->update($endpoint, [
            'user_id' => $bob->id,
            'hostname' => 'attacker.example.net',
            'port' => 8443,
            'label' => 'Still mine',
        ]);

        $this->assertSame($alice->id, $updated->user_id);
        $this->assertSame('example.com', $updated->hostname);
        $this->assertSame(443, $updated->port);
        $this->assertSame('Still mine', $updated->label);
    }

    public function test_update_changes_only_editable_fields_and_keeps_target_immutable(): void
    {
        $user = $this->user();
        $endpoint = $this->service()->create($user, ['label' => 'Old', 'hostname' => 'example.com', 'port' => 443, 'check_interval_minutes' => 60]);

        $updated = $this->service()->update($endpoint, [
            'label' => 'New label',
            'check_interval_minutes' => '360',
            'enabled' => false,
            // Target fields are ignored even if someone submits them.
            'hostname' => 'evil.example.net',
            'port' => 8443,
        ]);

        $this->assertSame('New label', $updated->label);
        $this->assertSame(360, $updated->check_interval_minutes);
        $this->assertFalse($updated->enabled);
        $this->assertSame('example.com', $updated->hostname);
        $this->assertSame(443, $updated->port);
    }

    public function test_pausing_keeps_next_check_at_and_reenabling_schedules_promptly(): void
    {
        $user = $this->user();
        $endpoint = $this->service()->create($user, ['hostname' => 'example.com', 'port' => 443, 'check_interval_minutes' => 60]);
        $future = $this->now->addHours(5);
        $endpoint->update(['next_check_at' => $future, 'last_checked_at' => $this->now]);

        $paused = $this->service()->update($endpoint, ['enabled' => false]);
        $this->assertTrue($paused->next_check_at->equalTo($future));

        $resumed = $this->service()->update($paused, ['enabled' => true]);
        $this->assertTrue($resumed->next_check_at->equalTo($this->now));
    }

    public function test_changing_interval_while_enabled_recomputes_next_check_from_last_checked(): void
    {
        $user = $this->user();
        $endpoint = $this->service()->create($user, ['hostname' => 'example.com', 'port' => 443, 'check_interval_minutes' => 60]);

        // Last checked 10 minutes ago; switching to a 360-minute interval moves next check to last + 360m.
        $endpoint->update(['last_checked_at' => $this->now->subMinutes(10), 'next_check_at' => $this->now->addMinutes(50)]);
        $updated = $this->service()->update($endpoint, ['check_interval_minutes' => 360]);

        $this->assertTrue($updated->next_check_at->equalTo($this->now->addMinutes(350)));

        // Switching to a shorter interval uses last_checked_at + 15m = now + 5m.
        $shortened = $this->service()->update($updated, ['check_interval_minutes' => 15]);
        $this->assertTrue($shortened->next_check_at->equalTo($this->now->addMinutes(5)));

        // If last_checked_at + interval is already in the past, next_check_at clamps to now.
        $shortened->update(['last_checked_at' => $this->now->subHour()]);
        $clamped = $this->service()->update($shortened, ['check_interval_minutes' => 30]);
        $this->assertTrue($clamped->next_check_at->equalTo($this->now));
    }

    public function test_delete_removes_endpoint_and_all_dependent_history(): void
    {
        $user = $this->user();
        $endpoint = $this->service()->create($user, ['hostname' => 'example.com', 'port' => 443, 'check_interval_minutes' => 60]);

        $run = CheckRun::factory()->completed()->create(['endpoint_id' => $endpoint->id]);
        $result = CheckResult::factory()->create(['check_run_id' => $run->id, 'endpoint_id' => $endpoint->id]);
        $endpoint->update(['latest_check_id' => $result->id]);

        AlertDelivery::factory()->create(['endpoint_id' => $endpoint->id, 'user_id' => $user->id, 'check_result_id' => $result->id]);
        ThresholdState::query()->create(['endpoint_id' => $endpoint->id, 'fingerprint_sha256' => $result->leaf_fingerprint_sha256, 'threshold_days' => 14, 'state' => 'sent']);
        IncidentState::query()->create(['endpoint_id' => $endpoint->id, 'currently_open' => true, 'generation' => 1]);

        $this->service()->delete($endpoint);

        $this->assertNull(Endpoint::query()->find($endpoint->id));
        $this->assertSame(0, CheckRun::query()->count());
        $this->assertSame(0, CheckResult::query()->count());
        $this->assertSame(0, AlertDelivery::query()->count());
        $this->assertSame(0, ThresholdState::query()->count());
        $this->assertSame(0, IncidentState::query()->count());
    }

    public function test_listing_filters_sorting_and_pagination_are_owner_scoped(): void
    {
        $me = $this->user();
        $other = $this->user();

        $healthy = Endpoint::factory()->create(['user_id' => $me->id, 'hostname' => 'healthy.example.com']);
        $expired = Endpoint::factory()->create(['user_id' => $me->id, 'hostname' => 'expired.example.com']);
        $paused = Endpoint::factory()->disabled()->create(['user_id' => $me->id, 'hostname' => 'paused.example.com']);
        Endpoint::factory()->create(['user_id' => $other->id, 'hostname' => 'other.example.com']);

        $healthyRun = CheckRun::factory()->completed()->create(['endpoint_id' => $healthy->id]);
        $healthyResult = CheckResult::factory()->create([
            'check_run_id' => $healthyRun->id,
            'endpoint_id' => $healthy->id,
            'observed_at' => $this->now,
            'valid_from' => $this->now->subDays(10),
            'valid_until' => $this->now->addDays(120),
        ]);
        $healthy->update(['latest_check_id' => $healthyResult->id, 'last_checked_at' => $this->now]);

        $expiredRun = CheckRun::factory()->completed()->create(['endpoint_id' => $expired->id]);
        $expiredResult = CheckResult::factory()->expired()->create([
            'check_run_id' => $expiredRun->id,
            'endpoint_id' => $expired->id,
            'observed_at' => $this->now,
            'valid_from' => $this->now->subDays(30),
            'valid_until' => $this->now->subDay(),
        ]);
        $expired->update(['latest_check_id' => $expiredResult->id, 'last_checked_at' => $this->now]);

        $listing = app(EndpointListing::class);
        $all = $listing->views($me);

        $this->assertCount(3, $all);
        $this->assertSame(['expired.example.com', 'healthy.example.com', 'paused.example.com'], $all->map(fn ($v) => $v->endpoint->hostname)->sort()->values()->all());

        $expiredOnly = $listing->filter($all, ['status' => 'expired']);
        $this->assertCount(1, $expiredOnly);
        $this->assertSame('expired.example.com', $expiredOnly->first()->endpoint->hostname);

        $pausedOnly = $listing->filter($all, ['status' => 'paused']);
        $this->assertSame('paused.example.com', $pausedOnly->first()->endpoint->hostname);

        $attention = $listing->filter($all, ['status' => 'attention']);
        $this->assertTrue($attention->contains(fn ($v) => $v->endpoint->hostname === 'expired.example.com'));
        $this->assertFalse($attention->contains(fn ($v) => $v->endpoint->hostname === 'paused.example.com'));

        $search = $listing->filter($all, ['search' => 'healthy']);
        $this->assertCount(1, $search);
        $this->assertSame('healthy.example.com', $search->first()->endpoint->hostname);

        $sorted = $listing->filter($all, ['sort' => 'status']);
        $this->assertSame('expired.example.com', $sorted->first()->endpoint->hostname);

        $byName = $listing->filter($all, ['sort' => 'name']);
        $this->assertSame('expired.example.com', $byName->first()->endpoint->hostname);

        $summary = $listing->summary($me, $all);
        $this->assertSame(3, $summary['total']);
        $this->assertSame(1, $summary['expired']);
        $this->assertSame(1, $summary['paused']);
        $this->assertSame(1, $summary['healthy']);

        $page1 = $listing->paginate($me, ['sort' => 'name'], 2, null, 1);
        $page2 = $listing->paginate($me, ['sort' => 'name'], 2, null, 2);
        $this->assertSame(3, $page1->total());
        $this->assertCount(2, $page1->items());
        $this->assertCount(1, $page2->items());
        $this->assertSame('paused.example.com', $page2->items()[0]->endpoint->hostname);
    }
}
