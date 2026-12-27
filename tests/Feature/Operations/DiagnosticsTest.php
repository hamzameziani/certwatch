<?php

namespace Tests\Feature\Operations;

use App\Enums\DeliveryState;
use App\Enums\NotificationType;
use App\Models\AlertDelivery;
use App\Services\Operations\DiagnosticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class DiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_diagnostics_json_reports_healthy_state_with_exit_code_zero(): void
    {
        $exitCode = Artisan::call('certwatch:diagnostics', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exitCode);
        $this->assertTrue($payload['snapshot']['config']['valid']);
        $this->assertSame([], $payload['snapshot']['config']['errors']);
        $this->assertSame([], $payload['attention']);
        $this->assertSame('UTC', $payload['snapshot']['app']['timezone']);
        $this->assertArrayHasKey('redis', $payload['snapshot']['queue']);
        $this->assertArrayHasKey('checks', $payload['snapshot']);
        $this->assertArrayHasKey('deliveries', $payload['snapshot']);
        $this->assertArrayHasKey('scheduler', $payload['snapshot']);
    }

    public function test_diagnostics_returns_exit_code_two_when_attention_is_needed(): void
    {
        $delivery = AlertDelivery::factory()->create([
            'state' => DeliveryState::Unknown,
            'notification_type' => NotificationType::Incident,
        ]);

        $exitCode = Artisan::call('certwatch:diagnostics', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(2, $exitCode);
        $this->assertSame(1, $payload['snapshot']['deliveries']['unknown_unresolved']);
        $this->assertTrue(collect($payload['attention'])->contains(fn (string $item): bool => str_contains($item, 'unknown outcome')));
        $this->assertNotNull($delivery->fresh());
    }

    public function test_diagnostics_returns_exit_code_one_when_configuration_is_invalid(): void
    {
        config()->set('certwatch.allowed_ports', []);

        $exitCode = Artisan::call('certwatch:diagnostics', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exitCode);
        $this->assertFalse($payload['snapshot']['config']['valid']);
        $this->assertNotEmpty($payload['snapshot']['config']['errors']);
        $this->assertTrue(collect($payload['attention'])->contains(fn (string $item): bool => str_contains($item, 'configuration is invalid')));
    }

    public function test_human_readable_diagnostics_runs(): void
    {
        $this->artisan('certwatch:diagnostics')
            ->expectsOutputToContain('CertWatch diagnostics')
            ->expectsOutputToContain('No items currently need attention.')
            ->assertSuccessful();
    }

    public function test_snapshot_and_attention_items_are_consistent(): void
    {
        $diagnostics = app(DiagnosticsService::class);
        $snapshot = $diagnostics->snapshot();

        $this->assertSame(0, $snapshot['checks']['queued']);
        $this->assertSame(0, $snapshot['endpoints']['total']);
        $this->assertSame([], $diagnostics->attentionItems($snapshot));

        // The scheduler heartbeat is read from the shared cache store.
        cache()->forever('certwatch:scheduler:last_tick', '2026-06-15T12:00:00+00:00');
        $this->assertSame('2026-06-15T12:00:00+00:00', $diagnostics->snapshot()['scheduler']['last_tick_observed_at']);
    }
}
