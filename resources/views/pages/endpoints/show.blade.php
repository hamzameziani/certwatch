<?php

use App\Enums\EndpointStatus;
use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Models\CheckResult;
use App\Models\Endpoint;
use App\Services\Checks\ManualCheckOutcome;
use App\Services\Checks\ManualCheckService;
use App\Services\Status\StatusEngine;
use App\Support\Format;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Endpoint details')] class extends Component
{
    public Endpoint $endpoint;

    public ?string $feedbackTone = null;

    public ?string $feedbackMessage = null;

    public function mount(Endpoint $endpoint): void
    {
        // Ownership is enforced as a 404 so other accounts cannot probe endpoint IDs.
        abort_unless($endpoint->user_id === auth()->id(), 404);

        $this->endpoint = $endpoint->load('latestCheck');
    }

    public function checkNow(ManualCheckService $manual): void
    {
        $endpoint = auth()->user()->endpoints()->findOrFail($this->endpoint->id);
        Gate::authorize('check', $endpoint);

        $outcome = $manual->request($endpoint, auth()->user());

        $this->feedbackTone = match ($outcome->status) {
            ManualCheckOutcome::STATUS_QUEUED => 'success',
            ManualCheckOutcome::STATUS_ALREADY_ACTIVE => 'info',
            default => 'warn',
        };
        $this->feedbackMessage = $outcome->message;

        $this->endpoint = $endpoint->fresh(['latestCheck']);
    }

    public function with(): array
    {
        $endpoint = auth()->user()->endpoints()->with('latestCheck')->findOrFail($this->endpoint->id);
        $thresholds = auth()->user()->ensureAlertPreference()->expiry_threshold_days ?? config('certwatch.default_thresholds', [30, 14, 7, 1]);
        $statusEngine = app(StatusEngine::class);
        $report = $statusEngine->evaluate($endpoint, $endpoint->latestCheck, $thresholds);

        $activeRun = $endpoint->checkRuns()->whereIn('state', ['queued', 'running'])->orderByDesc('id')->first();
        $lastRun = $endpoint->checkRuns()->orderByDesc('id')->first();

        /** @var \Illuminate\Pagination\LengthAwarePaginator<int, CheckResult> $history */
        $history = $endpoint->results()
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->paginate(10)
            ->withQueryString();

        $changes = $endpoint->results()
            ->where('certificate_changed', true)
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return [
            'endpoint' => $endpoint,
            'latest' => $endpoint->latestCheck,
            'report' => $report,
            'thresholds' => $statusEngine->normalizeThresholds($thresholds),
            'statusEngine' => $statusEngine,
            'activeRun' => $activeRun,
            'lastRun' => $lastRun,
            'history' => $history,
            'changes' => $changes,
        ];
    }
};
?>

@php
    $latest = $latest ?? null;
    $report = $report ?? null;
    $toneClass = static fn (string $tone): string => match ($tone) {
        'ok' => 'border-ok-line bg-ok-soft text-ok',
        'danger' => 'border-danger-line bg-danger-soft text-danger-strong',
        'warn' => 'border-warn-line bg-warn-soft text-warn',
        default => 'border-line bg-subtle text-ink-soft',
    };
@endphp

<div>
    <div class="mb-4">
        <a href="{{ route('endpoints.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm font-medium text-ink-soft hover:text-ink">
            <x-ui.icon name="chevron-left" class="h-4 w-4" />
            Back to endpoints
        </a>
    </div>

    <x-ui.page-header :title="$endpoint->displayName()" :description="null" eyebrow="Endpoint">
        <x-slot:actions>
            @if ($endpoint->enabled)
                <x-ui.button wire:click="checkNow" wire:loading.attr="disabled" wire:target="checkNow">
                    <x-ui.icon name="refresh" class="h-4 w-4" />
                    <span wire:loading.remove wire:target="checkNow">Check now</span>
                    <span wire:loading wire:target="checkNow">Requesting…</span>
                </x-ui.button>
            @else
                <x-ui.button :href="route('endpoints.edit', $endpoint)" variant="secondary" wire:navigate>
                    <x-ui.icon name="play" class="h-4 w-4" />
                    Paused — enable to check
                </x-ui.button>
            @endif
            <x-ui.button :href="route('endpoints.edit', $endpoint)" variant="secondary" wire:navigate>
                <x-ui.icon name="pencil" class="h-4 w-4" />
                Edit
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="mb-5 flex flex-wrap items-center gap-2">
        <span class="cw-mono rounded-md border border-line bg-surface px-2.5 py-1 text-sm font-semibold text-ink">{{ $endpoint->target() }}</span>
        <x-ui.status-badge :status="$report->status" :stale="$report->stale" />
        <span class="text-xs text-ink-muted">Checked every {{ $endpoint->check_interval_minutes }} minutes · times in UTC</span>
    </div>

    @if (count($endpoint->normalizedTags()) > 0 || $endpoint->notes)
        <x-ui.card class="mb-5">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0 flex-1">
                    @if ($endpoint->notes)
                        <h2 class="cw-kicker">Notes</h2>
                        <p class="mt-2 whitespace-pre-line text-sm leading-6 text-ink-soft">{{ $endpoint->notes }}</p>
                    @endif
                </div>
                @if (count($endpoint->normalizedTags()) > 0)
                    <div class="shrink-0">
                        <h2 class="cw-kicker">Tags</h2>
                        <div class="mt-2 flex flex-wrap gap-1.5 sm:justify-end">
                            @foreach ($endpoint->normalizedTags() as $endpointTag)
                                <a href="{{ route('endpoints.index', ['tag' => $endpointTag]) }}" wire:navigate class="rounded-full border border-line bg-subtle/70 px-2 py-0.5 font-mono text-[0.68rem] text-ink-soft transition-colors hover:border-brand-line hover:text-ink">{{ $endpointTag }}</a>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </x-ui.card>
    @endif

    <div aria-live="polite" class="space-y-3">
        @if (session('status'))
            <x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>
        @endif
        @if ($feedbackMessage)
            <x-ui.alert :tone="$feedbackTone ?? 'info'">{{ $feedbackMessage }}</x-ui.alert>
        @endif
        @if ($activeRun)
            <x-ui.alert tone="info" title="A check is {{ $activeRun->state->value === 'running' ? 'running' : 'queued' }}">
                <p>
                    Run #{{ $activeRun->id }} ({{ $activeRun->trigger->value }}, queued <x-ui.time :value="$activeRun->queued_at" />).
                    This page keeps showing the latest <em>completed</em> result until the worker finishes.
                    @if ($activeRun->state->value === 'queued' && $activeRun->queued_at && $activeRun->queued_at->diffInMinutes(now()) >= 5)
                        It has been waiting for a worker for several minutes — check that the queue worker is running.
                    @endif
                </p>
                <p class="mt-2">
                    <button type="button" wire:click="$refresh" class="cw-link text-sm">Refresh this page</button>
                </p>
            </x-ui.alert>
        @endif
    </div>

    <div class="mt-5 grid gap-5 lg:grid-cols-[1.05fr_0.95fr]">
        <x-ui.card>
            <div class="flex items-start gap-3">
                <span class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-full {{ $report->status->tone() === 'ok' ? 'bg-ok-soft text-ok' : ($report->status->tone() === 'danger' ? 'bg-danger-soft text-danger-strong' : ($report->status->tone() === 'warn' ? 'bg-warn-soft text-warn' : 'bg-subtle text-ink-soft')) }}" aria-hidden="true">
                    <x-ui.icon :name="$report->status->tone() === 'ok' ? 'check' : ($report->status->tone() === 'danger' ? 'warning' : ($report->status->tone() === 'warn' ? 'clock' : 'info'))" class="h-5 w-5" />
                </span>
                <div class="min-w-0">
                    <h2 class="text-lg font-semibold text-ink">{{ $report->status->label() }}</h2>
                    <p class="mt-1 text-sm leading-6 text-ink-soft">{{ $report->explanation }}</p>
                </div>
            </div>

            <dl class="mt-5 grid gap-x-6 gap-y-3 border-t border-line pt-4 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-ink-muted">Time remaining</dt>
                    <dd class="mt-0.5 font-medium text-ink">
                        @if ($report->remainingSeconds !== null)
                            {{ $statusEngine->formatRemainingDays($report->remainingSeconds) }}
                            @if ($report->remainingSeconds > 0)
                                <span class="font-normal text-ink-muted">(exact comparison to expiry)</span>
                            @endif
                        @else
                            Unknown — no coherent validity dates captured
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-ink-muted">Freshness</dt>
                    <dd class="mt-0.5 font-medium text-ink">
                        @if ($latest === null)
                            No result yet
                        @elseif ($report->stale)
                            <span class="text-warn">Stale</span>
                            <span class="font-normal text-ink-muted">since <x-ui.time :value="$report->staleAt" /></span>
                        @else
                            Fresh
                            @if ($report->staleAt)
                                <span class="font-normal text-ink-muted">until <x-ui.time :value="$report->staleAt" /></span>
                            @endif
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-ink-muted">Last completed check</dt>
                    <dd class="mt-0.5 text-ink"><x-ui.time :value="$endpoint->last_checked_at" /></dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-ink-muted">Next scheduled check</dt>
                    <dd class="mt-0.5 text-ink">
                        @if ($endpoint->enabled)
                            <x-ui.time :value="$endpoint->next_check_at" />
                        @else
                            <span class="text-ink-muted">None while paused</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-ink-muted">Certificate valid until</dt>
                    <dd class="mt-0.5 text-ink"><x-ui.time :value="$latest?->valid_until" /></dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-ink-muted">Certificate valid from</dt>
                    <dd class="mt-0.5 text-ink"><x-ui.time :value="$latest?->valid_from" /></dd>
                </div>
            </dl>

            <p class="mt-4 rounded-md border border-line bg-subtle/50 px-3.5 py-2.5 text-xs leading-5 text-ink-muted">
                Staleness is tracked separately from status: a result becomes stale after max(2 × interval, 2 hours) without a newer completed check. Stale data is never presented as currently healthy.
            </p>
        </x-ui.card>

        <x-ui.card>
            <h2 class="text-sm font-semibold text-ink">Latest check evidence</h2>
            @if ($latest === null)
                <p class="mt-3 text-sm leading-6 text-ink-muted">
                    No completed check result exists yet. Once a worker completes the first check, its observation, verification and network outcomes appear here.
                </p>
                @if ($lastRun)
                    <p class="mt-2 text-xs text-ink-muted">Most recent run: #{{ $lastRun->id }} · {{ $lastRun->state->value }} · attempt {{ $lastRun->attempt_count }}.</p>
                @endif
            @else
                <div class="mt-4 space-y-4">
                    @if ($latest->certificate_changed)
                        <div class="rounded-md border border-brand-line/70 bg-brand-soft/60 px-3.5 py-3 text-xs leading-5">
                            <p class="font-semibold text-brand-strong">Leaf certificate changed</p>
                            <p class="mt-1 text-ink-soft">This check observed a different leaf certificate than the previous one recorded for this endpoint. It may be a planned renewal or an unexpected replacement.</p>
                            <p class="cw-mono mt-1.5 break-all text-[0.68rem] text-ink-muted">
                                {{ $latest->shortPreviousFingerprint() ?? 'unknown' }}&hellip; &rarr; {{ $latest->shortFingerprint() ?? 'unknown' }}&hellip;
                            </p>
                        </div>
                    @endif
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Network</h3>
                            <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-semibold {{ $toneClass($latest->network_outcome === NetworkOutcome::Ok ? 'ok' : ($latest->network_outcome === NetworkOutcome::Timeout ? 'warn' : 'danger')) }}">
                                {{ $latest->network_outcome->label() }}
                            </span>
                        </div>
                        <dl class="mt-2 grid gap-x-4 gap-y-1 text-xs sm:grid-cols-2">
                            <div class="flex gap-1.5"><dt class="text-ink-muted">Contacted IP:</dt><dd class="cw-mono text-ink">{{ $latest->contacted_ip ?? 'not contacted' }}</dd></div>
                            <div class="flex gap-1.5"><dt class="text-ink-muted">TLS protocol:</dt><dd class="cw-mono text-ink">{{ $latest->tls_protocol ?? 'unknown' }}</dd></div>
                        </dl>
                    </div>

                    <div class="border-t border-line pt-4">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Observation <span class="font-normal normal-case">(unverified handshake)</span></h3>
                            <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-semibold {{ $toneClass(match ($latest->observation_outcome) { ObservationOutcome::Captured => 'ok', ObservationOutcome::Inconsistent => 'danger', ObservationOutcome::Failed => 'warn', default => 'neutral' }) }}">
                                {{ $latest->observation_outcome->label() }}
                            </span>
                        </div>
                        <p class="mt-1.5 text-xs leading-5 text-ink-muted">Captures the leaf certificate the server presents even when it is expired or untrusted. No application data or credentials are sent.</p>
                    </div>

                    <div class="border-t border-line pt-4">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Verification <span class="font-normal normal-case">(trusted handshake)</span></h3>
                            <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-semibold {{ $toneClass(match ($latest->verification_outcome) { VerificationOutcome::Verified => 'ok', VerificationOutcome::Failed => 'danger', VerificationOutcome::Indeterminate => 'warn', default => 'neutral' }) }}">
                                {{ $latest->verification_outcome->label() }}
                            </span>
                        </div>
                        <p class="mt-1.5 text-xs leading-5 text-ink-muted">Checks the trusted CA chain and hostname against the original hostname, connecting to the same already-approved IP.</p>
                    </div>

                    @if ($latest->error_category || $latest->safe_error_message)
                        <div class="rounded-md border border-line bg-subtle/50 px-3.5 py-2.5 text-xs leading-5">
                            <p class="font-semibold text-ink-soft">Error category: <span class="cw-mono font-medium">{{ $latest->error_category ?? 'unknown' }}</span></p>
                            @if ($latest->safe_error_message)
                                <p class="mt-1 text-ink-muted">{{ $latest->safe_error_message }}</p>
                            @endif
                        </div>
                    @endif
                </div>
            @endif
        </x-ui.card>
    </div>

    <x-ui.card class="mt-5">
        <h2 class="text-sm font-semibold text-ink">Observed versus verified</h2>
        <p class="mt-2 max-w-4xl text-sm leading-6 text-ink-muted">
            Each check performs two separate TLS handshakes against the same pinned IP, always using the original hostname for SNI and verification. The observation handshake is unverified so an expired or untrusted certificate can still be described accurately; the verified handshake uses the trusted CA store and hostname checks. If the two handshakes return different leaf fingerprints the result is inconsistent and reported as <span class="font-medium text-ink-soft">Check failed</span>, never healthy. If no fingerprint can be captured for the verified connection, the observed certificate is never treated as verified.
        </p>
        <div class="mt-4 grid gap-3 sm:grid-cols-2">
            <div class="rounded-md border border-line p-3.5">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Latest observed certificate</h3>
                @if ($latest?->leaf_fingerprint_sha256)
                    <dl class="mt-2 space-y-1.5 text-sm">
                        <div><dt class="text-xs text-ink-muted">Subject</dt><dd class="break-words text-ink">{{ $latest->subject ?? 'Unknown' }}</dd></div>
                        <div><dt class="text-xs text-ink-muted">Issuer</dt><dd class="break-words text-ink">{{ $latest->issuer ?? 'Unknown' }}</dd></div>
                        <div><dt class="text-xs text-ink-muted">Serial</dt><dd class="cw-mono break-all text-xs text-ink">{{ $latest->serial ?? 'Unknown' }}</dd></div>
                        <div>
                            <dt class="text-xs text-ink-muted">SHA-256 fingerprint</dt>
                            <dd class="cw-mono break-all text-xs text-ink">
                                {{ $latest->leaf_fingerprint_sha256 }}
                                @if ($latest->certificate_changed)
                                    <span class="ml-1 inline-flex items-center rounded-full border border-brand-line bg-brand-soft px-1.5 py-0.5 align-middle font-sans text-[0.625rem] font-semibold text-brand-strong">Changed</span>
                                @endif
                            </dd>
                        </div>
                        @if ($latest->certificate_changed && $latest->previous_leaf_fingerprint_sha256)
                            <div><dt class="text-xs text-ink-muted">Previous SHA-256 fingerprint</dt><dd class="cw-mono break-all text-xs text-ink-muted">{{ $latest->previous_leaf_fingerprint_sha256 }}</dd></div>
                        @endif
                    </dl>
                @else
                    <p class="mt-2 text-sm leading-6 text-ink-muted">Unknown — no coherent leaf certificate metadata was captured for the latest check.</p>
                @endif
            </div>
            <div class="rounded-md border border-line p-3.5">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-ink-muted">SAN DNS names</h3>
                @if ($latest?->san_dns_names && count($latest->san_dns_names) > 0)
                    <ul class="mt-2 flex flex-wrap gap-1.5">
                        @foreach ($latest->san_dns_names as $san)
                            <li class="cw-mono rounded border border-line bg-subtle/60 px-1.5 py-0.5 text-xs text-ink-soft">{{ $san }}</li>
                        @endforeach
                    </ul>
                @else
                    <p class="mt-2 text-sm leading-6 text-ink-muted">No DNS subject alternative names were captured.</p>
                @endif
                <p class="mt-3 text-xs leading-5 text-ink-muted">
                    Values are reported only when they were actually available from the captured leaf. “Unknown” means not captured — it is never inferred. Revocation status is not checked.
                </p>
            </div>
        </div>
    </x-ui.card>

    @if ($changes->isNotEmpty())
        <section class="mt-6" aria-labelledby="certificate-changes-heading">
            <x-ui.card padding="p-0">
                <div class="border-b border-line px-5 py-4">
                    <h2 id="certificate-changes-heading" class="text-sm font-semibold text-ink">Certificate changes</h2>
                    <p class="mt-0.5 text-xs text-ink-muted">Completed checks that captured a leaf fingerprint different from the previous recorded fingerprint. The five most recent changes are shown.</p>
                </div>
                <ul role="list" class="divide-y divide-line">
                    @foreach ($changes as $change)
                        <li class="px-5 py-3.5">
                            <div class="flex flex-col gap-1.5 sm:flex-row sm:items-start sm:justify-between">
                                <div class="flex flex-wrap items-center gap-1.5 font-mono text-[0.7rem]">
                                    <span class="rounded border border-line bg-subtle/70 px-1.5 py-0.5 text-ink-muted" title="{{ $change->previous_leaf_fingerprint_sha256 }}">{{ $change->shortPreviousFingerprint() ?? 'unknown' }}&hellip;</span>
                                    <x-ui.icon name="arrow-right" class="h-3 w-3 shrink-0 text-brand" />
                                    <span class="rounded border border-brand-line/70 bg-brand-soft/70 px-1.5 py-0.5 text-brand-strong" title="{{ $change->leaf_fingerprint_sha256 }}">{{ $change->shortFingerprint() ?? 'unknown' }}&hellip;</span>
                                </div>
                                <span class="shrink-0 text-xs text-ink-muted"><x-ui.time :value="$change->observed_at" /></span>
                            </div>
                            <p class="mt-1.5 text-xs leading-5 text-ink-muted">
                                New validity: <x-ui.time :value="$change->valid_from" format="Y-m-d" /> to <x-ui.time :value="$change->valid_until" format="Y-m-d" />
                                @if ($change->issuer)
                                    &middot; Issuer {{ $change->issuer }}
                                @endif
                            </p>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>
        </section>
    @endif

    <section class="mt-6" aria-labelledby="history-heading">
        <x-ui.card padding="p-0">
            <div class="flex flex-col gap-1 border-b border-line px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 id="history-heading" class="text-sm font-semibold text-ink">Check history</h2>
                    <p class="mt-0.5 text-xs text-ink-muted">Completed checks are immutable. Check history is retained for {{ config('certwatch.retention.check_days') }} days; the latest result is always kept.</p>
                </div>
            </div>

            @if ($history->isEmpty())
                <div class="px-5 py-10 text-center">
                    <p class="text-sm font-medium text-ink">No completed checks yet</p>
                    <p class="mx-auto mt-1 max-w-md text-xs leading-5 text-ink-muted">
                        Checks run in the background. The scheduler reserves due endpoints every minute and a queue worker performs each check. You can also use “Check now” above.
                    </p>
                </div>
            @else
                {{-- Desktop history table --}}
                <div class="hidden overflow-x-auto md:block">
                    <table class="min-w-full divide-y divide-line">
                        <caption class="sr-only">Completed check history, newest first</caption>
                        <thead class="bg-subtle/50">
                            <tr>
                                <th scope="col" class="cw-table-th">Observed (UTC)</th>
                                <th scope="col" class="cw-table-th">Network</th>
                                <th scope="col" class="cw-table-th">Observation</th>
                                <th scope="col" class="cw-table-th">Verification</th>
                                <th scope="col" class="cw-table-th">Certificate</th>
                                <th scope="col" class="cw-table-th">Certificate valid until</th>
                                <th scope="col" class="cw-table-th">Details</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line bg-surface">
                            @foreach ($history as $result)
                                <tr>
                                    <td class="cw-table-td text-xs"><x-ui.time :value="$result->observed_at" format="Y-m-d H:i:s" /></td>
                                    <td class="cw-table-td text-xs">{{ $result->network_outcome->label() }}</td>
                                    <td class="cw-table-td text-xs">{{ $result->observation_outcome->label() }}</td>
                                    <td class="cw-table-td text-xs">{{ $result->verification_outcome->label() }}</td>
                                    <td class="cw-table-td text-xs">
                                        @if ($result->leaf_fingerprint_sha256)
                                            <span class="cw-mono text-ink-soft" title="{{ $result->leaf_fingerprint_sha256 }}">{{ $result->shortFingerprint() }}&hellip;</span>
                                            @if ($result->certificate_changed)
                                                <span class="ml-1 inline-flex items-center rounded-full border border-brand-line bg-brand-soft px-1.5 py-0.5 text-[0.625rem] font-semibold text-brand-strong">Changed</span>
                                            @endif
                                        @else
                                            <span class="text-ink-muted">None</span>
                                        @endif
                                    </td>
                                    <td class="cw-table-td text-xs"><x-ui.time :value="$result->valid_until" /></td>
                                    <td class="cw-table-td text-xs">
                                        @if ($result->error_category)
                                            <span class="cw-mono text-ink-soft">{{ $result->error_category }}</span>
                                            @if ($result->safe_error_message)
                                                <p class="mt-0.5 max-w-xs text-ink-muted">{{ $result->safe_error_message }}</p>
                                            @endif
                                        @else
                                            <span class="text-ink-muted">No error</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- Mobile history cards --}}
                <ul role="list" class="divide-y divide-line md:hidden">
                    @foreach ($history as $result)
                        <li class="px-4 py-3.5">
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-xs font-semibold text-ink"><x-ui.time :value="$result->observed_at" format="Y-m-d H:i:s" /></p>
                                <span class="text-xs text-ink-muted">{{ $result->verification_outcome->label() }}</span>
                            </div>
                            <dl class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1.5 text-xs">
                                <div><dt class="text-ink-muted">Network</dt><dd class="text-ink-soft">{{ $result->network_outcome->label() }}</dd></div>
                                <div><dt class="text-ink-muted">Observation</dt><dd class="text-ink-soft">{{ $result->observation_outcome->label() }}</dd></div>
                                <div><dt class="text-ink-muted">Verification</dt><dd class="text-ink-soft">{{ $result->verification_outcome->label() }}</dd></div>
                                <div><dt class="text-ink-muted">Valid until</dt><dd class="text-ink-soft"><x-ui.time :value="$result->valid_until" /></dd></div>
                                <div class="col-span-2">
                                    <dt class="text-ink-muted">Certificate</dt>
                                    <dd class="text-ink-soft">
                                        @if ($result->leaf_fingerprint_sha256)
                                            <span class="cw-mono" title="{{ $result->leaf_fingerprint_sha256 }}">{{ $result->shortFingerprint() }}&hellip;</span>
                                            @if ($result->certificate_changed)
                                                <span class="ml-1 inline-flex items-center rounded-full border border-brand-line bg-brand-soft px-1.5 py-0.5 text-[0.625rem] font-semibold text-brand-strong">Changed</span>
                                            @endif
                                        @else
                                            None
                                        @endif
                                    </dd>
                                </div>
                            </dl>
                            @if ($result->error_category)
                                <p class="cw-mono mt-2 text-xs text-ink-soft">{{ $result->error_category }}@if ($result->safe_error_message) — {{ $result->safe_error_message }}@endif</p>
                            @endif
                        </li>
                    @endforeach
                </ul>

                <x-ui.pagination :paginator="$history" label="checks" />
            @endif
        </x-ui.card>
    </section>

    <details class="mt-6 rounded-lg border border-line bg-surface p-5 text-sm shadow-card">
        <summary class="cursor-pointer font-semibold text-ink">How CertWatch decides the status</summary>
        <p class="mt-3 text-xs leading-5 text-ink-muted">Status is derived from the latest completed result using this precedence. Freshness (stale) is a separate signal.</p>
        <ol class="mt-3 space-y-2 text-sm leading-6 text-ink-soft">
            @foreach (EndpointStatus::cases() as $case)
                <li><span class="font-semibold text-ink">{{ $case->label() }}:</span> {{ $case->explanation() }}</li>
            @endforeach
        </ol>
        <p class="mt-3 text-xs leading-5 text-ink-muted">
            Your current expiry thresholds: {{ implode(', ', $thresholds) }} day(s). “Expiring soon” means a verified, currently valid certificate expires within {{ max($thresholds) }} day(s). Expired and not-yet-valid are decided from the captured certificate's own validity dates before generic verification failure.
        </p>
    </details>
</div>
