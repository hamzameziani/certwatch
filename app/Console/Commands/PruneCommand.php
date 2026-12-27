<?php

namespace App\Console\Commands;

use App\Contracts\Clock;
use App\Enums\CheckRunState;
use App\Enums\DeliveryState;
use App\Models\AlertDelivery;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\ThresholdState;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Bounded retention cleanup.
 *
 * Preserves:
 *  - the latest result of every endpoint, regardless of age
 *  - active (queued/running) check runs and incident state
 *  - pending, sending and unresolved unknown alert deliveries
 *
 * Prunes threshold_state rows whose fingerprint no longer matches the
 * endpoint's latest result.
 */
class PruneCommand extends Command
{
    protected $signature = 'certwatch:prune {--dry-run : Report what would be deleted without deleting anything}';

    protected $description = 'Prune expired check history, old alert history and obsolete threshold state in bounded chunks';

    public function handle(Clock $clock): int
    {
        $now = $clock->now();
        $checkCutoff = $now->subDays((int) config('certwatch.retention.check_days', 90));
        $alertCutoff = $now->subDays((int) config('certwatch.retention.alert_days', 180));
        $chunk = max(1, (int) config('certwatch.retention.chunk_size', 500));
        $dryRun = (bool) $this->option('dry-run');

        $stats = [
            'check_results' => 0,
            'check_runs' => 0,
            'alert_deliveries' => 0,
            'threshold_state' => 0,
        ];

        if ($dryRun) {
            $stats['check_results'] = $this->oldResultsQuery($checkCutoff)->count();
            $stats['alert_deliveries'] = $this->oldDeliveriesQuery($alertCutoff)->count();
            $stats['threshold_state'] = $this->obsoleteThresholdsQuery()->count();
            $stats['check_runs'] = $this->oldRunsQuery($checkCutoff)->count();
        } else {
            $stats['check_results'] = $this->pruneResults($checkCutoff, $chunk);
            $stats['alert_deliveries'] = $this->pruneDeliveries($alertCutoff, $chunk);
            $stats['threshold_state'] = $this->pruneThresholds($chunk);
            $stats['check_runs'] = $this->pruneRuns($checkCutoff, $chunk);
        }

        $this->table(
            ['Table', 'Deleted'.($dryRun ? ' (would)' : '')],
            collect($stats)->map(fn (int $count, string $table): array => [$table, $count])->values()->all(),
        );

        $this->line('Cutoffs: checks before '.$checkCutoff->toIso8601String().', alerts before '.$alertCutoff->toIso8601String().'.');

        return self::SUCCESS;
    }

    /**
     * Old results that are not the latest result of their endpoint.
     *
     * @return Builder<CheckResult>
     */
    private function oldResultsQuery(CarbonImmutable $cutoff): Builder
    {
        return CheckResult::query()
            ->where('observed_at', '<', $cutoff)
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw('1'))
                    ->from('endpoints')
                    ->whereColumn('endpoints.latest_check_id', 'check_results.id');
            });
    }

    private function pruneResults(CarbonImmutable $cutoff, int $chunk): int
    {
        $total = 0;

        do {
            $ids = $this->oldResultsQuery($cutoff)->orderBy('id')->limit($chunk)->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            // Referencing alert deliveries keep their history; the FK nulls check_result_id on delete.
            $deleted = DB::transaction(fn (): int => CheckResult::query()->whereIn('id', $ids)->delete());
            $total += $deleted;
        } while ($ids->count() === $chunk);

        return $total;
    }

    /**
     * Old alert history: sent, failed, or already-resolved unknown deliveries.
     * Pending, sending and unresolved unknown deliveries are never purged by age.
     *
     * @return Builder<AlertDelivery>
     */
    private function oldDeliveriesQuery(CarbonImmutable $cutoff): Builder
    {
        return AlertDelivery::query()
            ->where('created_at', '<', $cutoff)
            ->where(function ($query): void {
                $query->whereIn('state', [DeliveryState::Sent->value, DeliveryState::Failed->value])
                    ->orWhere(function ($query): void {
                        $query->where('state', DeliveryState::Unknown->value)->whereNotNull('resolved_at');
                    });
            });
    }

    private function pruneDeliveries(CarbonImmutable $cutoff, int $chunk): int
    {
        $total = 0;

        do {
            $ids = $this->oldDeliveriesQuery($cutoff)->orderBy('id')->limit($chunk)->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted = DB::transaction(fn (): int => AlertDelivery::query()->whereIn('id', $ids)->delete());
            $total += $deleted;
        } while ($ids->count() === $chunk);

        return $total;
    }

    /**
     * Threshold state rows whose fingerprint no longer matches the endpoint's latest result.
     *
     * @return Builder<ThresholdState>
     */
    private function obsoleteThresholdsQuery(): Builder
    {
        return ThresholdState::query()->whereNotExists(function ($query): void {
            $query->select(DB::raw('1'))
                ->from('endpoints')
                ->join('check_results', 'check_results.id', '=', 'endpoints.latest_check_id')
                ->whereColumn('endpoints.id', 'threshold_state.endpoint_id')
                ->whereColumn('check_results.leaf_fingerprint_sha256', 'threshold_state.fingerprint_sha256');
        });
    }

    private function pruneThresholds(int $chunk): int
    {
        $total = 0;

        do {
            $ids = $this->obsoleteThresholdsQuery()->orderBy('id')->limit($chunk)->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted = DB::transaction(fn (): int => ThresholdState::query()->whereIn('id', $ids)->delete());
            $total += $deleted;
        } while ($ids->count() === $chunk);

        return $total;
    }

    /**
     * Terminal runs that are older than the cutoff, have no remaining result and
     * are not the endpoint's active run. Active runs are never deleted.
     *
     * @return Builder<CheckRun>
     */
    private function oldRunsQuery(CarbonImmutable $cutoff): Builder
    {
        return CheckRun::query()
            ->whereIn('state', [CheckRunState::Completed->value, CheckRunState::Failed->value])
            ->where(function ($query) use ($cutoff): void {
                $query->where('completed_at', '<', $cutoff)
                    ->orWhere(function ($query) use ($cutoff): void {
                        $query->whereNull('completed_at')->where('created_at', '<', $cutoff);
                    });
            })
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw('1'))
                    ->from('check_results')
                    ->whereColumn('check_results.check_run_id', 'check_runs.id');
            });
    }

    private function pruneRuns(CarbonImmutable $cutoff, int $chunk): int
    {
        $total = 0;

        do {
            $ids = $this->oldRunsQuery($cutoff)->orderBy('id')->limit($chunk)->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted = DB::transaction(fn (): int => CheckRun::query()->whereIn('id', $ids)->delete());
            $total += $deleted;
        } while ($ids->count() === $chunk);

        return $total;
    }
}
