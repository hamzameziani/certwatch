<?php

use App\Models\CheckResult;
use App\Models\IncidentState;
use App\Services\Dashboard\DashboardInsights;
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
        $insights = app(DashboardInsights::class)->build($user, $views, $summary);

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

        $recentResults = CheckResult::query()
            ->whereIn('endpoint_id', $user->endpoints()->select('id'))
            ->with('endpoint')
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return [
            'summary' => $summary,
            'insights' => $insights,
            'attention' => $attention,
            'openIncidents' => $openIncidents,
            'recentResults' => $recentResults,
            'hasEndpoints' => $summary['total'] > 0,
            'statusEngine' => $status,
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
            <x-ui.button :href="route('endpoints.index')" variant="secondary" wire:navigate>
                <x-ui.icon name="layers" class="h-4 w-4" />
                Endpoints
            </x-ui.button>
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
                <li><span class="font-semibold text-ink-soft">3. You get honest alerts.</span> Expiry thresholds, incident, recovery and certificate-change emails are recorded in delivery history.</li>
            </ol>
        </div>
    @else
        <section aria-labelledby="summary-heading">
            <h2 id="summary-heading" class="sr-only">Summary</h2>
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <x-ui.stat label="Monitored" :value="$summary['total']" icon="shield" :hint="$summary['paused'].' paused · '.$summary['pending'].' pending first check'" :href="route('endpoints.index')" />
                <x-ui.stat label="Verified OK" :value="$summary['verified_ok']" icon="check" hint="Healthy or expiring, verified and fresh" tone="ok" :href="route('endpoints.index', ['status' => 'healthy'])" />
                <x-ui.stat label="Needs attention" :value="$summary['attention']" icon="warning" :hint="$summary['open_incidents'] > 0 ? $summary['open_incidents'].' open incident(s) · problems or stale results' : 'Problems or stale results'" :tone="$summary['attention'] > 0 ? 'danger' : 'neutral'" :href="route('endpoints.index', ['status' => 'attention'])" />
                <x-ui.stat label="Stale results" :value="$summary['stale']" icon="clock" hint="No fresh result within max(2× interval, 2h)" :tone="$summary['stale'] > 0 ? 'warn' : 'neutral'" :href="route('endpoints.index', ['status' => 'stale'])" />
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

        <section class="mt-6 grid gap-4 xl:grid-cols-[1.35fr_0.65fr]" aria-label="Portfolio overview">
            <x-ui.card class="overflow-hidden">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="cw-eyebrow">Portfolio health</p>
                        <h2 class="mt-2 text-base font-semibold tracking-[-0.01em] text-ink">Certificate coverage at a glance</h2>
                        <p class="mt-1 text-xs leading-5 text-ink-muted">Fresh, verified certificates are the only ones counted toward coverage. Stale and problem states always stay visible.</p>
                    </div>
                    <span class="rounded-full border border-line bg-subtle/70 px-2.5 py-1 font-mono text-[0.65rem] uppercase tracking-[0.1em] text-ink-muted">{{ $insights['coverage']['enabled'] }} / {{ $summary['total'] }} enabled</span>
                </div>

                @php
                    $coveragePercent = (int) $insights['coverage']['percent'];
                    $coverageDegrees = max(0, min(360, $coveragePercent * 3.6));
                    $checkRate = $insights['checks24h']['success_rate'];
                    $bucketColors = [
                        'danger' => 'bg-danger',
                        'warn' => 'bg-warn',
                        'brand' => 'bg-brand',
                        'ok' => 'bg-ok',
                        'muted' => 'bg-line-strong',
                    ];
                @endphp

                <div class="mt-5 grid gap-5 sm:grid-cols-[auto_1fr] sm:items-center">
                    <div
                        class="relative flex h-32 w-32 items-center justify-center rounded-full"
                        style="background: conic-gradient(var(--color-ok) {{ $coverageDegrees }}deg, var(--color-line) {{ $coverageDegrees }}deg 360deg);"
                        role="img"
                        aria-label="{{ $coveragePercent }} percent of endpoints are fresh and verified"
                    >
                        <div class="flex h-[6.5rem] w-[6.5rem] flex-col items-center justify-center rounded-full border border-line bg-surface shadow-card">
                            <span class="text-2xl font-semibold leading-none tracking-[-0.04em] tabular-nums text-ink">{{ $coveragePercent }}%</span>
                            <span class="mt-1.5 text-center text-[0.6rem] font-semibold uppercase leading-tight tracking-[0.1em] text-ink-muted">fresh &amp;<br>verified</span>
                        </div>
                    </div>

                    <div class="min-w-0 space-y-4">
                        <div class="grid grid-cols-2 gap-3">
                            <div class="cw-inset px-3.5 py-3">
                                <p class="cw-kicker">Covered</p>
                                <p class="mt-1.5 text-xl font-semibold tabular-nums text-ok">{{ $insights['coverage']['verified_ok'] }}<span class="text-sm font-normal text-ink-muted"> / {{ $summary['total'] }}</span></p>
                                <p class="mt-0.5 text-xs text-ink-muted">fresh, verified certificates</p>
                            </div>
                            <div class="cw-inset px-3.5 py-3">
                                <p class="cw-kicker">Checks · 24h</p>
                                <p class="mt-1.5 text-xl font-semibold tabular-nums text-ink">{{ $insights['checks24h']['total'] }}</p>
                                <p class="mt-0.5 text-xs text-ink-muted">{{ $insights['checks24h']['failed'] }} not verified</p>
                            </div>
                        </div>

                        <div>
                            @if ($checkRate !== null)
                                <div class="flex items-center justify-between gap-3 text-xs">
                                    <span class="font-medium text-ink-soft">Check success rate · last 24h</span>
                                    <span class="font-mono font-semibold tabular-nums {{ $checkRate >= 90 ? 'text-ok' : ($checkRate >= 70 ? 'text-warn' : 'text-danger-strong') }}">{{ $checkRate }}%</span>
                                </div>
                                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-void ring-1 ring-inset ring-line" role="img" aria-label="{{ $checkRate }} percent of checks were verified in the last 24 hours">
                                    <span class="block h-full rounded-full {{ $checkRate >= 90 ? 'bg-ok' : ($checkRate >= 70 ? 'bg-warn' : 'bg-danger') }}" style="width: {{ $checkRate }}%"></span>
                                </div>
                                <p class="mt-1.5 text-xs leading-5 text-ink-muted">{{ $insights['checks24h']['verified'] }} of {{ $insights['checks24h']['total'] }} completed checks passed network, observation and verification in the last 24 hours.</p>
                            @else
                                <p class="text-xs leading-5 text-ink-muted">No completed checks in the last 24 hours. Coverage reflects the latest completed result instead.</p>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="mt-6 border-t border-line pt-5">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="text-sm font-semibold text-ink">Expiry horizon</h3>
                        <p class="text-xs text-ink-muted">Time remaining to each captured certificate's expiry date.</p>
                    </div>

                    <div class="mt-3 flex h-2.5 w-full overflow-hidden rounded-full bg-void ring-1 ring-inset ring-line" role="img" aria-label="Distribution of endpoints by time until certificate expiry">
                        @foreach ($insights['expiryBuckets'] as $bucket)
                            @if ($bucket['count'] > 0)
                                <span
                                    class="{{ $bucketColors[$bucket['tone']] ?? 'bg-line-strong' }} h-full border-r border-canvas/70 last:border-r-0"
                                    style="width: {{ $bucket['percent'] }}%; min-width: 0.5rem"
                                    title="{{ $bucket['label'] }}: {{ $bucket['count'] }}"
                                ></span>
                            @endif
                        @endforeach
                    </div>

                    <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-2.5 sm:grid-cols-3 lg:grid-cols-6">
                        @foreach ($insights['expiryBuckets'] as $bucket)
                            <div class="min-w-0">
                                <dt class="flex items-center gap-1.5 text-[0.6875rem] text-ink-muted">
                                    <span class="h-1.5 w-1.5 shrink-0 rounded-full {{ $bucketColors[$bucket['tone']] ?? 'bg-line-strong' }}" aria-hidden="true"></span>
                                    <span class="truncate">{{ $bucket['label'] }}</span>
                                </dt>
                                <dd class="mt-0.5 pl-3 font-mono text-sm font-semibold tabular-nums text-ink">{{ $bucket['count'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            </x-ui.card>

            <x-ui.card padding="p-0" class="overflow-hidden">
                <div class="flex items-start justify-between gap-3 border-b border-line px-5 py-4">
                    <div>
                        <h2 class="text-sm font-semibold text-ink">Upcoming expirations</h2>
                        <p class="mt-0.5 text-xs text-ink-muted">Fresh, verified certificates expiring soonest.</p>
                    </div>
                    <a href="{{ route('endpoints.index', ['sort' => 'expires']) }}" wire:navigate class="cw-link shrink-0 text-xs">View all</a>
                </div>

                @if ($insights['upcoming']->isEmpty())
                    <div class="px-5 py-8 text-center">
                        <p class="text-sm font-medium text-ink">No verified certificates to list.</p>
                        <p class="mt-1 text-xs leading-5 text-ink-muted">Once a check returns a fresh, verified certificate with coherent dates, it appears here in expiry order.</p>
                    </div>
                @else
                    <ul role="list" class="divide-y divide-line">
                        @foreach ($insights['upcoming'] as $view)
                            @php $endpoint = $view->endpoint; $report = $view->report; @endphp
                            <li class="px-5 py-3.5">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <a href="{{ route('endpoints.show', $endpoint) }}" wire:navigate class="block truncate text-sm font-semibold text-ink hover:text-brand-strong">{{ $view->name() }}</a>
                                        <p class="cw-mono mt-0.5 truncate text-xs text-ink-muted">{{ $endpoint->target() }}</p>
                                    </div>
                                    <div class="shrink-0 text-right">
                                        <p class="font-mono text-sm font-semibold tabular-nums {{ $report->remainingDays !== null && $report->remainingDays <= 7 ? 'text-danger' : ($report->remainingDays !== null && $report->remainingDays <= 30 ? 'text-warn' : 'text-ink') }}">
                                            {{ $view->report->remainingDays !== null ? \App\Support\Format::days($view->report->remainingDays) : 'Unknown' }}
                                        </p>
                                        <p class="mt-0.5 text-[0.6875rem] text-ink-muted">until <x-ui.time :value="$endpoint->latestCheck?->valid_until" format="Y-m-d" /></p>
                                    </div>
                                </div>
                                <div class="mt-2.5 h-1 overflow-hidden rounded-full bg-void ring-1 ring-inset ring-line">
                                    @php
                                        $horizon = max(1, (int) ($report->largestThresholdDays ?? 30));
                                        $remaining = max(0, (int) ($report->remainingSeconds ?? 0));
                                        $window = max($horizon * 86400, $remaining);
                                        $fill = max(2, min(100, (int) round(($remaining / max(1, $window)) * 100)));
                                    @endphp
                                    <span class="block h-full rounded-full {{ ($report->remainingDays ?? 0) <= 7 ? 'bg-danger' : (($report->remainingDays ?? 0) <= 30 ? 'bg-warn' : 'bg-ok') }}" style="width: {{ $fill }}%"></span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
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
                                        @if (count($endpoint->normalizedTags()) > 0)
                                            <div class="mt-1.5 flex flex-wrap gap-1">
                                                @foreach (array_slice($endpoint->normalizedTags(), 0, 3) as $tag)
                                                    <span class="rounded border border-line bg-subtle/70 px-1.5 py-0.5 font-mono text-[0.625rem] text-ink-muted">{{ $tag }}</span>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                    <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                                        <x-ui.status-badge :status="$view->report->status" :stale="$view->report->stale" />
                                        <span class="text-xs tabular-nums text-ink-muted">
                                            @if ($view->report->remainingSeconds !== null)
                                                {{ $statusEngine->formatRemainingDays($view->report->remainingSeconds) }} left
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

        <div class="mt-6 grid gap-6 lg:grid-cols-2">
            <section aria-labelledby="changes-heading" class="min-w-0">
                <x-ui.card padding="p-0">
                    <div class="flex items-center justify-between gap-3 border-b border-line px-5 py-4">
                        <div>
                            <h2 id="changes-heading" class="text-sm font-semibold text-ink">Certificate changes</h2>
                            <p class="mt-0.5 text-xs text-ink-muted">Leaf certificate replacements observed in the last 30 days.</p>
                        </div>
                        @if ($insights['changes']['count_30d'] > 0)
                            <span class="shrink-0 rounded-full border border-brand-line bg-brand-soft px-2.5 py-0.5 font-mono text-[0.68rem] font-semibold text-brand-strong">{{ $insights['changes']['count_30d'] }} in 30d</span>
                        @endif
                    </div>

                    @if ($insights['changes']['items']->isEmpty())
                        <div class="px-5 py-8 text-center">
                            <p class="text-sm font-medium text-ink">No certificate changes observed recently.</p>
                            <p class="mx-auto mt-1 max-w-sm text-xs leading-5 text-ink-muted">When a later check captures a different leaf fingerprint than the previous one, the replacement is listed here and can trigger an email if enabled.</p>
                        </div>
                    @else
                        <ul role="list" class="divide-y divide-line">
                            @foreach ($insights['changes']['items'] as $change)
                                @php $changeEndpoint = $change->endpoint; @endphp
                                <li class="px-5 py-3.5">
                                    <div class="flex flex-col gap-1.5 sm:flex-row sm:items-start sm:justify-between sm:gap-3">
                                        <div class="min-w-0">
                                            @if ($changeEndpoint)
                                                <a href="{{ route('endpoints.show', $changeEndpoint) }}" wire:navigate class="block truncate text-sm font-semibold text-ink hover:text-brand-strong">{{ $changeEndpoint->displayName() }}</a>
                                                <p class="cw-mono mt-0.5 truncate text-xs text-ink-muted">{{ $changeEndpoint->target() }}</p>
                                            @else
                                                <p class="text-sm font-semibold text-ink">Deleted endpoint</p>
                                            @endif
                                        </div>
                                        <span class="shrink-0 text-xs text-ink-muted"><x-ui.time :value="$change->observed_at" /></span>
                                    </div>
                                    <div class="mt-2 flex flex-wrap items-center gap-1.5 font-mono text-[0.68rem] text-ink-muted">
                                        <span class="rounded border border-line bg-subtle/70 px-1.5 py-0.5" title="Previous fingerprint">{{ $change->shortPreviousFingerprint() ?? 'unknown' }}…</span>
                                        <x-ui.icon name="arrow-right" class="h-3 w-3 shrink-0 text-brand" />
                                        <span class="rounded border border-brand-line/70 bg-brand-soft/70 px-1.5 py-0.5 text-brand-strong" title="New fingerprint">{{ $change->shortFingerprint() ?? 'unknown' }}…</span>
                                        @if ($change->valid_until)
                                            <span class="ml-1 font-sans text-xs text-ink-muted">new expiry <x-ui.time :value="$change->valid_until" format="Y-m-d" /></span>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            </section>

            <section aria-labelledby="recent-heading" class="min-w-0">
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
                                        @if ($result->certificate_changed)
                                            <span class="inline-flex items-center gap-1 rounded-full border border-brand-line bg-brand-soft px-2 py-0.5 text-[0.6875rem] font-semibold text-brand-strong">Renewed / changed</span>
                                        @endif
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
        </div>
    @endif
</div>
