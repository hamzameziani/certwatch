<?php

use App\Models\Endpoint;
use App\Models\IncidentState;
use App\Services\Endpoints\EndpointListing;
use App\Services\Status\StatusEngine;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] class extends Component
{
    public function with(): array
    {
        $user = auth()->user();
        $listing = app(EndpointListing::class);
        $status = app(StatusEngine::class);

        $views = $listing->views($user);
        $summary = $listing->summary($user, $views);

        // Most urgent endpoints first (problems, then stale, then expiring).
        $attention = $listing->filter($views, ['status' => 'attention', 'sort' => 'status'])->take(5)->values();

        $thresholds = $user->ensureAlertPreference()->expiry_threshold_days ?? config('certwatch.default_thresholds', [30, 14, 7, 1]);

        $openIncidents = IncidentState::query()
            ->where('currently_open', true)
            ->whereHas('endpoint', fn ($query) => $query->where('user_id', $user->id))
            ->with(['endpoint.latestCheck'])
            ->orderByDesc('opened_at')
            ->limit(5)
            ->get()
            ->map(function (IncidentState $incident) use ($status, $thresholds): array {
                $endpoint = $incident->endpoint;

                return [
                    'incident' => $incident,
                    'endpoint' => $endpoint,
                    'report' => $endpoint ? $status->evaluate($endpoint, $endpoint->latestCheck, $thresholds) : null,
                ];
            });

        $recentResults = \App\Models\CheckResult::query()
            ->whereIn('endpoint_id', $user->endpoints()->select('id'))
            ->with('endpoint')
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return [
            'summary' => $summary,
            'attention' => $attention,
            'openIncidents' => $openIncidents,
            'recentResults' => $recentResults,
            'hasEndpoints' => $summary['total'] > 0,
        ];
    }
};
?>

<div>
    <x-ui.page-header
        title="Dashboard"
        description="Current certificate state across the endpoints you monitor. All times are UTC."
        eyebrow="Overview"
    >
        <x-slot:actions>
            <x-ui.button :href="route('endpoints.create')" wire:navigate>
                <x-ui.icon name="plus" class="h-4 w-4" />
                Add endpoint
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @if (! $hasEndpoints)
        <x-ui.empty-state
            title="Start monitoring your first certificate"
            description="Add a public hostname and port. CertWatch will schedule checks, verify the certificate independently, and email you when it is expiring, invalid or unreachable."
            icon="shield"
        >
            <x-ui.button :href="route('endpoints.create')" wire:navigate>
                <x-ui.icon name="plus" class="h-4 w-4" />
                Add your first endpoint
            </x-ui.button>
            <x-ui.button :href="route('alerts.index')" variant="secondary" wire:navigate>
                Review alert preferences
            </x-ui.button>
        </x-ui.empty-state>

        <div class="mt-6 rounded-lg border border-line bg-surface p-5 text-sm leading-6 text-ink-muted shadow-card">
            <h2 class="text-sm font-semibold text-ink">How monitoring works</h2>
            <ol class="mt-3 grid gap-3 sm:grid-cols-3">
                <li><span class="font-semibold text-ink-soft">1. Add a target.</span> Public hostnames on ports {{ implode(' or ', config('certwatch.allowed_ports')) }} only.</li>
                <li><span class="font-semibold text-ink-soft">2. Checks run in the background.</span> A scheduler reserves due endpoints and a queue worker performs each check.</li>
                <li><span class="font-semibold text-ink-soft">3. You get honest alerts.</span> Expiry thresholds and incident/recovery emails are recorded in delivery history.</li>
            </ol>
        </div>
    @else
        <section aria-labelledby="summary-heading">
            <h2 id="summary-heading" class="sr-only">Summary</h2>
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <x-ui.stat label="Monitored" :value="$summary['total']" :hint="$summary['paused'].' paused · '.$summary['pending'].' pending first check'" :href="route('endpoints.index')" />
                <x-ui.stat label="Verified OK" :value="$summary['verified_ok']" hint="Healthy or expiring, verified and fresh" tone="ok" :href="route('endpoints.index', ['status' => 'healthy'])" />
                <x-ui.stat label="Needs attention" :value="$summary['attention']" :hint="$summary['open_incidents'] > 0 ? $summary['open_incidents'].' open incident(s) · problems or stale results' : 'Problems or stale results'" :tone="$summary['attention'] > 0 ? 'danger' : 'neutral'" :href="route('endpoints.index', ['status' => 'attention'])" />
                <x-ui.stat label="Stale results" :value="$summary['stale']" hint="No fresh result within max(2×interval, 2h)" :tone="$summary['stale'] > 0 ? 'warn' : 'neutral'" :href="route('endpoints.index', ['status' => 'stale'])" />
            </div>

            <div class="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-ink-muted">
                <span>Healthy: {{ $summary['healthy'] }}</span>
                <span>Expiring: {{ $summary['expiring'] }}</span>
                <span>Verification failed: {{ $summary['invalid'] }}</span>
                <span>Expired: {{ $summary['expired'] }}</span>
                <span>Not yet valid: {{ $summary['not_yet_valid'] }}</span>
                <span>Check failed: {{ $summary['check_failed'] }}</span>
            </div>
        </section>

        <div class="mt-6 grid gap-6 lg:grid-cols-[1.25fr_0.75fr]">
            <section aria-labelledby="attention-heading" class="min-w-0">
                <x-ui.card padding="p-0">
                    <div class="flex items-center justify-between gap-3 border-b border-line px-5 py-4">
                        <div>
                            <h2 id="attention-heading" class="text-sm font-semibold text-ink">Needs attention</h2>
                            <p class="mt-0.5 text-xs text-ink-muted">Endpoints in a problem state or with stale results, most urgent first.</p>
                        </div>
                        <a href="{{ route('endpoints.index', ['status' => 'attention']) }}" wire:navigate class="cw-link shrink-0 text-xs">View all</a>
                    </div>

                    @if ($attention->isEmpty())
                        <div class="px-5 py-8 text-center">
                            <p class="text-sm font-medium text-ink">Nothing needs attention right now.</p>
                            <p class="mt-1 text-xs text-ink-muted">Every enabled endpoint has a fresh, verified result outside its alert thresholds.</p>
                        </div>
                    @else
                        <ul role="list" class="divide-y divide-line">
                            @foreach ($attention as $view)
                                @php $endpoint = $view->endpoint; @endphp
                                <li class="flex flex-col gap-2 px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between">
                                    <div class="min-w-0">
                                        <a href="{{ route('endpoints.show', $endpoint) }}" wire:navigate class="truncate text-sm font-semibold text-ink hover:text-brand-strong">{{ $view->name() }}</a>
                                        <p class="cw-mono mt-0.5 truncate text-xs text-ink-muted">{{ $endpoint->target() }}</p>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                                        <x-ui.status-badge :status="$view->report->status" :stale="$view->report->stale" />
                                        <span class="text-xs tabular-nums text-ink-muted">
                                            @if ($view->report->remainingSeconds !== null)
                                                {{ app(\App\Services\Status\StatusEngine::class)->formatRemainingDays($view->report->remainingSeconds) }} left
                                            @else
                                                Remaining time unknown
                                            @endif
                                        </span>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            </section>

            <section aria-labelledby="incidents-heading" class="min-w-0">
                <x-ui.card padding="p-0">
                    <div class="border-b border-line px-5 py-4">
                        <h2 id="incidents-heading" class="text-sm font-semibold text-ink">Open incidents</h2>
                        <p class="mt-0.5 text-xs text-ink-muted">One incident per endpoint until a later verified healthy result closes it.</p>
                    </div>

                    @if ($openIncidents->isEmpty())
                        <div class="px-5 py-8 text-center">
                            <p class="text-sm font-medium text-ink">No open incidents.</p>
                            <p class="mt-1 text-xs text-ink-muted">Incidents open when a check reports expired, not yet valid, verification failed or check failed.</p>
                        </div>
                    @else
                        <ul role="list" class="divide-y divide-line">
                            @foreach ($openIncidents as $item)
                                @php $endpoint = $item['endpoint']; $incident = $item['incident']; @endphp
                                <li class="px-5 py-3.5">
                                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between sm:gap-3">
                                        <div class="min-w-0">
                                            <a href="{{ route('endpoints.show', $endpoint) }}" wire:navigate class="block truncate text-sm font-semibold text-ink hover:text-brand-strong">{{ $endpoint->displayName() }}</a>
                                            <p class="cw-mono mt-0.5 truncate text-xs text-ink-muted">{{ $endpoint->target() }}</p>
                                        </div>
                                        @if ($item['report'])
                                            <span class="shrink-0">
                                                <x-ui.status-badge :status="$item['report']->status" :stale="$item['report']->stale" />
                                            </span>
                                        @endif
                                    </div>
                                    <p class="mt-1.5 text-xs text-ink-muted">
                                        Opened <x-ui.time :value="$incident->opened_at" /> · generation {{ $incident->generation }}
                                    </p>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            </section>
        </div>

        <section class="mt-6" aria-labelledby="recent-heading">
            <x-ui.card padding="p-0">
                <div class="border-b border-line px-5 py-4">
                    <h2 id="recent-heading" class="text-sm font-semibold text-ink">Recent check results</h2>
                    <p class="mt-0.5 text-xs text-ink-muted">The five most recently completed checks across your endpoints.</p>
                </div>

                @if ($recentResults->isEmpty())
                    <div class="px-5 py-8 text-center text-sm text-ink-muted">
                        No check has completed yet. Checks are picked up by the queue worker after the scheduler reserves them; you can also request a check from an endpoint page.
                    </div>
                @else
                    <ul role="list" class="divide-y divide-line">
                        @foreach ($recentResults as $result)
                            @php
                                $outcome = match (true) {
                                    $result->observation_outcome === \App\Enums\ObservationOutcome::Inconsistent => 'Inconsistent handshakes',
                                    $result->network_outcome !== \App\Enums\NetworkOutcome::Ok && $result->observation_outcome !== \App\Enums\ObservationOutcome::Captured => $result->network_outcome->label(),
                                    $result->verification_outcome === \App\Enums\VerificationOutcome::Verified => 'Verified',
                                    $result->verification_outcome === \App\Enums\VerificationOutcome::Failed => 'Verification failed',
                                    default => 'Indeterminate / check failed',
                                };
                                $tone = $result->verification_outcome === \App\Enums\VerificationOutcome::Verified && $result->observation_outcome === \App\Enums\ObservationOutcome::Captured && $result->network_outcome === \App\Enums\NetworkOutcome::Ok ? 'ok' : 'danger';
                            @endphp
                            <li class="flex flex-col gap-1.5 px-5 py-3 sm:flex-row sm:items-center sm:justify-between">
                                <div class="min-w-0">
                                    <a href="{{ route('endpoints.show', $result->endpoint_id) }}" wire:navigate class="truncate text-sm font-semibold text-ink hover:text-brand-strong">{{ $result->endpoint?->displayName() ?? 'Deleted endpoint' }}</a>
                                    <p class="cw-mono mt-0.5 truncate text-xs text-ink-muted">{{ $result->endpoint?->target() }}</p>
                                </div>
                                <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                                    <span class="inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-xs font-semibold {{ $tone === 'ok' ? 'border-ok-line bg-ok-soft text-ok' : 'border-danger-line bg-danger-soft text-danger-strong' }}">
                                        {{ $outcome }}
                                    </span>
                                    <span class="text-xs text-ink-muted"><x-ui.time :value="$result->observed_at" /></span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
        </section>
    @endif
</div>
