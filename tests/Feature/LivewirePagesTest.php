<?php

namespace Tests\Feature;

use App\Enums\CheckRunState;
use App\Enums\CheckTrigger;
use App\Enums\DeliveryState;
use App\Enums\NotificationType;
use App\Jobs\DeliverAlertJob;
use App\Jobs\RunCheckJob;
use App\Models\AlertDelivery;
use App\Models\Endpoint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class LivewirePagesTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedUser(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    public function test_create_page_creates_an_endpoint_and_redirects_to_its_details(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        Livewire::test('pages::endpoints.create')
            ->set('label', '  My   site ')
            ->set('hostname', '  Example.COM. ')
            ->set('port', '443')
            ->set('check_interval_minutes', '30')
            ->set('enabled', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('endpoints.show', Endpoint::query()->firstOrFail()));

        $endpoint = Endpoint::query()->firstOrFail();
        $this->assertSame($user->id, $endpoint->user_id);
        $this->assertSame('My site', $endpoint->label);
        $this->assertSame('example.com', $endpoint->hostname);
        $this->assertSame(443, $endpoint->port);
        $this->assertSame(30, $endpoint->check_interval_minutes);
        $this->assertTrue($endpoint->enabled);
    }

    public function test_create_page_shows_validation_errors_and_creates_nothing(): void
    {
        $this->actingAs($this->verifiedUser());

        Livewire::test('pages::endpoints.create')
            ->set('hostname', 'https://not-a-hostname.example/path')
            ->set('port', '9999')
            ->set('check_interval_minutes', '7')
            ->call('save')
            ->assertHasErrors(['hostname', 'port', 'check_interval_minutes']);

        $this->assertSame(0, Endpoint::query()->count());
    }

    public function test_edit_page_updates_editable_fields_only(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        $endpoint = Endpoint::factory()->create([
            'user_id' => $user->id,
            'label' => 'Before',
            'hostname' => 'example.com',
            'port' => 443,
            'check_interval_minutes' => 60,
            'enabled' => true,
        ]);

        Livewire::test('pages::endpoints.edit', ['endpoint' => $endpoint])
            ->assertSet('label', 'Before')
            ->set('label', 'After')
            ->set('check_interval_minutes', '360')
            ->set('enabled', false)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('endpoints.show', $endpoint));

        $endpoint->refresh();
        $this->assertSame('After', $endpoint->label);
        $this->assertSame(360, $endpoint->check_interval_minutes);
        $this->assertFalse($endpoint->enabled);
        $this->assertSame('example.com', $endpoint->hostname);
        $this->assertSame(443, $endpoint->port);
    }

    public function test_edit_page_rejects_an_invalid_interval(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        $endpoint = Endpoint::factory()->create(['user_id' => $user->id, 'check_interval_minutes' => 60]);

        Livewire::test('pages::endpoints.edit', ['endpoint' => $endpoint])
            ->set('check_interval_minutes', '45')
            ->call('save')
            ->assertHasErrors('check_interval_minutes');

        $this->assertSame(60, $endpoint->fresh()->check_interval_minutes);
    }

    public function test_edit_page_deletes_the_endpoint_and_redirects_to_the_index(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        $endpoint = Endpoint::factory()->create(['user_id' => $user->id]);

        Livewire::test('pages::endpoints.edit', ['endpoint' => $endpoint])
            ->call('delete')
            ->assertRedirect(route('endpoints.index'));

        $this->assertNull(Endpoint::query()->find($endpoint->id));

        // The index page shows the deletion confirmation even when no endpoints remain.
        $this->get(route('endpoints.index'))
            ->assertOk()
            ->assertSee('Endpoint deleted along with its check history');
    }

    public function test_endpoints_index_check_now_queues_a_manual_run(): void
    {
        Queue::fake();
        $user = $this->verifiedUser();
        $this->actingAs($user);
        $endpoint = Endpoint::factory()->create(['user_id' => $user->id, 'enabled' => true]);

        Livewire::test('pages::endpoints.index')
            ->call('checkNow', $endpoint->id)
            ->assertSet('feedbackTone', 'success')
            ->assertSee('Check queued');

        $run = $endpoint->checkRuns()->firstOrFail();
        $this->assertSame(CheckRunState::Queued, $run->state);
        $this->assertSame(CheckTrigger::Manual, $run->trigger);
        $this->assertSame($user->id, $run->requested_by);
        Queue::assertPushed(RunCheckJob::class, fn (RunCheckJob $job): bool => $job->runId === $run->id);

        // A second request reports the already active run instead of creating another.
        Livewire::test('pages::endpoints.index')
            ->call('checkNow', $endpoint->id)
            ->assertSet('feedbackTone', 'info');

        $this->assertSame(1, $endpoint->checkRuns()->count());
    }

    public function test_endpoints_index_search_and_status_filters_and_clear(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        $mine = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'alpha.example.com']);
        $paused = Endpoint::factory()->disabled()->create(['user_id' => $user->id, 'hostname' => 'beta.example.com']);

        Livewire::test('pages::endpoints.index')
            ->assertSee('alpha.example.com')
            ->assertSee('beta.example.com')
            ->set('search', 'alpha')
            ->assertSee('alpha.example.com')
            ->assertDontSee('beta.example.com')
            ->call('clearFilters')
            ->assertSet('search', '')
            ->set('status', 'paused')
            ->assertSee('beta.example.com')
            ->assertDontSee('alpha.example.com');

        $this->assertNotNull($mine->fresh());
        $this->assertNotNull($paused->fresh());
    }

    public function test_endpoint_details_check_now_feedback_for_enabled_and_paused_endpoints(): void
    {
        Queue::fake();
        $user = $this->verifiedUser();
        $this->actingAs($user);

        $enabled = Endpoint::factory()->create(['user_id' => $user->id, 'enabled' => true, 'hostname' => 'enabled.example.com']);
        $paused = Endpoint::factory()->create(['user_id' => $user->id, 'enabled' => false, 'hostname' => 'paused.example.com']);

        Livewire::test('pages::endpoints.show', ['endpoint' => $enabled])
            ->assertSee('enabled.example.com')
            ->assertSee('Check now')
            ->call('checkNow')
            ->assertSet('feedbackTone', 'success');

        $this->assertSame(1, $enabled->checkRuns()->where('trigger', CheckTrigger::Manual)->count());

        Livewire::test('pages::endpoints.show', ['endpoint' => $paused])
            ->assertSee('paused.example.com')
            ->assertDontSee('wire:click="checkNow"', false)
            ->call('checkNow')
            ->assertSet('feedbackTone', 'warn')
            ->assertSee('paused');

        $this->assertSame(0, $paused->checkRuns()->count());
    }

    public function test_alerts_page_saves_normalized_thresholds_and_toggles(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        Livewire::test('pages::alerts.index')
            ->assertSet('thresholds', '30, 14, 7, 1')
            ->set('thresholds', ' 14, 14 ,7 30 ')
            ->set('incident_alerts_enabled', false)
            ->set('recovery_alerts_enabled', false)
            ->call('savePreferences')
            ->assertHasNoErrors()
            ->assertSet('thresholds', '30, 14, 7')
            ->assertSee('Alert preferences saved');

        $prefs = $user->fresh()->ensureAlertPreference();
        $this->assertSame([7, 14, 30], $prefs->expiry_threshold_days);
        $this->assertFalse($prefs->incident_alerts_enabled);
        $this->assertFalse($prefs->recovery_alerts_enabled);
    }

    public function test_alerts_page_rejects_invalid_thresholds_without_changing_preferences(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        $before = $user->ensureAlertPreference()->expiry_threshold_days;

        foreach (['', '   ', 'abc', '0', '366', '7, -1', '1.5', '7,7,abc'] as $input) {
            Livewire::test('pages::alerts.index')
                ->set('thresholds', $input)
                ->call('savePreferences')
                ->assertHasErrors('thresholds');
        }

        // Too many distinct thresholds (max is 10).
        Livewire::test('pages::alerts.index')
            ->set('thresholds', implode(',', range(1, 11)))
            ->call('savePreferences')
            ->assertHasErrors('thresholds');

        $this->assertSame($before, $user->fresh()->ensureAlertPreference()->expiry_threshold_days);
    }

    public function test_alerts_page_resolves_and_retries_unknown_deliveries_with_audit_trail(): void
    {
        Queue::fake();
        Mail::fake();
        $user = $this->verifiedUser();
        $this->actingAs($user);

        $endpoint = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'example.com']);
        $resolveMe = AlertDelivery::factory()->create([
            'user_id' => $user->id,
            'endpoint_id' => $endpoint->id,
            'state' => DeliveryState::Unknown,
            'notification_type' => NotificationType::Threshold,
            'threshold_days' => 14,
        ]);
        $retryMe = AlertDelivery::factory()->create([
            'user_id' => $user->id,
            'endpoint_id' => $endpoint->id,
            'state' => DeliveryState::Unknown,
            'notification_type' => NotificationType::Incident,
        ]);

        $component = Livewire::test('pages::alerts.index')
            ->assertSee('Manual resolution required')
            ->set("resolutionNotes.{$resolveMe->id}", 'Confirmed not received.')
            ->call('resolveUnknown', $resolveMe->id, 'resolve')
            ->assertHasNoErrors()
            ->assertSet('feedbackTone', 'success');

        $resolveMe->refresh();
        $this->assertSame(DeliveryState::Unknown, $resolveMe->state);
        $this->assertNotNull($resolveMe->resolved_at);
        $this->assertSame($user->id, $resolveMe->resolved_by);
        $this->assertSame('Confirmed not received.', $resolveMe->resolution_note);
        Queue::assertNotPushed(DeliverAlertJob::class);

        $component
            ->set("resolutionNotes.{$retryMe->id}", 'Confirmed missing; resend.')
            ->call('resolveUnknown', $retryMe->id, 'retry')
            ->assertHasNoErrors()
            ->assertSet('feedbackTone', 'warn')
            ->assertSee('duplicate');

        $retryMe->refresh();
        $this->assertSame(DeliveryState::Pending, $retryMe->state);
        $this->assertSame(0, $retryMe->attempt_count);
        $this->assertNotNull($retryMe->resolved_at);
        $this->assertSame($user->id, $retryMe->resolved_by);
        $this->assertSame('Confirmed missing; resend.', $retryMe->resolution_note);
        Queue::assertPushed(DeliverAlertJob::class, fn (DeliverAlertJob $job): bool => $job->deliveryId === $retryMe->id);

        // A resolved delivery can no longer be acted on through the UI.
        $component
            ->call('resolveUnknown', $resolveMe->id, 'retry')
            ->assertSet('feedbackTone', 'warn');
        $this->assertSame(DeliveryState::Unknown, $resolveMe->fresh()->state);
    }

    public function test_alerts_page_lists_only_the_owners_deliveries_and_filters_by_state(): void
    {
        $me = $this->verifiedUser();
        $other = $this->verifiedUser();
        $this->actingAs($me);

        $myEndpoint = Endpoint::factory()->create(['user_id' => $me->id, 'hostname' => 'mine.example.com']);
        $otherEndpoint = Endpoint::factory()->create(['user_id' => $other->id, 'hostname' => 'secret.example.com']);

        AlertDelivery::factory()->create([
            'user_id' => $me->id,
            'endpoint_id' => $myEndpoint->id,
            'state' => DeliveryState::Sent,
            'sent_at' => now(),
            'notification_type' => NotificationType::Threshold,
            'threshold_days' => 14,
        ]);
        AlertDelivery::factory()->create([
            'user_id' => $me->id,
            'endpoint_id' => $myEndpoint->id,
            'state' => DeliveryState::Unknown,
            'notification_type' => NotificationType::Incident,
        ]);
        AlertDelivery::factory()->create([
            'user_id' => $other->id,
            'endpoint_id' => $otherEndpoint->id,
            'state' => DeliveryState::Unknown,
            'notification_type' => NotificationType::Recovery,
        ]);

        Livewire::test('pages::alerts.index')
            ->assertSee('mine.example.com')
            ->assertSee($me->email)
            ->assertDontSee('secret.example.com')
            ->assertDontSee('other@example.test')
            ->set('deliveryState', 'sent')
            ->assertSee('The mail server accepted this message')
            ->assertDontSee('Manual resolution required')
            ->set('deliveryState', 'unknown_unresolved')
            ->assertSee('Manual resolution required')
            ->assertDontSee('The mail server accepted this message')
            ->set('deliveryType', 'incident')
            ->assertSee('Manual resolution required')
            ->set('deliveryType', 'threshold')
            ->assertSee('No deliveries match these filters')
            ->call('clearDeliveryFilters')
            ->assertSet('deliveryState', 'all')
            ->assertSet('deliveryType', 'all')
            ->assertSee('Manual resolution required')
            ->assertSee('The mail server accepted this message');
    }

    public function test_livewire_actions_cannot_act_on_another_users_endpoint_or_delivery(): void
    {
        Queue::fake();
        $me = $this->verifiedUser();
        $other = $this->verifiedUser();
        $this->actingAs($me);

        $otherEndpoint = Endpoint::factory()->create(['user_id' => $other->id, 'enabled' => true, 'hostname' => 'other.example.com']);
        $otherDelivery = AlertDelivery::factory()->create([
            'user_id' => $other->id,
            'endpoint_id' => $otherEndpoint->id,
            'state' => DeliveryState::Unknown,
            'notification_type' => NotificationType::Incident,
        ]);

        Livewire::test('pages::endpoints.index')
            ->call('checkNow', $otherEndpoint->id)
            ->assertNotFound();

        Livewire::test('pages::alerts.index')
            ->call('resolveUnknown', $otherDelivery->id, 'retry')
            ->assertNotFound();

        Livewire::test('pages::alerts.index')
            ->call('resolveUnknown', $otherDelivery->id, 'resolve')
            ->assertNotFound();

        $this->assertSame(0, $otherEndpoint->checkRuns()->count());
        $otherDelivery->refresh();
        $this->assertSame(DeliveryState::Unknown, $otherDelivery->state);
        $this->assertNull($otherDelivery->resolved_at);
        $this->assertNull($otherDelivery->resolved_by);
        Queue::assertNothingPushed();
    }

    public function test_operations_page_refreshes_and_is_owner_scoped(): void
    {
        $me = $this->verifiedUser();
        $other = $this->verifiedUser();
        $this->actingAs($me);

        Endpoint::factory()->create(['user_id' => $me->id, 'hostname' => 'my-ops.example.com']);
        $otherEndpoint = Endpoint::factory()->create(['user_id' => $other->id, 'hostname' => 'other-ops.example.com']);
        AlertDelivery::factory()->create([
            'user_id' => $other->id,
            'endpoint_id' => $otherEndpoint->id,
            'state' => DeliveryState::Unknown,
        ]);

        Livewire::test('pages::operations.index')
            ->assertOk()
            ->assertSee('Operations')
            ->assertDontSee('other-ops.example.com')
            ->call('refreshSnapshot')
            ->assertOk();
    }
}
