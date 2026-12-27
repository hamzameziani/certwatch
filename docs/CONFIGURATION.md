# CertWatch Configuration Reference

All operational policy lives in `config/certwatch.php` and is driven by the environment variables
listed below. No secret is stored in config files; secrets come from `.env` (never committed) or
the process environment in production.

After changing `.env` on a running server run `php artisan config:clear` (and `php artisan config:cache`
again if you cache configuration). Validate any change with `php artisan certwatch:diagnostics` and
`php artisan config:show certwatch`.

## Time and storage conventions

| Convention | Value | Enforced by |
|---|---|---|
| Application timezone | `UTC` (hard-coded in `config/app.php`; `APP_TIMEZONE=UTC` in `.env.example` documents intent) | `ConfigValidator` fails boot if `config('app.timezone')` is not `UTC` |
| PostgreSQL session timezone | `UTC` (`config/database.php`, `pgsql.timezone`) | config |
| Database engine | PostgreSQL only; `DB_CONNECTION=sqlite` is rejected at boot | `ConfigValidator` |
| Display | Every timestamp is rendered in UTC with a literal `UTC` label | UI components |

## CertWatch policy variables (`config/certwatch.php`)

### Targets

| Variable | Default | Validation / notes |
|---|---|---|
| `CERTWATCH_ALLOWED_PORTS` | `443,8443` | Comma-separated TCP ports, at least one, each an integer `1–65535`. Users can only choose from this list; ports outside it are rejected at validation and again at check time. Only ports that speak TLS directly belong here. |
| `CERTWATCH_ALLOWED_INTERVALS` | `15,30,60,360,1440` | Comma-separated positive integers (minutes). Options offered in the endpoint form. |
| `CERTWATCH_DEFAULT_INTERVAL` | `60` | Must be one of the configured intervals. Used for new endpoints and when the form loads. |

### Expiry thresholds

| Variable | Default | Validation / notes |
|---|---|---|
| `CERTWATCH_DEFAULT_THRESHOLDS` | `30,14,7,1` | Non-empty list of positive integers, no more entries than `CERTWATCH_MAX_THRESHOLDS`, no value above `CERTWATCH_MAX_THRESHOLD_DAYS`. Copied into every new account's alert preferences. |
| `CERTWATCH_MAX_THRESHOLDS` | `10` | Positive integer. Maximum number of thresholds a user may configure. |
| `CERTWATCH_MAX_THRESHOLD_DAYS` | `365` | Positive integer. Maximum threshold value (days) a user may configure. |

Threshold semantics (fixed in code, not configurable):

- Thresholds are evaluated only for a **verified, currently valid** leaf certificate.
- A threshold `N` is eligible when `0 < remaining ≤ N × 86400 seconds` (exact boundaries; `remaining = valid_until − now`).
- When several thresholds are eligible on first observation, only the **smallest** eligible `N` is
  emailed; every larger configured eligible threshold is recorded as `superseded` in
  `threshold_state` in the same transaction as the alert intent. Each threshold is sent at most once
  per certificate fingerprint (SHA-256 of the leaf).
- A renewed certificate (new fingerprint) starts threshold evaluation from scratch.
- "Expiring soon" status means a verified, valid certificate expires within the user's largest
  configured threshold.

### Network timeouts

| Variable | Default | Validation / notes |
|---|---|---|
| `CERTWATCH_DNS_TIMEOUT` | `5` | Seconds, `> 0` and `≤ 60`. DNS resolution limit per check. |
| `CERTWATCH_CONNECT_TIMEOUT` | `10` | Seconds, `> 0` and `≤ 60`. TCP connect limit. |
| `CERTWATCH_TLS_TIMEOUT` | `10` | Seconds, `> 0` and `≤ 60`. TLS handshake limit. |

### Workers, leases and queue

| Variable | Default | Validation / notes |
|---|---|---|
| `CERTWATCH_JOB_TIMEOUT` | `45` | Seconds. Must be **smaller** than `CERTWATCH_CHECK_LEASE_SECONDS` and smaller than the queue `retry_after`. |
| `CERTWATCH_CHECK_LEASE_SECONDS` | `120` | Seconds. A `running` run older than this is treated as stale by `certwatch:schedule` and requeued or failed (see `CERTWATCH_MAX_CHECK_ATTEMPTS`). |
| `CERTWATCH_MAX_CHECK_ATTEMPTS` | `3` | Integer `1–10`. After this many attempts a recovered stale run becomes a completed run with an internal-failure result (`check_failed`), if the endpoint still exists. |
| `CERTWATCH_SCHEDULER_BATCH` | `50` | Integer `1–1000`. Maximum endpoints reserved per scheduler tick. |
| `CERTWATCH_SCHEDULER_STALE_MINUTES` | `5` | Positive integer. The scheduler considers its cached heartbeat stale after this long. |
| `CERTWATCH_MANUAL_CHECKS_PER_MINUTE` | `6` | Positive integer. Per-user "Check now" limit (rolling 60 s window, Redis/cache rate limiter). |
| `CERTWATCH_MANUAL_CHECKS_PER_ENDPOINT_PER_MINUTE` | `2` | Positive integer. Per-endpoint "Check now" limit. |

The scheduler's re-dispatch grace for queued runs (`certwatch.scheduler.queued_dispatch_grace_seconds`,
default `120` s) is fixed in `config/certwatch.php`.

Queue settings used by CertWatch (`config/queue.php`):

| Variable | Default | Notes |
|---|---|---|
| `QUEUE_CONNECTION` | `redis` | Use the `redis` connection. Check jobs and alert jobs go to the queue named below. |
| `REDIS_QUEUE` | `certwatch-queue` | Queue name. The worker must listen on it: `php artisan queue:work redis --queue=certwatch-queue`. |
| `REDIS_QUEUE_RETRY_AFTER` | `120` | Seconds. Must be **greater** than `CERTWATCH_JOB_TIMEOUT` (validated). Keep it above the longest check + alert job. |
| `QUEUE_WORKER_TIMEOUT` | `60` | Documented reference for the worker `--timeout` flag; the commands in the docs pass `--timeout=60` explicitly. Job-level timeout for check jobs is `CERTWATCH_JOB_TIMEOUT`. |
| `QUEUE_WORKER_TRIES` | `3` | Reference for the worker `--tries` flag. |

### Retention

| Variable | Default | Validation / notes |
|---|---|---|
| `CERTWATCH_CHECK_RETENTION_DAYS` | `90` | Positive integer. Check results and terminal runs older than this are pruned. The latest result of every endpoint and all active runs are always kept. |
| `CERTWATCH_ALERT_RETENTION_DAYS` | `180` | Positive integer. Terminal alert deliveries (sent, failed, resolved) older than this are pruned. Pending, sending and unresolved `unknown` deliveries are always kept. |

Chunk size (`500` rows) is fixed in `config/certwatch.php`. Obsolete `threshold_state` rows (any
fingerprint other than the endpoint's latest result) are pruned regardless of age. Incident state
is never pruned.

### Alert delivery

| Variable | Default | Validation / notes |
|---|---|---|
| `CERTWATCH_ALERT_MAX_ATTEMPTS` | `3` | Integer `1–10`. Attempts for definitely pre-send failures (connection refused, authentication failure, etc.). Ambiguous failures become `unknown` immediately and are never retried automatically. |

Fixed values in `config/certwatch.php`:

| Key | Value | Meaning |
|---|---|---|
| `alerts.backoff_seconds` | `[30, 120, 300]` | Delay before a retry after the n-th definite pre-send failure. |
| `alerts.stale_sending_seconds` | `300` | A delivery left in `sending` longer than this is marked `unknown` by the scheduler sweep (it may have been handed to SMTP). |
| `alerts.pending_dispatch_grace_seconds` | `60` | A `pending` delivery older than this is re-dispatched by the scheduler if its queue job was lost. |
| `stale_minimum_seconds` | `7200` | A result is stale after `max(2 × interval, 2 hours)` without a fresher completed check. |

### TLS and verification

| Variable | Default | Validation / notes |
|---|---|---|
| `CERTWATCH_CA_BUNDLE` | *(empty)* | Optional absolute path to a readable PEM CA bundle. Empty uses PHP/OpenSSL's default trust store. A non-existent or unreadable path fails boot validation. |
| `CERTWATCH_VERIFY_PEER` | `true` | Must be truthy. Setting it to `false` fails boot validation when `APP_ENV=production`. |
| `CERTWATCH_ALLOW_UNVERIFIED_OBSERVATION` | `true` | Enables the unverified observation handshake used to describe expired or untrusted certificates. Observation results never become "healthy" by themselves. |

The leaf certificate is always verified against the original hostname (SNI + peer name) on the
pinned public IP. User-Agent string is fixed (`CertWatch/1.0 (TLS certificate monitor)`).

## Application, database, Redis, session and mail variables

| Variable | `.env.example` | Notes |
|---|---|---|
| `APP_NAME` | `CertWatch` | Shown in the UI and e-mail sender name. |
| `APP_ENV` | `local` | Use `production` in production (enables the stricter TLS validation and disables debug). |
| `APP_KEY` | *(empty)* | Generate once with `php artisan key:generate`; never commit it. |
| `APP_DEBUG` | `true` | **Set to `false` in production.** |
| `APP_URL` | `http://localhost:8000` | Public base URL; used for links in verification and alert e-mails. |
| `APP_TIMEZONE` | `UTC` | Informational; `config/app.php` hard-codes UTC. |
| `APP_LOCALE` / `APP_FALLBACK_LOCALE` / `APP_FAKER_LOCALE` | `en` / `en` / `en_US` | Standard Laravel locale settings. |
| `APP_MAINTENANCE_DRIVER` | `file` | Standard. |
| `BCRYPT_ROUNDS` | `12` | Password hashing cost. |
| `LOG_CHANNEL` / `LOG_STACK` / `LOG_LEVEL` | `stack` / `single` / `debug` | Use `LOG_LEVEL=info` or `warning` in production. |
| `DB_CONNECTION` | `pgsql` | Required (`sqlite` is rejected at boot). |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `5433` | PostgreSQL 16+ endpoint (compose maps host 5433 → container 5432). |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | `certwatch` / `certwatch` / *(empty)* | Use a dedicated least-privilege role and a strong password in production. |
| `TEST_DB_DATABASE` | `certwatch_test` | Documentation only; `phpunit.xml` pins test DB values itself (see README). |
| `SESSION_DRIVER` | `database` | Sessions are stored in the `sessions` table. `SESSION_LIFETIME=120` minutes. |
| `SESSION_ENCRYPT` | `false` | Optional cookie payload encryption. |
| `SESSION_SECURE_COOKIE` | *(unset)* | Set to `true` when served over HTTPS. |
| `SESSION_HTTP_ONLY` / `SESSION_SAME_SITE` | `true` / `lax` | Defaults from `config/session.php`; keep them. |
| `BROADCAST_CONNECTION` / `FILESYSTEM_DISK` | `log` / `local` | Standard. |
| `QUEUE_CONNECTION` | `redis` | Queue backend for checks and alerts. |
| `CACHE_STORE` | `redis` | Cache, rate limiter and the scheduler heartbeat (`certwatch:scheduler:last_tick`). |
| `REDIS_CLIENT` | `predis` | Pure-PHP client; the `phpredis` extension is not required. |
| `REDIS_HOST` / `REDIS_PORT` | `127.0.0.1` / `6380` | Loopback only (compose maps host 6380 → container 6379). |
| `REDIS_PASSWORD` | `null` | Set a password if Redis is not isolated to loopback/private network. |
| `REDIS_DB` / `REDIS_CACHE_DB` | `0` / `1` | Separate databases for queue/session-agnostic data and cache. |
| `MAIL_MAILER` | `smtp` | Production: `smtp`. Local capture: Mailpit SMTP. |
| `MAIL_SCHEME` | `null` | `smtp` (STARTTLS on 587), `smtps` (implicit TLS on 465) or `null` for plain SMTP. |
| `MAIL_HOST` / `MAIL_PORT` | `127.0.0.1` / `1025` | `.env.example` targets Mailpit on loopback; **replace in production**. |
| `MAIL_USERNAME` / `MAIL_PASSWORD` | `null` | SMTP credentials in production (environment secret). |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | `alerts@certwatch.local` / `${APP_NAME}` | Sender for alert and verification e-mails. Use a domain your SMTP server is allowed to send from. |

`MAIL_FROM_ADDRESS` and `CERTWATCH_CA_BUNDLE` are the only values interpolated from the environment
into `config/certwatch.php`; everything else there is validated policy.

## Configuration validation

`App\Services\Operations\ConfigValidator::assertValid()` runs in `AppServiceProvider::boot()` for
every web/console/queue request (except when running PHPUnit; tests call the validator directly).
Invalid critical configuration throws `App\Exceptions\InvalidConfigurationException` with the list
of problems, so a broken deployment fails loudly instead of checking the wrong targets.

The validator checks:

- `certwatch.allowed_ports` non-empty, integers `1–65535`.
- `certwatch.intervals` non-empty positive integers and `default_interval` is one of them.
- `max_thresholds ≥ 1`, `max_threshold_days ≥ 1`, `default_thresholds` non-empty positive integers,
  count ≤ `max_thresholds`, each value ≤ `max_threshold_days`.
- DNS/connect/TLS timeouts `> 0` and `≤ 60` seconds.
- `job_timeout ≥ 1`, `check_lease_seconds ≥ 1`, `job_timeout < check_lease_seconds`,
  `job_timeout < queue.connections.redis.retry_after`.
- `max_check_attempts` between 1 and 10; `scheduler.batch` between 1 and 1000; `stale_minutes ≥ 1`.
- Manual rate limits positive integers; retention values and chunk size positive integers.
- `alerts.max_attempts` 1–10; non-empty non-negative `backoff_seconds`; `stale_sending_seconds ≥ 30`;
  `stale_minimum_seconds ≥ 7200`.
- `verify_peer` cannot be `false` when `APP_ENV=production`; `ca_bundle` (when set) must be a
  readable file.
- `app.timezone` must be `UTC`; the default database connection must not be `sqlite`.

`php artisan certwatch:diagnostics` lists all problems at once and exits `1` when configuration is
invalid (see [RUNBOOK.md](RUNBOOK.md)).
