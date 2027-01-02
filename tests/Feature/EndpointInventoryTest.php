<?php

namespace Tests\Feature;

use App\Enums\CheckTrigger;
use App\Enums\DeliveryState;
use App\Enums\NetworkOutcome;
use App\Enums\NotificationType;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Jobs\RunCheckJob;
use App\Models\AlertDelivery;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\User;
use App\Services\Endpoints\EndpointListing;
use App\Services\Endpoints\EndpointService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class EndpointInventoryTest extends TestCase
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
        ], $resultOverrides));

        $endpoint->update(['latest_check_id' => $result->id, 'last_checked_at' => $result->observed_at]);

        return [$endpoint->fresh(), $result];
    }

    public function test_create_normalizes_tags_and_multiline_notes(): void
    {
        $user = $this->verifiedUser();

        $endpoint = app(EndpointService::class)->create($user, [
            'label' => 'Api',
            'hostname' => 'inventory.example.com',
            'port' => '443',
            'check_interval_minutes' => '60',
            'enabled' => true,
            'tags' => ' Production, PAYMENTS,  production , payments ; edge ',
            'notes' => "  Line one\r\nLine two\rLine three  ",
        ]);

        $this->assertSame(['production', 'payments', 'edge'], $endpoint->tags);
        $this->assertSame(['production', 'payments', 'edge'], $endpoint->normalizedTags());
        $this->assertTrue($endpoint->hasTag('PRODUCTION'));
        $this->assertFalse($endpoint->hasTag('staging'));
        $this->assertSame("Line one\nLine two\nLine three", $endpoint->notes);
    }

    public function test_create_accepts_array_tags_and_empty_notes_become_null(): void
    {
        $user = $this->verifiedUser();

        $endpoint = app(EndpointService::class)->create($user, [
            'hostname' => 'array-tags.example.com',
            'port' => 443,
            'check_interval_minutes' => 60,
            'enabled' => true,
            'tags' => ['Prod', '  prod  ', 'Team A'],
            'notes' => '   ',
        ]);

        $this->assertSame(['prod', 'team a'], $endpoint->tags);
        $this->assertNull($endpoint->notes);
    }

    public function test_invalid_tags_and_notes_are_rejected_with_field_errors(): void
    {
        $user = $this->verifiedUser();
        $service = app(EndpointService::class);

        $cases = [
            'too many tags' => [['tags' => implode(',', array_map(fn (int $i): string => 'tag'.$i, range(1, 9)))], 'tags'],
            'tag too long' => [['tags' => str_repeat('a', 25)], 'tags'],
            'invalid tag characters' => [['tags' => 'payments$'], 'tags'],
            'tag starts with punctuation' => [['tags' => '-production'], 'tags'],
            'notes too long' => [['notes' => str_repeat('n', 2001)], 'notes'],
            'control characters in notes' => [['notes' => "hello\x00world"], 'notes'],
            'non-text tags' => [['tags' => [['nested']]], 'tags'],
        ];

        foreach ($cases as $name => [$extra, $field]) {
            $caught = null;

            try {
                $service->create($user, array_merge([
                    'hostname' => 'invalid-'.md5($name).'.example.com',
                    'port' => 443,
                    'check_interval_minutes' => 60,
                    'enabled' => true,
                ], $extra));
            } catch (ValidationException $e) {
                $caught = $e;
            }

            $this->assertNotNull($caught, "Expected validation failure for: {$name}");
            $this->assertArrayHasKey($field, $caught->errors(), "Expected error on field {$field} for: {$name}");
        }

        $this->assertSame(0, $user->endpoints()->count());
    }

    public function test_update_persists_tags_and_notes_and_keeps_target_immutable(): void
    {
        $user = $this->verifiedUser();
        $endpoint = Endpoint::factory()->create([
            'user_id' => $user->id,
            'hostname' => 'fixed.example.com',
            'port' => 443,
            'tags' => ['old'],
            'notes' => 'Old note',
        ]);

        $service = app(EndpointService::class);

        $updated = $service->update($endpoint, ['tags' => ['Prod', 'API'], 'notes' => '  New note  ']);
        $this->assertSame(['prod', 'api'], $updated->tags);
        $this->assertSame('New note', $updated->notes);
        $this->assertSame('fixed.example.com', $updated->hostname);
        $this->assertSame(443, $updated->port);

        // Omitting tags and notes preserves the existing values.
        $renamed = $service->update($updated, ['label' => 'Renamed']);
        $this->assertSame(['prod', 'api'], $renamed->tags);
        $this->assertSame('New note', $renamed->notes);

        // Explicit blanks clear the fields.
        $cleared = $service->update($renamed, ['tags' => '', 'notes' => '   ']);
        $this->assertSame([], $cleared->tags);
        $this->assertNull($cleared->notes);
    }

    public function test_listing_filters_by_tag_and_search_matches_tags_within_owner_scope(): void
    {
        $user = $this->verifiedUser();
        $other = $this->verifiedUser();

        $alpha = Endpoint::factory()->create(['user_id' => $user->id, 'label' => 'Alpha API', 'hostname' => 'alpha.example.test', 'tags' => ['production', 'payments']]);
        $beta = Endpoint::factory()->create(['user_id' => $user->id, 'label' => 'Beta', 'hostname' => 'beta.example.test', 'tags' => ['production', 'internal']]);
        $gamma = Endpoint::factory()->create(['user_id' => $user->id, 'label' => 'Gamma', 'hostname' => 'gamma.example.test', 'tags' => ['staging']]);
        Endpoint::factory()->create(['user_id' => $other->id, 'label' => 'Foreign', 'hostname' => 'foreign.example.test', 'tags' => ['production']]);

        $listing = app(EndpointListing::class);
        $views = $listing->views($user);

        $this->assertCount(3, $views);
        $this->assertSame(
            ['production' => 2, 'internal' => 1, 'payments' => 1, 'staging' => 1],
            $listing->tagCounts($views),
        );

        $production = $listing->filter($views, ['tag' => 'Production']);
        $this->assertSame([$alpha->id, $beta->id], $production->pluck('endpoint.id')->all());

        $byTagSearch = $listing->filter($views, ['search' => 'paymen']);
        $this->assertSame([$alpha->id], $byTagSearch->pluck('endpoint.id')->all());

        $combined = $listing->filter($views, ['tag' => 'production', 'search' => 'gamma']);
        $this->assertCount(0, $combined);

        $staging = $listing->filter($views, ['tag' => 'staging']);
        $this->assertSame([$gamma->id], $staging->pluck('endpoint.id')->all());

        // Paginator carries the tag filter into query strings.
        $paginator = $listing->paginate($user, ['tag' => 'production'], 12, null, 1);
        $this->assertSame(2, $paginator->total());
        $this->assertStringContainsString('tag=production', $paginator->url(1));
    }

    public function test_create_and_edit_pages_persist_tags_and_notes(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        Livewire::test('pages::endpoints.create')
            ->set('hostname', 'tagged.example.com')
            ->set('tags', 'Ops, Billing')
            ->set('notes', "Renewal owner: platform\nRunbook: wiki")
            ->call('save')
            ->assertHasNoErrors();

        $endpoint = Endpoint::query()->where('hostname', 'tagged.example.com')->firstOrFail();
        $this->assertSame(['ops', 'billing'], $endpoint->tags);
        $this->assertSame("Renewal owner: platform\nRunbook: wiki", $endpoint->notes);

        Livewire::test('pages::endpoints.edit', ['endpoint' => $endpoint])
            ->assertSet('tags', 'ops, billing')
            ->assertSet('notes', "Renewal owner: platform\nRunbook: wiki")
            ->set('tags', 'ops, production')
            ->set('notes', 'Updated runbook link')
            ->call('save')
            ->assertHasNoErrors();

        $endpoint->refresh();
        $this->assertSame(['ops', 'production'], $endpoint->tags);
        $this->assertSame('Updated runbook link', $endpoint->notes);
        $this->assertSame('tagged.example.com', $endpoint->hostname);
    }

    public function test_create_and_edit_pages_show_tag_and_note_validation_errors(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        Livewire::test('pages::endpoints.create')
            ->set('hostname', 'invalid-tag.example.com')
            ->set('tags', 'bad$tag')
            ->call('save')
            ->assertHasErrors('tags');

        $this->assertSame(0, Endpoint::query()->where('hostname', 'invalid-tag.example.com')->count());

        $endpoint = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'valid.example.com', 'tags' => ['keep'], 'notes' => 'Keep me']);

        Livewire::test('pages::endpoints.edit', ['endpoint' => $endpoint])
            ->set('notes', str_repeat('n', 2001))
            ->call('save')
            ->assertHasErrors('notes');

        $endpoint->refresh();
        $this->assertSame(['keep'], $endpoint->tags);
        $this->assertSame('Keep me', $endpoint->notes);
    }

    public function test_index_shows_tag_chips_and_filters_by_tag(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'alpha.example.test', 'tags' => ['production']]);
        Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'staging.example.test', 'tags' => ['staging']]);

        Livewire::test('pages::endpoints.index')
            ->assertSee('alpha.example.test')
            ->assertSee('staging.example.test')
            ->assertSee('production')
            ->assertSee('staging')
            ->call('filterByTag', 'production')
            ->assertSet('tag', 'production')
            ->assertSee('alpha.example.test')
            ->assertDontSee('staging.example.test')
            ->call('filterByTag', 'production')
            ->assertSet('tag', '')
            ->assertSee('staging.example.test');
    }

    public function test_bulk_pause_and_resume_are_owner_scoped_and_reported_honestly(): void
    {
        $me = $this->verifiedUser();
        $other = $this->verifiedUser();
        $this->actingAs($me);

        $first = Endpoint::factory()->create(['user_id' => $me->id, 'hostname' => 'one.example.test', 'enabled' => true]);
        $second = Endpoint::factory()->create(['user_id' => $me->id, 'hostname' => 'two.example.test', 'enabled' => true]);
        $foreign = Endpoint::factory()->create(['user_id' => $other->id, 'hostname' => 'foreign.example.test', 'enabled' => true]);

        Livewire::test('pages::endpoints.index')
            ->set('selected', [$first->id, $second->id, $foreign->id])
            ->call('bulkPause')
            ->assertSet('selected', [])
            ->assertSet('feedbackTone', 'success')
            ->assertSee('2 endpoints paused');

        $this->assertFalse($first->fresh()->enabled);
        $this->assertFalse($second->fresh()->enabled);
        $this->assertTrue($foreign->fresh()->enabled);

        // Already paused selection reports no changes.
        Livewire::test('pages::endpoints.index')
            ->set('selected', [$first->id])
            ->call('bulkPause')
            ->assertSet('feedbackTone', 'info')
            ->assertSee('already paused');

        // Foreign-only selection changes nothing and does not reveal ownership.
        Livewire::test('pages::endpoints.index')
            ->set('selected', [$foreign->id])
            ->call('bulkResume')
            ->assertSet('feedbackTone', 'info');
        $this->assertTrue($foreign->fresh()->enabled);

        $now = now();
        $first->update(['next_check_at' => $now->copy()->subDay()]);
        $second->update(['next_check_at' => $now->copy()->subDay()]);
        $third = Endpoint::factory()->create(['user_id' => $me->id, 'hostname' => 'three.example.test', 'enabled' => true, 'next_check_at' => $now->copy()->addHours(6)]);
        $alreadyEnabledNext = $third->next_check_at->getTimestamp();

        Livewire::test('pages::endpoints.index')
            ->set('selected', [$first->id, $second->id, $third->id])
            ->call('bulkResume')
            ->assertSet('feedbackTone', 'success')
            ->assertSee('2 endpoints enabled');

        $this->assertTrue($first->fresh()->enabled);
        $this->assertTrue($second->fresh()->enabled);
        $this->assertGreaterThanOrEqual($now->getTimestamp(), $first->fresh()->next_check_at->getTimestamp());
        $this->assertSame($alreadyEnabledNext, $third->fresh()->next_check_at->getTimestamp());
    }

    public function test_bulk_check_queues_enabled_owned_endpoints_and_skips_paused_and_foreign(): void
    {
        Queue::fake();
        $me = $this->verifiedUser();
        $other = $this->verifiedUser();
        $this->actingAs($me);

        $enabled = Endpoint::factory()->create(['user_id' => $me->id, 'hostname' => 'enabled.example.test', 'enabled' => true]);
        $paused = Endpoint::factory()->disabled()->create(['user_id' => $me->id, 'hostname' => 'paused.example.test']);
        $foreign = Endpoint::factory()->create(['user_id' => $other->id, 'hostname' => 'foreign.example.test', 'enabled' => true]);

        Livewire::test('pages::endpoints.index')
            ->set('selected', [$enabled->id, $paused->id, $foreign->id])
            ->call('bulkCheck')
            ->assertSet('selected', [])
            ->assertSet('feedbackTone', 'success')
            ->assertSee('1 check queued')
            ->assertSee('1 paused and skipped');

        $this->assertSame(1, $enabled->checkRuns()->count());
        $this->assertSame(CheckTrigger::Manual, $enabled->checkRuns()->firstOrFail()->trigger);
        $this->assertSame(0, $paused->checkRuns()->count());
        $this->assertSame(0, $foreign->checkRuns()->count());
        Queue::assertPushed(RunCheckJob::class, 1);
    }

    public function test_bulk_delete_removes_only_selected_owned_endpoints_with_history(): void
    {
        $me = $this->verifiedUser();
        $other = $this->verifiedUser();
        $this->actingAs($me);

        [$first] = $this->endpointWithResult($me, ['hostname' => 'first.example.test']);
        $second = Endpoint::factory()->create(['user_id' => $me->id, 'hostname' => 'second.example.test']);
        $keep = Endpoint::factory()->create(['user_id' => $me->id, 'hostname' => 'keep.example.test']);
        $foreign = Endpoint::factory()->create(['user_id' => $other->id, 'hostname' => 'foreign.example.test']);

        Livewire::test('pages::endpoints.index')
            ->set('selected', [$first->id, $foreign->id])
            ->call('bulkDelete')
            ->assertSet('selected', [])
            ->assertSet('feedbackTone', 'success')
            ->assertSee('1 endpoint deleted along with check history');

        $this->assertNull(Endpoint::query()->find($first->id));
        $this->assertSame(0, CheckResult::query()->where('endpoint_id', $first->id)->count());
        $this->assertNotNull($second->fresh());
        $this->assertNotNull($keep->fresh());
        $this->assertNotNull($foreign->fresh());
    }

    public function test_tag_filter_on_index_is_reflected_in_the_export_link(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'export.example.test', 'tags' => ['production']]);

        Livewire::test('pages::endpoints.index')
            ->set('tag', 'production')
            ->assertSee('Export CSV')
            ->assertSee('tag=production', false);
    }

    public function test_csv_export_contains_only_owner_endpoints_and_respects_filters(): void
    {
        $me = $this->verifiedUser();
        $other = $this->verifiedUser();
        $this->actingAs($me);

        [$healthy] = $this->endpointWithResult($me, [
            'label' => 'Healthy Site',
            'hostname' => 'healthy.example.test',
            'tags' => ['production', 'edge'],
            'notes' => 'Renewal owner: platform',
        ], [
            'leaf_fingerprint_sha256' => str_repeat('a', 64),
        ]);

        $paused = Endpoint::factory()->disabled()->create([
            'user_id' => $me->id,
            'label' => 'Paused Site',
            'hostname' => 'paused.example.test',
            'tags' => ['staging'],
        ]);

        Endpoint::factory()->create([
            'user_id' => $other->id,
            'label' => 'Foreign Site',
            'hostname' => 'foreign.example.test',
            'tags' => ['production'],
        ]);

        $response = $this->get(route('endpoints.export'));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('attachment; filename=certwatch-endpoints-', (string) $response->headers->get('content-disposition'));

        $content = $response->streamedContent();
        $lines = array_values(array_filter(preg_split('/\r\n|\n/', trim($content)) ?: []));
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), $lines);

        $this->assertSame([
            'Name',
            'Hostname',
            'Port',
            'Status',
            'Status Label',
            'Stale',
            'Days Remaining',
            'Valid From (UTC)',
            'Valid Until (UTC)',
            'Last Checked (UTC)',
            'Interval (minutes)',
            'Enabled',
            'Tags',
            'Latest Leaf SHA-256',
            'Notes',
        ], $rows[0]);

        $byHost = [];

        foreach (array_slice($rows, 1) as $row) {
            $byHost[$row[1]] = $row;
        }

        $this->assertArrayHasKey('healthy.example.test', $byHost);
        $this->assertArrayHasKey('paused.example.test', $byHost);
        $this->assertArrayNotHasKey('foreign.example.test', $byHost);

        $healthyRow = $byHost['healthy.example.test'];
        $this->assertSame('Healthy Site', $healthyRow[0]);
        $this->assertSame('443', $healthyRow[2]);
        $this->assertSame('healthy', $healthyRow[3]);
        $this->assertSame('Healthy', $healthyRow[4]);
        $this->assertSame('no', $healthyRow[5]);
        $this->assertSame('yes', $healthyRow[11]);
        $this->assertSame('production; edge', $healthyRow[12]);
        $this->assertSame(str_repeat('a', 64), $healthyRow[13]);
        $this->assertSame('Renewal owner: platform', $healthyRow[14]);

        $this->assertSame('paused', $byHost['paused.example.test'][3]);
        $this->assertSame('no', $byHost['paused.example.test'][11]);

        // Status filter.
        $pausedCsv = $this->get(route('endpoints.export', ['status' => 'paused']))->streamedContent();
        $this->assertStringContainsString('paused.example.test', $pausedCsv);
        $this->assertStringNotContainsString('healthy.example.test', $pausedCsv);

        // Tag filter.
        $tagCsv = $this->get(route('endpoints.export', ['tag' => 'production']))->streamedContent();
        $this->assertStringContainsString('healthy.example.test', $tagCsv);
        $this->assertStringNotContainsString('paused.example.test', $tagCsv);

        // Search filter (q mirrors the index URL parameter).
        $searchCsv = $this->get(route('endpoints.export', ['q' => 'paused']))->streamedContent();
        $this->assertStringContainsString('paused.example.test', $searchCsv);
        $this->assertStringNotContainsString('healthy.example.test', $searchCsv);
        $this->assertNotNull($paused->fresh());
    }

    public function test_csv_export_neutralizes_spreadsheet_formula_injection(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        Endpoint::factory()->create([
            'user_id' => $user->id,
            'label' => '=SUM(1,2)',
            'hostname' => 'formula.example.test',
            'notes' => '@cmd|calc',
            'tags' => ['formula'],
        ]);

        $content = $this->get(route('endpoints.export'))->streamedContent();

        $this->assertStringContainsString('"\'=SUM(1,2)"', $content);
        $this->assertStringContainsString("'@cmd|calc", $content);
        $this->assertStringNotContainsString(',=SUM(1,2),', $content);
    }

    public function test_csv_export_requires_authentication_and_verified_email(): void
    {
        $this->get(route('endpoints.export'))->assertRedirect(route('login'));

        $unverified = User::factory()->unverified()->create();
        $this->actingAs($unverified)->get(route('endpoints.export'))->assertRedirect(route('verification.notice'));
    }

    public function test_endpoint_detail_page_shows_tags_notes_and_certificate_changes(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        $oldFingerprint = hash('sha256', 'old-cert');
        $newFingerprint = hash('sha256', 'new-cert');

        // Older result with the previous certificate, then a newer result that changed.
        [$endpoint, $older] = $this->endpointWithResult($user, [
            'hostname' => 'detail.example.test',
            'label' => 'Detail Site',
            'tags' => ['production', 'payments'],
            'notes' => 'Renewal owner: platform',
        ], [
            'observed_at' => now()->subHours(2),
            'leaf_fingerprint_sha256' => $oldFingerprint,
        ]);

        $run = CheckRun::factory()->completed()->create(['endpoint_id' => $endpoint->id]);
        $newer = CheckResult::factory()->create([
            'check_run_id' => $run->id,
            'endpoint_id' => $endpoint->id,
            'observed_at' => now()->subMinutes(5),
            'valid_from' => now()->subDays(1),
            'valid_until' => now()->addDays(90),
            'leaf_fingerprint_sha256' => $newFingerprint,
            'previous_leaf_fingerprint_sha256' => $oldFingerprint,
            'certificate_changed' => true,
        ]);
        $endpoint->update(['latest_check_id' => $newer->id, 'last_checked_at' => $newer->observed_at]);

        $this->get(route('endpoints.show', $endpoint))
            ->assertOk()
            ->assertSee('Detail Site')
            ->assertSee('production')
            ->assertSee('payments')
            ->assertSee('Renewal owner: platform')
            ->assertSee('Certificate changes')
            ->assertSee('Leaf certificate changed')
            ->assertSee(substr($oldFingerprint, 0, 12))
            ->assertSee(substr($newFingerprint, 0, 12))
            ->assertSee('Changed');

        // An unchanged endpoint does not render the changes section.
        [$plain] = $this->endpointWithResult($user, ['hostname' => 'plain.example.test']);
        $this->get(route('endpoints.show', $plain))
            ->assertOk()
            ->assertDontSee('Certificate changes');
    }

    public function test_alert_preferences_page_persists_certificate_change_toggle_and_filters_its_deliveries(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user);

        $endpoint = Endpoint::factory()->create(['user_id' => $user->id, 'hostname' => 'alerts.example.test']);

        AlertDelivery::factory()->create([
            'user_id' => $user->id,
            'endpoint_id' => $endpoint->id,
            'notification_type' => NotificationType::CertificateChange,
            'state' => DeliveryState::Sent,
            'sent_at' => now(),
        ]);
        AlertDelivery::factory()->create([
            'user_id' => $user->id,
            'endpoint_id' => $endpoint->id,
            'notification_type' => NotificationType::Incident,
            'state' => DeliveryState::Sent,
            'sent_at' => now(),
        ]);

        Livewire::test('pages::alerts.index')
            ->assertSet('certificate_change_alerts_enabled', true)
            ->set('certificate_change_alerts_enabled', false)
            ->call('savePreferences')
            ->assertHasNoErrors()
            ->set('deliveryType', 'certificate_change')
            ->assertViewHas('deliveries', function ($deliveries): bool {
                return $deliveries->total() === 1
                    && $deliveries->first()->notification_type === NotificationType::CertificateChange;
            });

        $this->assertFalse($user->fresh()->ensureAlertPreference()->certificate_change_alerts_enabled);
    }
}
