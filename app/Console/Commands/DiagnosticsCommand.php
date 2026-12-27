<?php

namespace App\Console\Commands;

use App\Services\Operations\DiagnosticsService;
use Illuminate\Console\Command;

/**
 * Exit codes: 0 healthy, 1 invalid configuration, 2 attention needed.
 */
class DiagnosticsCommand extends Command
{
    protected $signature = 'certwatch:diagnostics {--json : Output the full snapshot as JSON}';

    protected $description = 'Show configuration validity, queue/run/delivery health and items needing operator attention';

    public function handle(DiagnosticsService $diagnostics): int
    {
        $snapshot = $diagnostics->snapshot();
        $attention = $diagnostics->attentionItems($snapshot);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode(['snapshot' => $snapshot, 'attention' => $attention], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('CertWatch diagnostics — '.$snapshot['generated_at']);
            $this->newLine();

            $this->line('Configuration: '.($snapshot['config']['valid'] ? 'valid' : 'INVALID'));

            foreach ($snapshot['config']['errors'] as $error) {
                $this->error('  - '.$error);
            }

            $this->table(['Setting', 'Value'], [
                ['Environment', $snapshot['app']['environment'].' (debug '.($snapshot['app']['debug'] ? 'on' : 'off').')'],
                ['Timezone', $snapshot['app']['timezone']],
                ['Laravel / PHP', $snapshot['app']['laravel'].' / '.$snapshot['app']['php']],
                ['Database connection', (string) $snapshot['runtime']['database_connection']],
                ['Cache store', (string) $snapshot['runtime']['cache_store']],
                ['Queue connection / name', $snapshot['runtime']['queue_connection'].' / '.$snapshot['runtime']['queue_name']],
                ['Retry after / job timeout / lease', $snapshot['runtime']['retry_after'].'s / '.$snapshot['runtime']['job_timeout'].'s / '.$snapshot['runtime']['lease_seconds'].'s'],
                ['Allowed ports', implode(', ', (array) $snapshot['config']['allowed_ports'])],
                ['Intervals (minutes)', implode(', ', (array) $snapshot['config']['intervals'])],
                ['Default thresholds (days)', implode(', ', (array) $snapshot['config']['default_thresholds'])],
                ['TLS verify_peer', $snapshot['config']['verify_peer'] ? 'enabled' : 'DISABLED'],
                ['Retention (checks / alerts)', $snapshot['config']['retention_check_days'].'d / '.$snapshot['config']['retention_alert_days'].'d'],
                ['Mailer', (string) $snapshot['runtime']['mailer']],
            ]);

            $this->newLine();
            $this->table(['Checks', 'Count'], [
                ['Queued runs', $snapshot['checks']['queued']],
                ['Running runs', $snapshot['checks']['running']],
                ['Completed runs (24h)', $snapshot['checks']['completed_24h']],
                ['Abandoned/failed runs (24h)', $snapshot['checks']['failed_24h']],
                ['Stuck running (past lease)', $snapshot['checks']['stuck_running']],
                ['Queued beyond dispatch grace', $snapshot['checks']['queued_undispatched']],
            ]);

            $this->newLine();
            $this->table(['Endpoints', 'Count'], [
                ['Total', $snapshot['endpoints']['total']],
                ['Enabled', $snapshot['endpoints']['enabled']],
                ['Stale results', $snapshot['endpoints']['stale']],
                ['Overdue for a check', $snapshot['endpoints']['overdue']],
                ['Currently in a problem state', $snapshot['endpoints']['problem']],
            ]);

            $this->newLine();
            $this->table(['Alert deliveries', 'Count'], [
                ['Queued', $snapshot['deliveries']['pending']],
                ['Sending', $snapshot['deliveries']['sending']],
                ['Sent to transport (24h)', $snapshot['deliveries']['sent_24h']],
                ['Failed before handoff (24h)', $snapshot['deliveries']['failed_24h']],
                ['Unknown, unresolved', $snapshot['deliveries']['unknown_unresolved']],
                ['Stale sending', $snapshot['deliveries']['stale_sending']],
            ]);

            $this->newLine();
            $this->table(['Queue / scheduler', 'Value'], [
                ['Redis', $snapshot['queue']['redis']['ok'] ? 'OK — '.$snapshot['queue']['redis']['detail'] : 'PROBLEM — '.$snapshot['queue']['redis']['detail']],
                ['Redis queue depth', $snapshot['queue']['redis_queue_size'] ?? 'unknown'],
                ['Failed jobs', $snapshot['queue']['failed_jobs'] ?? 'unknown'],
                ['Last scheduler tick seen in shared cache', $snapshot['scheduler']['last_tick_observed_at'] ?? 'none recorded'],
            ]);

            $this->line('External requirements the app cannot verify itself:');
            $this->line('  - cron running: '.$snapshot['scheduler']['expected_cron']);
            $this->line('  - queue worker running: php artisan queue:work redis --queue='.$snapshot['runtime']['queue_name'].' --timeout='.$snapshot['runtime']['job_timeout'].' --tries='.$snapshot['runtime']['max_check_attempts']);
        }

        if ($attention === []) {
            if (! (bool) $this->option('json')) {
                $this->newLine();
                $this->info('No items currently need attention.');
            }

            return self::SUCCESS;
        }

        if (! (bool) $this->option('json')) {
            $this->newLine();
            $this->warn('Items needing attention:');

            foreach ($attention as $item) {
                $this->line('  - '.$item);
            }
        }

        return $snapshot['config']['valid'] ? 2 : self::FAILURE;
    }
}
