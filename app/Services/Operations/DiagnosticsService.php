<?php

namespace App\Services\Operations;

use App\Contracts\Clock;
use App\Enums\CheckRunState;
use App\Enums\DeliveryState;
use App\Models\AlertDelivery;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Services\Status\StatusEngine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only operational snapshot for the CLI and the authenticated operations page.
 *
 * Reports what the application can observe from the database and shared cache.
 * It cannot prove that an external scheduler (cron) or queue worker process is running.
 */
class DiagnosticsService
{
    public function __construct(
        private readonly Clock $clock,
        private readonly ConfigValidator $configValidator,
        private readonly StatusEngine $status,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $now = $this->clock->now();
        $lease = (int) config('certwatch.check_lease_seconds', 120);
        $grace = (int) config('certwatch.scheduler.queued_dispatch_grace_seconds', 120);
        $staleSending = (int) config('certwatch.alerts.stale_sending_seconds', 300);

        $configErrors = $this->configValidator->errors();

        $runCounts = CheckRun::query()
            ->selectRaw('state, count(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state')
            ->map(fn ($v): int => (int) $v)
            ->all();

        $stuckRunning = CheckRun::query()
            ->where('state', CheckRunState::Running)
            ->where('started_at', '<', $now->subSeconds($lease))
            ->count();

        $queuedUndispatched = CheckRun::query()
            ->where('state', CheckRunState::Queued)
            ->where('queued_at', '<', $now->subSeconds($grace))
            ->count();

        $failedRuns24h = CheckRun::query()
            ->where('state', CheckRunState::Failed)
            ->where('completed_at', '>=', $now->subDay())
            ->count();

        $completedRuns24h = CheckRun::query()
            ->where('state', CheckRunState::Completed)
            ->where('completed_at', '>=', $now->subDay())
            ->count();

        $endpoints = Endpoint::query()->with('latestCheck')->with('user.alertPreference')->get();

        $enabled = 0;
        $stale = 0;
        $overdue = 0;
        $problem = 0;
        $activeEndpointIds = CheckRun::query()
            ->whereIn('state', [CheckRunState::Queued->value, CheckRunState::Running->value])
            ->pluck('endpoint_id')
            ->flip();

        foreach ($endpoints as $endpoint) {
            if (! $endpoint->enabled) {
                continue;
            }

            $enabled++;
            $thresholds = $endpoint->user?->ensureAlertPreference()->expiry_threshold_days ?? config('certwatch.default_thresholds', [30, 14, 7, 1]);
            $report = $this->status->evaluate($endpoint, $endpoint->latestCheck, $thresholds, $now);

            if ($report->stale) {
                $stale++;
            }

            if ($report->status->isProblem()) {
                $problem++;
            }

            // Overdue: enabled, never checked or past its expected freshness window, and no active run.
            $expectedBy = $endpoint->last_checked_at !== null
                ? $endpoint->last_checked_at->addSeconds($endpoint->staleAfterSeconds())
                : $endpoint->created_at?->addMinutes($endpoint->check_interval_minutes);

            if (! isset($activeEndpointIds[$endpoint->id]) && $expectedBy !== null && $expectedBy->lessThan($now)) {
                $overdue++;
            }
        }

        $deliveryCounts = AlertDelivery::query()
            ->selectRaw('state, count(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state')
            ->map(fn ($v): int => (int) $v)
            ->all();

        $unknownUnresolved = AlertDelivery::query()
            ->where('state', DeliveryState::Unknown)
            ->whereNull('resolved_at')
            ->count();

        $staleSendingCount = AlertDelivery::query()
            ->where('state', DeliveryState::Sending)
            ->where(function ($query) use ($now, $staleSending): void {
                $query->whereNull('reserved_at')->orWhere('reserved_at', '<', $now->subSeconds($staleSending));
            })
            ->count();

        $failedDeliveries24h = AlertDelivery::query()
            ->where('state', DeliveryState::Failed)
            ->where('updated_at', '>=', $now->subDay())
            ->count();

        $sentDeliveries24h = AlertDelivery::query()
            ->where('state', DeliveryState::Sent)
            ->where('sent_at', '>=', $now->subDay())
            ->count();

        $failedJobs = null;
        $recentFailedJobs = [];

        try {
            if (Schema::hasTable('failed_jobs')) {
                $failedJobs = DB::table('failed_jobs')->count();
                $recentFailedJobs = DB::table('failed_jobs')
                    ->orderByDesc('failed_at')
                    ->limit(5)
                    ->get(['id', 'queue', 'payload', 'exception', 'failed_at'])
                    ->map(function ($row): array {
                        $payload = json_decode((string) $row->payload, true);
                        $exception = (string) $row->exception;

                        return [
                            'id' => (int) $row->id,
                            'queue' => (string) $row->queue,
                            'job' => is_array($payload) ? (string) ($payload['displayName'] ?? 'Unknown job') : 'Unknown job',
                            'exception_summary' => mb_substr(strtok($exception, "\n") ?: 'Unknown failure', 0, 200),
                            'failed_at' => (string) $row->failed_at,
                        ];
                    })
                    ->all();
            }
        } catch (Throwable) {
            $failedJobs = null;
        }

        $redis = $this->redisHealth();
        $lastTick = Cache::get('certwatch:scheduler:last_tick');

        $redisQueueSize = null;

        if ($redis['ok']) {
            try {
                $queue = (string) config('queue.connections.redis.queue', 'certwatch-queue');
                $redisQueueSize = (int) app('redis')->connection()->llen('queues:'.$queue);
            } catch (Throwable) {
                $redisQueueSize = null;
            }
        }

        return [
            'generated_at' => $now->toIso8601String(),
            'app' => [
                'name' => config('app.name'),
                'environment' => app()->environment(),
                'debug' => (bool) config('app.debug'),
                'timezone' => config('app.timezone'),
                'laravel' => app()->version(),
                'php' => PHP_VERSION,
            ],
            'config' => [
                'valid' => $configErrors === [],
                'errors' => $configErrors,
                'allowed_ports' => config('certwatch.allowed_ports'),
                'intervals' => config('certwatch.intervals'),
                'default_interval' => config('certwatch.default_interval'),
                'default_thresholds' => config('certwatch.default_thresholds'),
                'verify_peer' => (bool) config('certwatch.tls.verify_peer'),
                'allow_unverified_observation' => (bool) config('certwatch.tls.allow_unverified_observation'),
                'ca_bundle' => config('certwatch.tls.ca_bundle'),
                'retention_check_days' => config('certwatch.retention.check_days'),
                'retention_alert_days' => config('certwatch.retention.alert_days'),
            ],
            'runtime' => [
                'database_connection' => config('database.default'),
                'cache_store' => config('cache.default'),
                'queue_connection' => config('queue.default'),
                'queue_name' => config('queue.connections.redis.queue'),
                'retry_after' => (int) config('queue.connections.redis.retry_after'),
                'job_timeout' => (int) config('certwatch.job_timeout'),
                'lease_seconds' => $lease,
                'max_check_attempts' => (int) config('certwatch.max_check_attempts'),
                'scheduler_batch' => (int) config('certwatch.scheduler.batch'),
                'mailer' => config('mail.default'),
            ],
            'queue' => [
                'redis' => $redis,
                'redis_queue_size' => $redisQueueSize,
                'failed_jobs' => $failedJobs,
                'recent_failed_jobs' => $recentFailedJobs,
            ],
            'checks' => [
                'counts' => $runCounts,
                'queued' => $runCounts['queued'] ?? 0,
                'running' => $runCounts['running'] ?? 0,
                'completed_24h' => $completedRuns24h,
                'failed_24h' => $failedRuns24h,
                'stuck_running' => $stuckRunning,
                'queued_undispatched' => $queuedUndispatched,
            ],
            'endpoints' => [
                'total' => $endpoints->count(),
                'enabled' => $enabled,
                'stale' => $stale,
                'overdue' => $overdue,
                'problem' => $problem,
            ],
            'deliveries' => [
                'counts' => $deliveryCounts,
                'pending' => $deliveryCounts['pending'] ?? 0,
                'sending' => $deliveryCounts['sending'] ?? 0,
                'unknown_unresolved' => $unknownUnresolved,
                'stale_sending' => $staleSendingCount,
                'failed_24h' => $failedDeliveries24h,
                'sent_24h' => $sentDeliveries24h,
            ],
            'scheduler' => [
                'expected_command' => 'php artisan certwatch:schedule',
                'expected_cron' => '* * * * * cd /path/to/certwatch && php artisan schedule:run >> /dev/null 2>&1',
                'last_tick_observed_at' => is_string($lastTick) ? $lastTick : null,
            ],
        ];
    }

    /**
     * @return array{ok: bool, detail: string}
     */
    public function redisHealth(): array
    {
        try {
            $prefix = (string) config('database.redis.options.prefix', '');
            $store = app('redis')->connection();
            $store->ping();
            unset($prefix);

            return ['ok' => true, 'detail' => 'Redis responded to PING.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'detail' => 'Redis is not reachable: '.$e::class];
        }
    }

    /**
     * Problems that deserve operator attention.
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<string>
     */
    public function attentionItems(array $snapshot): array
    {
        $items = [];

        if (! $snapshot['config']['valid']) {
            $items[] = 'Critical configuration is invalid.';
        }

        if (! $snapshot['queue']['redis']['ok']) {
            $items[] = 'Redis is not reachable; queue, cache and rate limiting may be degraded.';
        }

        if ($snapshot['checks']['stuck_running'] > 0) {
            $items[] = $snapshot['checks']['stuck_running'].' check run(s) appear stuck past the lease window.';
        }

        if ($snapshot['checks']['queued_undispatched'] > 0) {
            $items[] = $snapshot['checks']['queued_undispatched'].' queued check run(s) were not picked up; verify a queue worker is running.';
        }

        if ($snapshot['deliveries']['unknown_unresolved'] > 0) {
            $items[] = $snapshot['deliveries']['unknown_unresolved'].' alert delivery(ies) have an unknown outcome and need manual resolution.';
        }

        if ($snapshot['deliveries']['stale_sending'] > 0) {
            $items[] = $snapshot['deliveries']['stale_sending'].' alert delivery(ies) are stuck in sending.';
        }

        if ($snapshot['endpoints']['overdue'] > 0) {
            $items[] = $snapshot['endpoints']['overdue'].' enabled endpoint(s) are overdue for a check.';
        }

        if (($snapshot['queue']['failed_jobs'] ?? 0) > 0) {
            $items[] = $snapshot['queue']['failed_jobs'].' failed queue job record(s) are present.';
        }

        if ($snapshot['app']['environment'] === 'production' && $snapshot['app']['debug']) {
            $items[] = 'APP_DEBUG is enabled in production.';
        }

        return $items;
    }
}
