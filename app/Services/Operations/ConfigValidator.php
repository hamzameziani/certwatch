<?php

namespace App\Services\Operations;

use App\Exceptions\InvalidConfigurationException;

/**
 * Validates the critical CertWatch policy configuration.
 *
 * Called at application boot so an invalid configuration fails clearly, and
 * reused by the diagnostics command to list every problem at once.
 */
class ConfigValidator
{
    /**
     * @return list<string> Human-readable problems; empty when valid.
     */
    public function errors(): array
    {
        $errors = [];
        $config = config('certwatch');

        if (! is_array($config)) {
            return ['config/certwatch.php is missing or unreadable.'];
        }

        // Allowed ports.
        $ports = $config['allowed_ports'] ?? null;

        if (! is_array($ports) || $ports === []) {
            $errors[] = 'CERTWATCH_ALLOWED_PORTS must list at least one TCP port.';
        } else {
            foreach ($ports as $port) {
                if (! is_int($port) || $port < 1 || $port > 65535) {
                    $errors[] = 'CERTWATCH_ALLOWED_PORTS contains an invalid port (must be integers 1–65535).';
                    break;
                }
            }
        }

        // Intervals.
        $intervals = $config['intervals'] ?? null;
        $defaultInterval = $config['default_interval'] ?? null;

        if (! is_array($intervals) || $intervals === []) {
            $errors[] = 'certwatch.intervals must contain at least one interval.';
        } else {
            foreach ($intervals as $interval) {
                if (! is_int($interval) || $interval < 1) {
                    $errors[] = 'certwatch.intervals must contain positive integers (minutes).';
                    break;
                }
            }

            if (! is_int($defaultInterval) || ! in_array($defaultInterval, $intervals, true)) {
                $errors[] = 'CERTWATCH_DEFAULT_INTERVAL must be one of the configured intervals ('.implode(', ', array_filter($intervals, 'is_int')).').';
            }
        }

        // Thresholds.
        $defaultThresholds = $config['default_thresholds'] ?? null;
        $maxThresholds = $config['max_thresholds'] ?? null;
        $maxThresholdDays = $config['max_threshold_days'] ?? null;

        if (! is_int($maxThresholds) || $maxThresholds < 1) {
            $errors[] = 'CERTWATCH_MAX_THRESHOLDS must be a positive integer.';
        }

        if (! is_int($maxThresholdDays) || $maxThresholdDays < 1) {
            $errors[] = 'CERTWATCH_MAX_THRESHOLD_DAYS must be a positive integer.';
        }

        if (! is_array($defaultThresholds) || $defaultThresholds === []) {
            $errors[] = 'certwatch.default_thresholds must be a non-empty list of days.';
        } else {
            if (is_int($maxThresholds) && count(array_unique($defaultThresholds)) > $maxThresholds) {
                $errors[] = 'certwatch.default_thresholds lists more thresholds than CERTWATCH_MAX_THRESHOLDS allows.';
            }

            foreach ($defaultThresholds as $days) {
                if (! is_int($days) || $days < 1) {
                    $errors[] = 'certwatch.default_thresholds must contain positive integers.';
                    break;
                }

                if (is_int($maxThresholdDays) && $days > $maxThresholdDays) {
                    $errors[] = 'certwatch.default_thresholds contains a value larger than CERTWATCH_MAX_THRESHOLD_DAYS.';
                    break;
                }
            }
        }

        // Timeouts.
        foreach (['dns', 'connect', 'tls'] as $key) {
            $value = $config['timeouts'][$key] ?? null;

            if (! is_numeric($value) || (float) $value <= 0 || (float) $value > 60) {
                $errors[] = "certwatch.timeouts.{$key} must be a number greater than 0 and at most 60 seconds.";
            }
        }

        // Worker bounds.
        $jobTimeout = $config['job_timeout'] ?? null;
        $lease = $config['check_lease_seconds'] ?? null;
        $maxAttempts = $config['max_check_attempts'] ?? null;
        $retryAfter = (int) config('queue.connections.redis.retry_after', 120);

        if (! is_int($jobTimeout) || $jobTimeout < 1) {
            $errors[] = 'CERTWATCH_JOB_TIMEOUT must be a positive integer.';
        }

        if (! is_int($lease) || $lease < 1) {
            $errors[] = 'CERTWATCH_CHECK_LEASE_SECONDS must be a positive integer.';
        }

        if (is_int($jobTimeout) && is_int($lease) && $jobTimeout >= $lease) {
            $errors[] = 'CERTWATCH_JOB_TIMEOUT must be smaller than CERTWATCH_CHECK_LEASE_SECONDS.';
        }

        if (is_int($jobTimeout) && $jobTimeout >= $retryAfter) {
            $errors[] = 'CERTWATCH_JOB_TIMEOUT must be smaller than the queue retry_after ('.$retryAfter.' seconds).';
        }

        if (! is_int($maxAttempts) || $maxAttempts < 1 || $maxAttempts > 10) {
            $errors[] = 'CERTWATCH_MAX_CHECK_ATTEMPTS must be between 1 and 10.';
        }

        // Scheduler.
        $batch = $config['scheduler']['batch'] ?? null;
        $staleMinutes = $config['scheduler']['stale_minutes'] ?? null;

        if (! is_int($batch) || $batch < 1 || $batch > 1000) {
            $errors[] = 'CERTWATCH_SCHEDULER_BATCH must be between 1 and 1000.';
        }

        if (! is_int($staleMinutes) || $staleMinutes < 1) {
            $errors[] = 'CERTWATCH_SCHEDULER_STALE_MINUTES must be a positive integer.';
        }

        // Manual check rate limits.
        foreach (['per_user_per_minute', 'per_endpoint_per_minute'] as $key) {
            $value = $config['manual_rate'][$key] ?? null;

            if (! is_int($value) || $value < 1) {
                $errors[] = "certwatch.manual_rate.{$key} must be a positive integer.";
            }
        }

        // Retention.
        foreach (['check_days', 'alert_days', 'chunk_size'] as $key) {
            $value = $config['retention'][$key] ?? null;

            if (! is_int($value) || $value < 1) {
                $errors[] = "certwatch.retention.{$key} must be a positive integer.";
            }
        }

        // Alert delivery.
        $alertAttempts = $config['alerts']['max_attempts'] ?? null;
        $backoff = $config['alerts']['backoff_seconds'] ?? null;
        $staleSending = $config['alerts']['stale_sending_seconds'] ?? null;

        if (! is_int($alertAttempts) || $alertAttempts < 1 || $alertAttempts > 10) {
            $errors[] = 'CERTWATCH_ALERT_MAX_ATTEMPTS must be between 1 and 10.';
        }

        if (! is_array($backoff) || $backoff === []) {
            $errors[] = 'certwatch.alerts.backoff_seconds must be a non-empty list of seconds.';
        } else {
            foreach ($backoff as $seconds) {
                if (! is_int($seconds) || $seconds < 0) {
                    $errors[] = 'certwatch.alerts.backoff_seconds must contain non-negative integers.';
                    break;
                }
            }
        }

        if (! is_int($staleSending) || $staleSending < 30) {
            $errors[] = 'certwatch.alerts.stale_sending_seconds must be an integer of at least 30.';
        }

        // Stale minimum must not be shorter than two hours.
        $staleMinimum = $config['stale_minimum_seconds'] ?? null;

        if (! is_int($staleMinimum) || $staleMinimum < 7200) {
            $errors[] = 'certwatch.stale_minimum_seconds must be at least 7200 (2 hours).';
        }

        // TLS policy: verification can never be disabled in production.
        if (app()->isProduction() && filter_var($config['tls']['verify_peer'] ?? false, FILTER_VALIDATE_BOOL) !== true) {
            $errors[] = 'CERTWATCH_VERIFY_PEER cannot be disabled in production.';
        }

        $caBundle = $config['tls']['ca_bundle'] ?? null;

        if (is_string($caBundle) && $caBundle !== '' && (! is_file($caBundle) || ! is_readable($caBundle))) {
            $errors[] = 'CERTWATCH_CA_BUNDLE points to a file that does not exist or is not readable.';
        }

        // Application conventions relied upon by the domain logic.
        if (config('app.timezone') !== 'UTC') {
            $errors[] = 'APP_TIMEZONE must be UTC; CertWatch stores and displays UTC instants.';
        }

        if (config('database.default') === 'sqlite') {
            $errors[] = 'CertWatch requires PostgreSQL; the sqlite connection is not supported.';
        }

        return $errors;
    }

    public function assertValid(): void
    {
        $errors = $this->errors();

        if ($errors !== []) {
            throw new InvalidConfigurationException($errors);
        }
    }
}
