<?php

namespace App\Console\Commands;

use App\Contracts\Clock;
use App\Services\Alerts\AlertDeliveryService;
use App\Services\Checks\CheckLifecycleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One scheduler tick: reserve due endpoints, recover lost runs and re-dispatch
 * pending alert deliveries. Safe to run every minute and safe to overlap.
 */
class ScheduleChecksCommand extends Command
{
    protected $signature = 'certwatch:schedule {--batch= : Override the scheduler batch size for this tick}';

    protected $description = 'Reserve due endpoint checks, recover stalled runs and re-dispatch pending alerts';

    public function handle(CheckLifecycleService $lifecycle, AlertDeliveryService $alerts, Clock $clock): int
    {
        $now = $clock->now();
        $batchOption = $this->option('batch');
        $batch = $batchOption !== null ? max(1, (int) $batchOption) : null;

        try {
            $reserved = $lifecycle->reserveScheduled($now, $batch);
            $recovery = $lifecycle->recoverRuns($now);
            $staleSending = $alerts->sweepStaleSending($now);
            $pendingRedispatched = $alerts->sweepPending($now);
        } catch (Throwable $e) {
            report($e);

            Log::error('scheduler.tick_failed', [
                'error' => $e::class,
                'correlation_id' => (string) str()->uuid(),
            ]);

            $this->error('Scheduler tick failed: '.$e::class);

            return self::FAILURE;
        }

        $summary = [
            'reserved' => $reserved->count(),
            'runs_requeued' => $recovery['recovered'],
            'runs_failed' => $recovery['failed'],
            'runs_redispatched' => $recovery['redispatched'],
            'alerts_marked_unknown' => $staleSending,
            'alerts_redispatched' => $pendingRedispatched,
        ];

        Log::info('scheduler.tick', $summary + ['at' => $now->toIso8601String()]);

        try {
            Cache::forever('certwatch:scheduler:last_tick', $now->toIso8601String());
        } catch (Throwable) {
            // Heartbeat is best-effort observability only; never fail the tick because of it.
        }

        $this->table(['Metric', 'Count'], collect($summary)->map(fn (int $count, string $key): array => [$key, $count])->values()->all());

        return self::SUCCESS;
    }
}
