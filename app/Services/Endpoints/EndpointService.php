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
     * @param  array{label?: string|null, hostname?: string, port?: int|string|null, check_interval_minutes?: int|string|null, enabled?: bool|int|string|null, tags?: array<int, string>|string|null, notes?: string|null}  $input
     *
     * @throws ValidationException
     */
    public function create(User $user, array $input): Endpoint
    {
        $errors = [];

        $label = $this->normalizeLabel($input['label'] ?? null, $errors);
        $tags = $this->normalizeTags($input['tags'] ?? [], $errors);
        $notes = $this->normalizeNotes($input['notes'] ?? null, $errors);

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
            return DB::transaction(function () use ($user, $label, $hostname, $port, $interval, $enabled, $tags, $notes): Endpoint {
                $now = $this->clock->now();

                return Endpoint::query()->create([
                    'user_id' => $user->id,
                    'label' => $label,
                    'hostname' => $hostname,
                    'port' => $port,
                    'check_interval_minutes' => $interval,
                    'enabled' => $enabled,
                    'next_check_at' => $now,
                    'tags' => $tags,
                    'notes' => $notes,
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
     * @param  array{label?: string|null, check_interval_minutes?: int|string|null, enabled?: bool|int|string|null, tags?: array<int, string>|string|null, notes?: string|null}  $input
     *
     * @throws ValidationException
     */
    public function update(Endpoint $endpoint, array $input): Endpoint
    {
        $errors = [];

        $label = $this->normalizeLabel(array_key_exists('label', $input) ? $input['label'] : $endpoint->label, $errors);
        $tags = $this->normalizeTags(array_key_exists('tags', $input) ? $input['tags'] : $endpoint->normalizedTags(), $errors);
        $notes = $this->normalizeNotes(array_key_exists('notes', $input) ? $input['notes'] : $endpoint->notes, $errors);
        $interval = $this->parseInterval(
            array_key_exists('check_interval_minutes', $input) ? $input['check_interval_minutes'] : $endpoint->check_interval_minutes,
            $errors,
        );
        $enabled = array_key_exists('enabled', $input) ? $this->parseBool($input['enabled']) : $endpoint->enabled;

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        assert($interval !== null);

        return DB::transaction(function () use ($endpoint, $label, $interval, $enabled, $tags, $notes): Endpoint {
            $locked = Endpoint::query()->whereKey($endpoint->id)->lockForUpdate()->firstOrFail();
            $now = $this->clock->now();
            $wasEnabled = $locked->enabled;
            $intervalChanged = $locked->check_interval_minutes !== $interval;

            $locked->label = $label;
            $locked->check_interval_minutes = $interval;
            $locked->enabled = $enabled;
            $locked->tags = $tags;
            $locked->notes = $notes;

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
     * Pause or resume many endpoints owned by the given user in one transaction.
     *
     * Selection is always restricted to the owner's endpoints, so IDs belonging
     * to other accounts are ignored. Resuming schedules a prompt check, matching
     * the single-endpoint update behavior.
     *
     * @param  array<int, int|string>  $ids
     * @return int number of endpoints updated
     */
    public function setEnabledForUser(User $user, array $ids, bool $enabled, ?CarbonImmutable $now = null): int
    {
        $cleanIds = $this->normalizeIds($ids);

        if ($cleanIds === []) {
            return 0;
        }

        $now ??= $this->clock->now();

        return DB::transaction(function () use ($user, $cleanIds, $enabled, $now): int {
            $endpoints = Endpoint::query()
                ->where('user_id', $user->id)
                ->whereIn('id', $cleanIds)
                ->lockForUpdate()
                ->get();

            $updated = 0;

            foreach ($endpoints as $endpoint) {
                if ($endpoint->enabled === $enabled) {
                    continue;
                }

                $endpoint->enabled = $enabled;

                if ($enabled) {
                    // Re-enabling schedules a prompt check rather than waiting out the old window.
                    $endpoint->next_check_at = $now;
                }

                $endpoint->save();
                $updated++;
            }

            return $updated;
        });
    }

    /**
     * Delete many endpoints owned by the given user, including their history.
     *
     * @param  array<int, int|string>  $ids
     * @return int number of endpoints deleted
     */
    public function deleteManyForUser(User $user, array $ids): int
    {
        $cleanIds = $this->normalizeIds($ids);

        if ($cleanIds === []) {
            return 0;
        }

        $endpoints = Endpoint::query()
            ->where('user_id', $user->id)
            ->whereIn('id', $cleanIds)
            ->get();

        $deleted = 0;

        DB::transaction(function () use ($endpoints, &$deleted): void {
            foreach ($endpoints as $endpoint) {
                $this->delete($endpoint);
                $deleted++;
            }
        });

        return $deleted;
    }

    /**
     * @param  array<int|string, mixed>  $ids
     * @return array<int, int>
     */
    private function normalizeIds(array $ids): array
    {
        $clean = [];

        foreach ($ids as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $value = (int) $id;

                if ($value > 0) {
                    $clean[] = $value;
                }
            }
        }

        return array_values(array_unique($clean));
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
     * @return list<string>
     */
    private function normalizeTags(mixed $raw, array &$errors): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        if (is_string($raw)) {
            $parts = preg_split('/[,;]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        } elseif (is_array($raw)) {
            $parts = [];

            foreach ($raw as $item) {
                if (! is_string($item) && ! is_numeric($item)) {
                    $errors['tags'] = 'Tags must be text values separated by commas.';

                    return [];
                }

                foreach (preg_split('/[,;]+/u', (string) $item, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                    $parts[] = $part;
                }
            }
        } else {
            $errors['tags'] = 'Tags must be text values separated by commas.';

            return [];
        }

        $maxTags = 8;
        $tags = [];

        foreach ($parts as $part) {
            $tag = mb_strtolower(trim($part));

            if ($tag === '') {
                continue;
            }

            if (mb_strlen($tag) > 24) {
                $errors['tags'] = 'Each tag may be at most 24 characters.';

                return [];
            }

            if (preg_match('/^[\pL\pN][\pL\pN _.-]*$/u', $tag) !== 1) {
                $errors['tags'] = 'Tags may contain letters, numbers, spaces, hyphens, underscores and dots, and must start with a letter or number.';

                return [];
            }

            $tag = preg_replace('/\s+/u', ' ', $tag) ?? $tag;

            if (! in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }

        if (count($tags) > $maxTags) {
            $errors['tags'] = sprintf('You can add at most %d tags per endpoint.', $maxTags);

            return [];
        }

        return $tags;
    }

    /**
     * @param  array<string, string>  $errors
     */
    private function normalizeNotes(mixed $raw, array &$errors): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (! is_string($raw)) {
            $errors['notes'] = 'Notes must be text.';

            return null;
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw) === 1) {
            $errors['notes'] = 'Notes must not contain control characters.';

            return null;
        }

        $notes = trim(str_replace(["\r\n", "\r"], "\n", $raw));

        if ($notes === '') {
            return null;
        }

        if (mb_strlen($notes) > 2000) {
            $errors['notes'] = 'Notes may not be longer than 2000 characters.';

            return null;
        }

        return $notes;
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
