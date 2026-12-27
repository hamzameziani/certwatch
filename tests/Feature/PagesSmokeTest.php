<?php

namespace Tests\Feature;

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
use App\Models\IncidentState;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PagesSmokeTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedUser(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    private function endpointWithResult(User $user, array $endpointAttributes = [], array $resultOverrides = []): array
    {
        $endpoint = Endpoint::factory()->create(array_merge([
            'user_id' => $user->id,
            'hostname' => 'example.com',
            'port' => 443,
            'enabled' => true,
            'check_interval_minutes' => 60,
        ], $endpointAttributes));

        $run = CheckRun::factory()->completed()->create([
            'endpoint_id' => $endpoint->id,
            'trigger' => CheckTrigger::Scheduled,
        ]);

        $result = CheckResult::factory()->create(array_merge([
            'check_run_id' => $run->id,
            'endpoint_id' => $endpoint->id,
            'observed_at' => now()->subMinutes(5),
            'network_outcome' => NetworkOutcome::Ok,
            'observation_outcome' => ObservationOutcome::Captured,
            'verification_outcome' => VerificationOutcome::Verified,
            'valid_from' => now()->subDays(10),
            'valid_until' => now()->addDays(120),
            'leaf_fingerprint_sha256' => str_repeat('a', 64),
            'subject' => 'CN=example.com',
            'issuer' => 'CN=Test CA',
            'san_dns_names' => ['example.com', 'www.example.com'],
            'tls_protocol' => 'TLSv1.3',
            'contacted_ip' => '93.184.216.34',
        ], $resultOverrides));

        $endpoint->update(['latest_check_id' => $result->id, 'last_checked_at' => $result->observed_at]);

        return [$endpoint->fresh(), $result, $run];
    }

    public function test_guest_is_redirected_to_login_from_app_pages(): void
    {
        foreach (['dashboard', 'endpoints.index', 'endpoints.create', 'alerts.index', 'operations.index'] as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
    }

    public function test_unverified_user_is_redirected_to_verification_prompt(): void
    {
        $user = User::factory()->unverified()->create();

        foreach (['dashboard', 'endpoints.index', 'alerts.index', 'operations.index'] as $route) {
            $this->actingAs($user)->get(route($route))->assertRedirect(route('verification.notice'));
        }
    }

    public function test_owner_can_render_every_app_page(): void
    {
        $user = $this->verifiedUser();
        [$endpoint, $result] = $this->endpointWithResult($user);

        IncidentState::query()->create([
            'endpoint_id' => $endpoint->id,
            'currently_open' => true,
            'generation' => 1,
            'opened_at' => now()->subHour(),
            'last_problem_category' => 'expired',
        ]);

        AlertDelivery::factory()->create([
            'endpoint_id' => $endpoint->id,
            'user_id' => $user->id,
            'check_result_id' => $result->id,
            'notification_type' => NotificationType::Threshold,
            'state' => DeliveryState::Sent,
            'sent_at' => now()->subMinutes(2),
        ]);

        AlertDelivery::factory()->create([
            'endpoint_id' => $endpoint->id,
            'user_id' => $user->id,
            'check_result_id' => $result->id,
            'notification_type' => NotificationType::Incident,
            'state' => DeliveryState::Unknown,
        ]);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Dashboard')
            ->assertSee('example.com')
            ->assertSee('Monitored');

        $this->actingAs($user)->get(route('endpoints.index'))
            ->assertOk()
            ->assertSee('Endpoints')
            ->assertSee('example.com');

        $this->actingAs($user)->get(route('endpoints.create'))
            ->assertOk()
            ->assertSee('Add endpoint');

        $this->actingAs($user)->get(route('endpoints.show', $endpoint))
            ->assertOk()
            ->assertSee('example.com')
            ->assertSee('Check now')
            ->assertSee('Latest check evidence');

        $this->actingAs($user)->get(route('endpoints.edit', $endpoint))
            ->assertOk()
            ->assertSee('Edit endpoint')
            ->assertSee('example.com');

        $this->actingAs($user)->get(route('alerts.index'))
            ->assertOk()
            ->assertSee('Alerts')
            ->assertSee('Sent to transport')
            ->assertSee($user->email);

        $this->actingAs($user)->get(route('operations.index'))
            ->assertOk()
            ->assertSee('Operations');
    }

    public function test_empty_dashboard_and_endpoints_index_show_empty_states(): void
    {
        $user = $this->verifiedUser();

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Start monitoring your first certificate');

        $this->actingAs($user)->get(route('endpoints.index'))
            ->assertOk()
            ->assertSee('No endpoints yet');
    }

    public function test_non_owner_cannot_open_endpoint_pages(): void
    {
        $owner = $this->verifiedUser();
        $other = $this->verifiedUser();
        [$endpoint] = $this->endpointWithResult($owner);

        $this->actingAs($other)->get(route('endpoints.show', $endpoint))->assertNotFound();
        $this->actingAs($other)->get(route('endpoints.edit', $endpoint))->assertNotFound();
    }

    public function test_pages_do_not_leak_other_users_endpoints_deliveries_or_runs(): void
    {
        $me = $this->verifiedUser();
        $other = $this->verifiedUser();

        [$myEndpoint] = $this->endpointWithResult($me, ['hostname' => 'mine.example.com']);
        [$otherEndpoint] = $this->endpointWithResult($other, ['hostname' => 'secret-other.example.com']);

        AlertDelivery::factory()->create([
            'endpoint_id' => $otherEndpoint->id,
            'user_id' => $other->id,
            'state' => DeliveryState::Unknown,
        ]);
        CheckRun::factory()->running()->create(['endpoint_id' => $otherEndpoint->id]);

        $this->actingAs($me)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('mine.example.com')
            ->assertDontSee('secret-other.example.com');

        $this->actingAs($me)->get(route('endpoints.index'))
            ->assertOk()
            ->assertSee('mine.example.com')
            ->assertDontSee('secret-other.example.com');

        $this->actingAs($me)->get(route('endpoints.show', $myEndpoint))
            ->assertOk()
            ->assertDontSee('secret-other.example.com');

        $this->actingAs($me)->get(route('alerts.index'))
            ->assertOk()
            ->assertDontSee('secret-other.example.com');

        $this->actingAs($me)->get(route('operations.index'))
            ->assertOk()
            ->assertDontSee('secret-other.example.com');
    }

    public function test_welcome_page_renders(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('CertWatch');
    }
}
