<?php

namespace App\Services\Endpoints;

use App\Contracts\Clock;
use App\Exceptions\InvalidTargetException;
use App\Models\Endpoint;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owner-scoped endpoint create / edit / delete orchestration.
 *
 * The target (hostname + port) is immutable after creation. Editable fields are
 * label, check interval and enabled state. Ownership is always derived from the
 * authenticated user, never from submitted input.
 */
class EndpointService
{
    public function __construct(
        private readonly HostnameNormalizer $normalizer,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array{label?: string|null, hostname?: string, port?: int|string|null, check_interval_minutes?: int|string|null, enabled?: bool|int|string|null}  $input
     *
     * @throws ValidationException
     */
    public function create(User $user, array $input): Endpoint
    {
        $errors = [];

        $label = $this->normalizeLabel($input['label'] ?? null, $errors);

        $hostname = null;

        try {
            $hostname = $this->normalizer->normalize((string) ($input['hostname'] ?? ''));
        } catch (InvalidTargetException $e) {
            $errors['hostname'] = $e->getMessage();
        }

        $port = $this->parsePort($input['port'] ?? null, $errors);
        $interval = $this->parseInterval($input['check_interval_minutes'] ?? config('certwatch.default_interval', 60), $errors);
        $enabled = $this->parseBool($input['enabled'] ?? true);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        assert($hostname !== null && $port !== null && $interval !== null);

        $duplicate = Endpoint::query()
            ->where('user_id', $user->id)
            ->where('hostname', $hostname)
            ->where('port', $port)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'hostname' => 'You are already monitoring this hostname and port.',
            ]);
        }

        try {
            return DB::transaction(function () use ($user, $label, $hostname, $port, $interval, $enabled): Endpoint {
                $now = $this->clock->now();

                return Endpoint::query()->create([
                    'user_id' => $user->id,
                    'label' => $label,
                    'hostname' => $hostname,
                    'port' => $port,
                    'check_interval_minutes' => $interval,
                    'enabled' => $enabled,
                    'next_check_at' => $now,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'hostname' => 'You are already monitoring this hostname and port.',
            ]);
        }
    }

    /**
     * Update editable fields only. Target hostname and port are never changed.
     *
     * @param  array{label?: string|null, check_interval_minutes?: int|string|null, enabled?: bool|int|string|null}  $input
     *
     * @throws ValidationException
     */
    public function update(Endpoint $endpoint, array $input): Endpoint
    {
        $errors = [];

        $label = $this->normalizeLabel(array_key_exists('label', $input) ? $input['label'] : $endpoint->label, $errors);
        $interval = $this->parseInterval(
            array_key_exists('check_interval_minutes', $input) ? $input['check_interval_minutes'] : $endpoint->check_interval_minutes,
            $errors,
        );
        $enabled = array_key_exists('enabled', $input) ? $this->parseBool($input['enabled']) : $endpoint->enabled;

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        assert($interval !== null);

        return DB::transaction(function () use ($endpoint, $label, $interval, $enabled): Endpoint {
            $locked = Endpoint::query()->whereKey($endpoint->id)->lockForUpdate()->firstOrFail();
            $now = $this->clock->now();
            $wasEnabled = $locked->enabled;
            $intervalChanged = $locked->check_interval_minutes !== $interval;

            $locked->label = $label;
            $locked->check_interval_minutes = $interval;
            $locked->enabled = $enabled;

            if ($enabled) {
                if (! $wasEnabled) {
                    // Re-enabling schedules a prompt check rather than waiting out the old window.
                    $locked->next_check_at = $now;
                } elseif ($intervalChanged) {
                    $locked->next_check_at = $locked->last_checked_at !== null
                        ? $this->laterOf($now, $locked->last_checked_at->addMinutes($interval))
                        : $now;
                }
            }

            $locked->save();

            return $locked->refresh();
        });
    }

    /**
     * Delete an endpoint and all dependent history.
     *
     * Active runs are first marked as abandoned (failed, no result) so a worker
     * that already claimed the run cannot finalize it; the database cascade then
     * removes the endpoint's runs, results, alert deliveries, threshold state and
     * incident state. No recovery email is emitted.
     */
    public function delete(Endpoint $endpoint): void
    {
        DB::transaction(function () use ($endpoint): void {
            $now = $this->clock->now();

            DB::table('check_runs')
                ->where('endpoint_id', $endpoint->id)
                ->whereIn('state', ['queued', 'running'])
                ->update([
                    'state' => 'failed',
                    'completed_at' => $now,
                    'error_category' => 'endpoint_deleted',
                    'error_message' => 'The endpoint was deleted while the check was in flight.',
                    'updated_at' => $now,
                ]);

            Endpoint::query()->whereKey($endpoint->id)->delete();
        });
    }

    /**
     * @param  array<string, string>  $errors
     */
    private function normalizeLabel(mixed $raw, array &$errors): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (! is_string($raw)) {
            $errors['label'] = 'The label must be text.';

            return null;
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw) === 1) {
            $errors['label'] = 'The label must not contain control characters.';

            return null;
        }

        $label = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');

        if ($label === '') {
            return null;
        }

        if (mb_strlen($label) > 100) {
            $errors['label'] = 'The label may not be longer than 100 characters.';

            return null;
        }

        return $label;
    }

    /**
     * @param  array<string, string>  $errors
     */
    private function parsePort(mixed $raw, array &$errors): ?int
    {
        if (is_string($raw)) {
            $raw = trim($raw);
        }

        if ($raw === null || $raw === '' || filter_var($raw, FILTER_VALIDATE_INT) === false) {
            $errors['port'] = 'Enter a port number.';

            return null;
        }

        $port = (int) $raw;
        $allowed = array_map('intval', (array) config('certwatch.allowed_ports', [443, 8443]));

        if ($port < 1 || $port > 65535) {
            $errors['port'] = 'The port must be between 1 and 65535.';

            return null;
        }

        if (! in_array($port, $allowed, true)) {
            $errors['port'] = 'This port is not allowed for monitoring. Allowed ports: '.implode(', ', $allowed).'.';
        }

        return $port;
    }

    /**
     * @param  array<string, string>  $errors
     */
    private function parseInterval(mixed $raw, array &$errors): ?int
    {
        if (is_string($raw)) {
            $raw = trim($raw);
        }

        $allowed = array_map('intval', (array) config('certwatch.intervals', [15, 30, 60, 360, 1440]));

        if ($raw === null || $raw === '' || filter_var($raw, FILTER_VALIDATE_INT) === false) {
            $errors['check_interval_minutes'] = 'Choose a check interval.';

            return null;
        }

        $interval = (int) $raw;

        if (! in_array($interval, $allowed, true)) {
            $errors['check_interval_minutes'] = 'Choose one of the allowed check intervals: '.implode(', ', $allowed).' minutes.';

            return null;
        }

        return $interval;
    }

    private function parseBool(mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    }

    private function laterOf(CarbonImmutable $a, CarbonImmutable $b): CarbonImmutable
    {
        return $a->greaterThan($b) ? $a : $b;
    }
}
