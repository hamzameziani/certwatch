<?php

use App\Enums\CheckRunState;
use App\Enums\DeliveryState;
use App\Models\AlertDelivery;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Services\Endpoints\EndpointListing;
use App\Services\Operations\DiagnosticsService;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Operations')] class extends Component
{
    public function refreshSnapshot(): void
    {
        // Re-render triggers a fresh snapshot in with().
    }

    public function with(): array
    {
        $user = auth()->user();
        $diagnostics = app(DiagnosticsService::class);
        $snapshot = $diagnostics->snapshot();

        // Scope per-account counts to the signed-in user so one account never sees another's data.
        $endpointIds = Endpoint::query()->where('user_id', $user->id)->pluck('id');

        $runCounts = CheckRun::query()
            ->whereIn('endpoint_id', $endpointIds)
            ->selectRaw('state, count(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state')
            ->map(fn ($v): int => (int) $v)
            ->all();

        $snapshot['checks'] = [
            'counts' => $runCounts,
            'queued' => $runCounts[CheckRunState::Queued->value] ?? 0,
            'running' => $runCounts[CheckRunState::Running->value] ?? 0,
            'completed_24h' => CheckRun::query()
                ->whereIn('endpoint_id', $endpointIds)
                ->where('state', CheckRunState::Completed)
                ->where('completed_at', '>=', now()->subDay())
                ->count(),
            'failed_24h' => CheckRun::query()
                ->whereIn('endpoint_id', $endpointIds)
                ->where('state', CheckRunState::Failed)
                ->where('completed_at', '>=', now()->subDay())
                ->count(),
            'stuck_running' => CheckRun::query()
                ->whereIn('endpoint_id', $endpointIds)
                ->where('state', CheckRunState::Running)
                ->where('started_at', '<', now()->subSeconds((int) config('certwatch.check_lease_seconds', 120)))
                ->count(),
            'queued_undispatched' => CheckRun::query()
                ->whereIn('endpoint_id', $endpointIds)
                ->where('state', CheckRunState::Queued)
                ->where('queued_at', '<', now()->subSeconds((int) config('certwatch.scheduler.queued_dispatch_grace_seconds', 120)))
                ->count(),
        ];

        $listing = app(EndpointListing::class);
        $views = $listing->views($user);
        $summary = $listing->summary($user, $views);

        $overdue = 0;
        $activeEndpointIds = CheckRun::query()
            ->whereIn('endpoint_id', $endpointIds)
            ->whereIn('state', [CheckRunState::Queued->value, CheckRunState::Running->value])
            ->pluck('endpoint_id')
            ->flip();

        foreach ($views as $view) {
            $endpoint = $view->endpoint;

            if (! $endpoint->enabled || isset($activeEndpointIds[$endpoint->id])) {
                continue;
            }

            $expectedBy = $endpoint->last_checked_at !== null
                ? $endpoint->last_checked_at->addSeconds($endpoint->staleAfterSeconds())
                : $endpoint->created_at?->addMinutes($endpoint->check_interval_minutes);

            if ($expectedBy !== null && $expectedBy->lessThan(now())) {
                $overdue++;
            }
        }

        $snapshot['endpoints'] = [
            'total' => $summary['total'],
            'enabled' => $views->filter(fn ($view): bool => $view->endpoint->enabled)->count(),
            'stale' => $summary['stale'],
            'overdue' => $overdue,
            'problem' => $views->filter(fn ($view): bool => $view->report->status->isProblem())->count(),
        ];

        $deliveryCounts = AlertDelivery::query()
            ->where('user_id', $user->id)
            ->selectRaw('state, count(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state')
            ->map(fn ($v): int => (int) $v)
            ->all();

        $snapshot['deliveries'] = [
            'counts' => $deliveryCounts,
            'pending' => $deliveryCounts[DeliveryState::Pending->value] ?? 0,
            'sending' => $deliveryCounts[DeliveryState::Sending->value] ?? 0,
            'unknown_unresolved' => AlertDelivery::query()
                ->where('user_id', $user->id)
                ->where('state', DeliveryState::Unknown)
                ->whereNull('resolved_at')
                ->count(),
            'stale_sending' => AlertDelivery::query()
                ->where('user_id', $user->id)
                ->where('state', DeliveryState::Sending)
                ->where(function ($query): void {
                    $query->whereNull('reserved_at')
                        ->orWhere('reserved_at', '<', now()->subSeconds((int) config('certwatch.alerts.stale_sending_seconds', 300)));
                })
                ->count(),
            'failed_24h' => AlertDelivery::query()
                ->where('user_id', $user->id)
                ->where('state', DeliveryState::Failed)
                ->where('updated_at', '>=', now()->subDay())
                ->count(),
            'sent_24h' => AlertDelivery::query()
                ->where('user_id', $user->id)
                ->where('state', DeliveryState::Sent)
                ->where('sent_at', '>=', now()->subDay())
                ->count(),
        ];

        $queueName = (string) config('queue.connections.redis.queue', 'certwatch-queue');
        $timeout = (int) config('certwatch.job_timeout', 45);
        $retryAfter = (int) config('queue.connections.redis.retry_after', 120);

        return [
            'snapshot' => $snapshot,
            'attention' => $diagnostics->attentionItems($snapshot),
            'queueWorkerCommand' => sprintf('php artisan queue:work redis --queue=%s --sleep=3 --tries=1 --timeout=%d', $queueName, $timeout),
            'cronLine' => '* * * * * cd /path/to/certwatch && php artisan schedule:run >> /dev/null 2>&1',
            'retryAfter' => $retryAfter,
            'lastTick' => $snapshot['scheduler']['last_tick_observed_at'] ?? null,
        ];
    }
};
?>

<div>
    <x-ui.page-header
        title="Operations"
        description="What CertWatch can observe about its own configuration, queue, scheduler and recent checks. All times are UTC."
        eyebrow="System health"
    >
        <x-slot:actions>
            <x-ui.button variant="secondary" wire:click="refreshSnapshot" wire:loading.attr="disabled" wire:target="refreshSnapshot">
                <x-ui.icon name="refresh" class="h-4 w-4" />
                <span wire:loading.remove wire:target="refreshSnapshot">Refresh</span>
                <span wire:loading wire:target="refreshSnapshot">Refreshing…</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @if (count($attention) > 0)
        <x-ui.alert tone="warn" title="Items that need attention">
            <ul class="mt-1 list-disc space-y-1 pl-4">
                @foreach ($attention as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
        </x-ui.alert>
    @else
        <x-ui.alert tone="success" title="No operational problems detected">
            Configuration is valid, Redis responded to a ping, and no check runs, deliveries or endpoints are waiting on an operator. This page cannot prove that an external cron entry or queue worker process is alive — it only reports what the application can observe.
        </x-ui.alert>
    @endif

    <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <x-ui.card padding="p-4">
            <p class="text-xs font-semibold uppercase tracking-[0.07em] text-ink-muted">Redis</p>
            <p class="mt-1.5 text-lg font-semibold {{ $snapshot['queue']['redis']['ok'] ? 'text-ok' : 'text-danger-strong' }}">
                {{ $snapshot['queue']['redis']['ok'] ? 'Reachable' : 'Unreachable' }}
            </p>
            <p class="mt-1 text-xs leading-5 text-ink-muted">{{ $snapshot['queue']['redis']['detail'] }}</p>
        </x-ui.card>

        <x-ui.card padding="p-4">
            <p class="text-xs font-semibold uppercase tracking-[0.07em] text-ink-muted">Queue depth</p>
            <p class="mt-1.5 text-lg font-semibold tabular-nums text-ink">
                {{ $snapshot['queue']['redis_queue_size'] !== null ? $snapshot['queue']['redis_queue_size'] : 'Unknown' }}
            </p>
            <p class="mt-1 text-xs leading-5 text-ink-muted">Jobs waiting on the <span class="cw-mono">{{ $snapshot['runtime']['queue_name'] }}</span> queue. A growing depth can mean no worker is running.</p>
        </x-ui.card>

        <x-ui.card padding="p-4">
            <p class="text-xs font-semibold uppercase tracking-[0.07em] text-ink-muted">Scheduler last tick</p>
            <p class="mt-1.5 text-lg font-semibold text-ink">
                @if ($lastTick)
                    <x-ui.time :value="\Carbon\CarbonImmutable::parse($lastTick)" format="Y-m-d H:i:s" />
                @else
                    Never observed
                @endif
            </p>
            <p class="mt-1 text-xs leading-5 text-ink-muted">Recorded when <span class="cw-mono">certwatch:schedule</span> runs. Never observed means the scheduler has not run since the cache was cleared.</p>
        </x-ui.card>

        <x-ui.card padding="p-4">
            <p class="text-xs font-semibold uppercase tracking-[0.07em] text-ink-muted">Failed jobs</p>
            <p class="mt-1.5 text-lg font-semibold tabular-nums {{ ($snapshot['queue']['failed_jobs'] ?? 0) > 0 ? 'text-danger-strong' : 'text-ink' }}">
                {{ $snapshot['queue']['failed_jobs'] !== null ? $snapshot['queue']['failed_jobs'] : 'Unavailable' }}
            </p>
            <p class="mt-1 text-xs leading-5 text-ink-muted">Rows in the <span class="cw-mono">failed_jobs</span> table across the whole installation.</p>
        </x-ui.card>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <x-ui.card>
            <h2 class="text-sm font-semibold text-ink">Your checks</h2>
            <p class="mt-0.5 text-xs text-ink-muted">Check runs for endpoints owned by your account.</p>
            <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-3">
                <div><dt class="text-xs text-ink-muted">Queued</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums text-ink">{{ $snapshot['checks']['queued'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Running</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums text-ink">{{ $snapshot['checks']['running'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Completed (24h)</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums text-ink">{{ $snapshot['checks']['completed_24h'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Failed (24h)</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums {{ $snapshot['checks']['failed_24h'] > 0 ? 'text-warn' : 'text-ink' }}">{{ $snapshot['checks']['failed_24h'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Stuck past lease</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums {{ $snapshot['checks']['stuck_running'] > 0 ? 'text-danger-strong' : 'text-ink' }}">{{ $snapshot['checks']['stuck_running'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Queued &gt; grace</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums {{ $snapshot['checks']['queued_undispatched'] > 0 ? 'text-danger-strong' : 'text-ink' }}">{{ $snapshot['checks']['queued_undispatched'] }}</dd></div>
            </dl>
            <p class="mt-4 border-t border-line pt-3 text-xs leading-5 text-ink-muted">
                A queued run older than {{ (int) config('certwatch.scheduler.queued_dispatch_grace_seconds', 120) }} seconds suggests the queue worker is not running or cannot reach Redis. A running run older than the {{ $snapshot['runtime']['lease_seconds'] }}-second lease is treated as abandoned and may be reclaimed.
            </p>
        </x-ui.card>

        <x-ui.card>
            <h2 class="text-sm font-semibold text-ink">Your alerts</h2>
            <p class="mt-0.5 text-xs text-ink-muted">Alert delivery intents for your account.</p>
            <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-3">
                <div><dt class="text-xs text-ink-muted">Queued</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums text-ink">{{ $snapshot['deliveries']['pending'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Sending</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums text-ink">{{ $snapshot['deliveries']['sending'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Sent to transport (24h)</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums text-ink">{{ $snapshot['deliveries']['sent_24h'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Failed before handoff (24h)</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums {{ $snapshot['deliveries']['failed_24h'] > 0 ? 'text-danger-strong' : 'text-ink' }}">{{ $snapshot['deliveries']['failed_24h'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Unknown unresolved</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums {{ $snapshot['deliveries']['unknown_unresolved'] > 0 ? 'text-warn' : 'text-ink' }}">{{ $snapshot['deliveries']['unknown_unresolved'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Stuck sending</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums {{ $snapshot['deliveries']['stale_sending'] > 0 ? 'text-danger-strong' : 'text-ink' }}">{{ $snapshot['deliveries']['stale_sending'] }}</dd></div>
            </dl>
            <p class="mt-4 border-t border-line pt-3 text-xs leading-5 text-ink-muted">
                Unknown deliveries are never retried automatically. Resolve them on the <a href="{{ route('alerts.index', ['state' => 'unknown_unresolved']) }}" wire:navigate class="cw-link">Alerts page</a>.
            </p>
        </x-ui.card>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <x-ui.card>
            <h2 class="text-sm font-semibold text-ink">Your endpoints</h2>
            <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-3">
                <div><dt class="text-xs text-ink-muted">Total</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums text-ink">{{ $snapshot['endpoints']['total'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Enabled</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums text-ink">{{ $snapshot['endpoints']['enabled'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Stale results</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums {{ $snapshot['endpoints']['stale'] > 0 ? 'text-warn' : 'text-ink' }}">{{ $snapshot['endpoints']['stale'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">Overdue</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums {{ $snapshot['endpoints']['overdue'] > 0 ? 'text-warn' : 'text-ink' }}">{{ $snapshot['endpoints']['overdue'] }}</dd></div>
                <div><dt class="text-xs text-ink-muted">In a problem state</dt><dd class="mt-0.5 text-lg font-semibold tabular-nums {{ $snapshot['endpoints']['problem'] > 0 ? 'text-danger-strong' : 'text-ink' }}">{{ $snapshot['endpoints']['problem'] }}</dd></div>
            </dl>
            <p class="mt-4 border-t border-line pt-3 text-xs leading-5 text-ink-muted">
                “Overdue” means an enabled endpoint with no active check run whose last result is stale, or which has never completed a check within one interval of being added.
            </p>
        </x-ui.card>

        <x-ui.card>
            <h2 class="text-sm font-semibold text-ink">Runtime and configuration</h2>
            <dl class="mt-3 space-y-2 text-sm">
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">Environment</dt><dd class="font-medium text-ink">{{ $snapshot['app']['environment'] }}@if ($snapshot['app']['debug']) <span class="ml-1 rounded-full border border-warn-line bg-warn-soft px-1.5 py-0.5 text-[0.6875rem] font-semibold text-warn">debug on</span>@endif</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">Laravel / PHP</dt><dd class="cw-mono text-xs text-ink">{{ $snapshot['app']['laravel'] }} / {{ $snapshot['app']['php'] }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">Timezone</dt><dd class="cw-mono text-xs text-ink">{{ $snapshot['app']['timezone'] }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">Configuration</dt><dd class="font-medium {{ $snapshot['config']['valid'] ? 'text-ok' : 'text-danger-strong' }}">{{ $snapshot['config']['valid'] ? 'Valid' : 'Invalid' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">Database / cache / queue</dt><dd class="cw-mono text-xs text-ink">{{ $snapshot['runtime']['database_connection'] }} / {{ $snapshot['runtime']['cache_store'] }} / {{ $snapshot['runtime']['queue_connection'] }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">Mailer</dt><dd class="cw-mono text-xs text-ink">{{ $snapshot['runtime']['mailer'] }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">Allowed ports</dt><dd class="cw-mono text-xs text-ink">{{ implode(', ', (array) $snapshot['config']['allowed_ports']) }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">Check intervals (min)</dt><dd class="cw-mono text-xs text-ink">{{ implode(', ', (array) $snapshot['config']['intervals']) }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">TLS peer verification</dt><dd class="font-medium {{ $snapshot['config']['verify_peer'] ? 'text-ok' : 'text-danger-strong' }}">{{ $snapshot['config']['verify_peer'] ? 'Enabled' : 'Disabled' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">CA bundle</dt><dd class="cw-mono text-xs text-ink">{{ $snapshot['config']['ca_bundle'] ?: 'system default' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">Retention (checks / alerts)</dt><dd class="text-ink">{{ $snapshot['config']['retention_check_days'] }} / {{ $snapshot['config']['retention_alert_days'] }} days</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-ink-muted">Job timeout / lease / retry_after</dt><dd class="cw-mono text-xs text-ink">{{ $snapshot['runtime']['job_timeout'] }} / {{ $snapshot['runtime']['lease_seconds'] }} / {{ $retryAfter }} s</dd></div>
            </dl>
            @if (! $snapshot['config']['valid'])
                <ul class="mt-3 list-disc space-y-1 rounded-md border border-danger-line bg-danger-soft px-4 py-2.5 pl-7 text-xs text-danger-strong">
                    @foreach ($snapshot['config']['errors'] as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>
    </div>

    @if (count($snapshot['queue']['recent_failed_jobs']) > 0)
        <x-ui.card padding="p-0" class="mt-6">
            <div class="border-b border-line px-5 py-4">
                <h2 class="text-sm font-semibold text-ink">Recent failed jobs</h2>
                <p class="mt-0.5 text-xs text-ink-muted">The five most recent rows in <span class="cw-mono">failed_jobs</span>, shown to every operator of this installation. Exception messages are truncated.</p>
            </div>
            <ul role="list" class="divide-y divide-line">
                @foreach ($snapshot['queue']['recent_failed_jobs'] as $job)
                    <li class="px-5 py-3">
                        <p class="cw-mono text-xs font-semibold text-ink">{{ $job['job'] }} <span class="font-normal text-ink-muted">· {{ $job['queue'] }} · {{ $job['failed_at'] }} UTC</span></p>
                        <p class="mt-1 break-words text-xs text-ink-soft">{{ $job['exception_summary'] }}</p>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif

    <x-ui.card class="mt-6">
        <h2 class="text-sm font-semibold text-ink">Commands for the server operator</h2>
        <p class="mt-1 text-sm leading-6 text-ink-muted">
            CertWatch does not start background processes by itself. On the server, a cron entry must run the scheduler every minute and a long-lived queue worker must consume the check and alert queues. Run these from the application directory.
        </p>
        <div class="mt-4 space-y-3">
            <div>
                <p class="text-xs font-semibold text-ink-soft">1. Scheduler (cron, every minute)</p>
                <pre class="cw-mono mt-1 overflow-x-auto rounded-md border border-line bg-subtle/60 px-3.5 py-2.5 text-xs text-ink">{{ $cronLine }}</pre>
            </div>
            <div>
                <p class="text-xs font-semibold text-ink-soft">2. Queue worker (run under a process supervisor such as systemd or Supervisor)</p>
                <pre class="cw-mono mt-1 overflow-x-auto rounded-md border border-line bg-subtle/60 px-3.5 py-2.5 text-xs text-ink">{{ $queueWorkerCommand }}</pre>
                <p class="cw-hint">Keep <span class="cw-mono">--timeout</span> below the queue <span class="cw-mono">retry_after</span> ({{ $retryAfter }} s) and the check lease ({{ $snapshot['runtime']['lease_seconds'] }} s), and use <span class="cw-mono">--tries=1</span> so retries are controlled by CertWatch's own attempt counter.</p>
            </div>
            <div>
                <p class="text-xs font-semibold text-ink-soft">3. Diagnostics from the command line</p>
                <pre class="cw-mono mt-1 overflow-x-auto rounded-md border border-line bg-subtle/60 px-3.5 py-2.5 text-xs text-ink">php artisan certwatch:diagnostics
php artisan certwatch:diagnostics --json</pre>
                <p class="cw-hint">Exit code 0 means healthy, 1 means degraded, 2 means critical. The command reads the database, Redis and configuration only.</p>
            </div>
            <div>
                <p class="text-xs font-semibold text-ink-soft">4. Retention pruning (also scheduled daily at 03:15 UTC)</p>
                <pre class="cw-mono mt-1 overflow-x-auto rounded-md border border-line bg-subtle/60 px-3.5 py-2.5 text-xs text-ink">php artisan certwatch:prune --dry-run
php artisan certwatch:prune</pre>
                <p class="cw-hint">Removes check results older than {{ $snapshot['config']['retention_check_days'] }} days and alert deliveries older than {{ $snapshot['config']['retention_alert_days'] }} days, always keeping each endpoint's latest result, active runs, incident state and unresolved deliveries.</p>
            </div>
        </div>
    </x-ui.card>
</div>
