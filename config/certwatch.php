<?php

/*
|--------------------------------------------------------------------------
| CertWatch configuration
|--------------------------------------------------------------------------
|
| Central policy configuration. Everything here is documented in
| docs/CONFIGURATION.md. Values must stay safe if left at defaults.
|
*/

$csv = static function (string $value): array {
    return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
};

return [

    // TCP ports that may be monitored. Configurable only by the server administrator.
    'allowed_ports' => array_values(array_unique(array_map('intval', $csv((string) env('CERTWATCH_ALLOWED_PORTS', '443,8443'))))),

    // Check interval options (minutes). The initial/default interval is 60 minutes.
    'intervals' => array_values(array_unique(array_map('intval', $csv((string) env('CERTWATCH_ALLOWED_INTERVALS', '15,30,60,360,1440'))))),
    'default_interval' => (int) env('CERTWATCH_DEFAULT_INTERVAL', 60),

    // Expiry alert thresholds (days) offered to users by default.
    'default_thresholds' => array_values(array_unique(array_map('intval', $csv((string) env('CERTWATCH_DEFAULT_THRESHOLDS', '30,14,7,1'))))),
    'max_thresholds' => (int) env('CERTWATCH_MAX_THRESHOLDS', 10),
    'max_threshold_days' => (int) env('CERTWATCH_MAX_THRESHOLD_DAYS', 365),

    // Bounded network timeouts (seconds).
    'timeouts' => [
        'dns' => (float) env('CERTWATCH_DNS_TIMEOUT', 5),
        'connect' => (float) env('CERTWATCH_CONNECT_TIMEOUT', 10),
        'tls' => (float) env('CERTWATCH_TLS_TIMEOUT', 10),
    ],

    // Worker/job bounds. Job timeout must stay below the lease and retry_after.
    'job_timeout' => (int) env('CERTWATCH_JOB_TIMEOUT', 45),
    'check_lease_seconds' => (int) env('CERTWATCH_CHECK_LEASE_SECONDS', 120),
    'max_check_attempts' => (int) env('CERTWATCH_MAX_CHECK_ATTEMPTS', 3),

    // Scheduler behaviour.
    'scheduler' => [
        'batch' => (int) env('CERTWATCH_SCHEDULER_BATCH', 50),
        'stale_minutes' => (int) env('CERTWATCH_SCHEDULER_STALE_MINUTES', 5),
        'queued_dispatch_grace_seconds' => 120,
    ],

    // Manual check-now rate limits.
    'manual_rate' => [
        'per_user_per_minute' => (int) env('CERTWATCH_MANUAL_CHECKS_PER_MINUTE', 6),
        'per_endpoint_per_minute' => (int) env('CERTWATCH_MANUAL_CHECKS_PER_ENDPOINT_PER_MINUTE', 2),
    ],

    // Retention (days). The latest result per endpoint is always preserved.
    'retention' => [
        'check_days' => (int) env('CERTWATCH_CHECK_RETENTION_DAYS', 90),
        'alert_days' => (int) env('CERTWATCH_ALERT_RETENTION_DAYS', 180),
        'chunk_size' => 500,
    ],

    // Email alert delivery.
    'alerts' => [
        'max_attempts' => (int) env('CERTWATCH_ALERT_MAX_ATTEMPTS', 3),
        'backoff_seconds' => [30, 120, 300],
        'stale_sending_seconds' => 300,
        'pending_dispatch_grace_seconds' => 60,
    ],

    // A result is stale after max(2 x interval, 2 hours).
    'stale_minimum_seconds' => 7200,

    // TLS policy. Verification is never disabled in production paths.
    'tls' => [
        'ca_bundle' => env('CERTWATCH_CA_BUNDLE') ?: null,
        'verify_peer' => filter_var(env('CERTWATCH_VERIFY_PEER', true), FILTER_VALIDATE_BOOL),
        'allow_unverified_observation' => filter_var(env('CERTWATCH_ALLOW_UNVERIFIED_OBSERVATION', true), FILTER_VALIDATE_BOOL),
        'user_agent' => 'CertWatch/1.0 (TLS certificate monitor)',
    ],

];
