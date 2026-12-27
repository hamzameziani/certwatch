<?php

namespace Tests\Feature\Integration;

use App\Enums\CheckRunState;
use App\Enums\CheckTrigger;
use App\Enums\DeliveryState;
use App\Enums\NetworkOutcome;
use App\Enums\NotificationType;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Jobs\DeliverAlertJob;
use App\Models\AlertDelivery;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

/**
 * Integration tests that exercise the real Redis queue and a separate PHP worker
 * and scheduler process against PostgreSQL.
 *
 * These tests deliberately avoid DatabaseTransactions/RefreshDatabase: separate
 * processes must be able to see committed rows. All tables are truncated (with
 * identities reset) before and after each test so committed rows never leak into
 * the transactional tests that share the same test database. They are skipped
 * automatically when Redis is not reachable. No test here touches the public
 * internet.
 */
class RealQueueAndSchedulerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('endpoints')) {
            $this->artisan('migrate', ['--force' => true]);
        }

        $this->truncateAllTables();
        $this->resetRedisQueueDatabase();
    }

    protected function tearDown(): void
    {
        try {
            $this->truncateAllTables();
            $this->resetRedisQueueDatabase();
        } catch (Throwable) {
            // The database or Redis may be unavailable; nothing to clean up.
        }

        parent::tearDown();
    }

    /**
     * Remove every committed test row and reset sequences so later tests in the
     * same run start from a clean, deterministic database state.
     */
    private function truncateAllTables(): void
    {
        $rows = DB::select("select tablename from pg_tables where schemaname = 'public' and tablename <> 'migrations'");

        if ($rows === []) {
            return;
        }

        $tables = array_map(
            fn (object $row): string => '"'.((array) $row)['tablename'].'"',
            $rows,
        );

        DB::statement('TRUNCATE TABLE '.implode(', ', $tables).' RESTART IDENTITY CASCADE');
    }

    private function resetRedisQueueDatabase(): void
    {
        try {
            Redis::connection()->flushdb();
        } catch (Throwable $e) {
            $this->markTestSkipped('Redis is not reachable on the configured test port: '.$e->getMessage());
        }
    }

    /**
     * Environment overrides for child artisan processes so they always target the
     * isolated test database and the test Redis database, never the dev database.
     *
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function childEnv(array $extra = []): array
    {
        return array_merge([
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'true',
            'APP_KEY' => (string) config('app.key'),
            'APP_TIMEZONE' => 'UTC',
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) config('database.connections.pgsql.host'),
            'DB_PORT' => (string) config('database.connections.pgsql.port'),
            'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
            'DB_USERNAME' => (string) config('database.connections.pgsql.username'),
            'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
            'DB_URL' => '',
            'REDIS_CLIENT' => 'predis',
            'REDIS_HOST' => (string) config('database.redis.default.host'),
            'REDIS_PORT' => (string) config('database.redis.default.port'),
            'REDIS_PASSWORD' => 'null',
            'REDIS_DB' => (string) config('database.redis.default.database'),
            'REDIS_CACHE_DB' => (string) config('database.redis.cache.database'),
            'REDIS_QUEUE' => (string) config('queue.connections.redis.queue'),
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'redis',
            'XDEBUG_MODE' => 'off',
        ], $extra);
    }

    private function runArtisan(array $arguments, array $extraEnv = []): Process
    {
        $process = new Process(
            array_merge([PHP_BINARY, base_path('artisan')], $arguments),
            base_path(),
            $this->childEnv($extraEnv),
            null,
            120,
        );

        $process->run();

        return $process;
    }

    private function queueSize(): int
    {
        return Queue::connection('redis')->size((string) config('queue.connections.redis.queue'));
    }

    public function test_real_redis_worker_process_delivers_a_pending_alert_through_the_log_mailer(): void
    {
        $this->assertSame(0, $this->queueSize(), 'The Redis test queue should start empty.');

        $user = User::factory()->create(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $endpoint = Endpoint::factory()->create([
            'user_id' => $user->id,
            'hostname' => 'example.com',
            'port' => 443,
            'label' => 'Main site',
        ]);

        $run = CheckRun::factory()->completed()->create(['endpoint_id' => $endpoint->id, 'trigger' => CheckTrigger::Scheduled]);
        $result = CheckResult::factory()->create([
            'check_run_id' => $run->id,
            'endpoint_id' => $endpoint->id,
            'observed_at' => now(),
            'network_outcome' => NetworkOutcome::Ok,
            'observation_outcome' => ObservationOutcome::Captured,
            'verification_outcome' => VerificationOutcome::Verified,
            'valid_from' => now()->subDays(10),
            'valid_until' => now()->addDays(10),
            'leaf_fingerprint_sha256' => str_repeat('a', 64),
        ]);

        $delivery = AlertDelivery::factory()->create([
            'user_id' => $user->id,
            'endpoint_id' => $endpoint->id,
            'check_result_id' => $result->id,
            'notification_type' => NotificationType::Threshold,
            'threshold_days' => 14,
            'state' => DeliveryState::Pending,
            'attempt_count' => 0,
        ]);

        // Push onto the real Redis queue in a separate connection (the test process
        // itself is configured for the sync queue by phpunit.xml).
        DeliverAlertJob::dispatch($delivery->id)
            ->onConnection('redis')
            ->onQueue((string) config('queue.connections.redis.queue'));

        $this->assertSame(1, $this->queueSize(), 'The job should be waiting in the real Redis queue.');

        $worker = $this->runArtisan([
            'queue:work',
            'redis',
            '--queue='.config('queue.connections.redis.queue'),
            '--once',
            '--tries=1',
            '--sleep=0',
            '--timeout=30',
        ], [
            'MAIL_MAILER' => 'log',
            'LOG_CHANNEL' => 'stderr',
            'LOG_LEVEL' => 'debug',
        ]);

        $this->assertSame(
            0,
            $worker->getExitCode(),
            "Worker failed:\nSTDOUT:\n{$worker->getOutput()}\nSTDERR:\n{$worker->getErrorOutput()}",
        );

        $delivery->refresh();
        $this->assertSame(DeliveryState::Sent, $delivery->state);
        $this->assertNotNull($delivery->sent_at);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertSame(0, $this->queueSize(), 'The worker should have consumed the only job.');

        // The log mailer writes the full raw RFC 2822 message to the stderr log channel.
        $log = $worker->getOutput().$worker->getErrorOutput();
        $this->assertStringContainsString('owner@example.test', $log, 'The delivered message should be addressed to the verified account email.');
        $this->assertStringContainsString('[CertWatch] Main site expires within 14 days', $log, 'The delivered message should carry the expected subject.');
        $this->assertStringContainsString('sent_to_transport', $log, 'The structured delivery log should record transport acceptance.');
    }

    public function test_two_concurrent_scheduler_processes_reserve_a_due_endpoint_exactly_once(): void
    {
        $this->assertSame(0, $this->queueSize(), 'The Redis test queue should start empty.');

        $user = User::factory()->create(['email_verified_at' => now()]);
        $endpoint = Endpoint::factory()->create([
            'user_id' => $user->id,
            'hostname' => 'due.example.com',
            'port' => 443,
            'enabled' => true,
            'check_interval_minutes' => 60,
            'next_check_at' => now()->subMinutes(5),
            'last_checked_at' => null,
        ]);

        $makeScheduler = fn (): Process => new Process(
            [PHP_BINARY, base_path('artisan'), 'certwatch:schedule'],
            base_path(),
            $this->childEnv(),
            null,
            120,
        );

        $first = $makeScheduler();
        $second = $makeScheduler();

        // Start both processes before waiting so they genuinely overlap.
        $first->start();
        $second->start();

        $first->wait();
        $second->wait();

        $this->assertSame(0, $first->getExitCode(), "Scheduler 1 failed:\n{$first->getOutput()}\n{$first->getErrorOutput()}");
        $this->assertSame(0, $second->getExitCode(), "Scheduler 2 failed:\n{$second->getOutput()}\n{$second->getErrorOutput()}");

        $runs = CheckRun::query()->where('endpoint_id', $endpoint->id)->get();
        $this->assertCount(1, $runs, 'Two scheduler processes must never create more than one active run for an endpoint.');
        $this->assertSame(CheckRunState::Queued, $runs->first()->state);
        $this->assertSame(CheckTrigger::Scheduled, $runs->first()->trigger);

        $this->assertSame(1, $this->queueSize(), 'Exactly one RunCheckJob should be waiting in Redis.');
        $this->assertTrue($endpoint->fresh()->next_check_at->isFuture(), 'The endpoint should be rescheduled into the future.');
    }
}
