# CertWatch

CertWatch is a self-hostable TLS certificate monitor: add public hostnames, and CertWatch checks
them on a schedule, independently verifies the certificate that is actually served, tracks whether
the result is fresh, and emails you when a certificate is expiring, expired, not yet valid, invalid
or unreachable.

Built with **Laravel 13**, **Livewire 4**, **Laravel Fortify**, Blade, Tailwind CSS 4, **PostgreSQL 16+**
and **Redis** (queues, cache, locks). It is designed to run on a single small server with a cron
entry and queue worker.

> **Status (2027-01-02):** implementation complete; the test suite, lint, static analysis and the
> production asset build were re-run on PostgreSQL 16 + Redis 7.2 (Memurai) on a local Windows
> machine after adding inventory tags/notes, bulk actions, CSV export, certificate-change tracking
> and dashboard analytics. The dependency lockfiles were then refreshed on 2027-01-02 after new
> advisories (`livewire/livewire` 4.4.14, `predis/predis` 3.9.0, `spomky-labs/cbor-php` 3.5.2,
> `vite-plus` 1.12.0) and all local gates were re-run. The GitHub Actions workflow last passed on
> GitHub on PHP 8.4 and 8.5 for `main` commits `7abf005` and `a41f516` (run
> [52332718557](https://github.com/hamzameziani/certwatch/actions/runs/52332718557)) and
> `5b40a7c` (run
> [52333744243](https://github.com/hamzameziani/certwatch/actions/runs/52333744243)); see
> [Actions](https://github.com/hamzameziani/certwatch/actions).
> Docker Compose is still authored but has not been executed. See
> [Verification status](#verification-status) and [docs/LIMITATIONS.md](docs/LIMITATIONS.md).

## Features

- **Accounts and security** — registration, login/logout, e-mail verification, password reset,
  password confirmation, two-factor authentication and passkeys from the Laravel Livewire starter
  kit (Fortify). Monitoring pages require a signed-in, verified account; account settings live under
  `/settings`.
- **Endpoints** — monitor public hostnames on ports allowed by the administrator (default `443`,
  `8443`). Hostnames are normalised (IDNA → lowercase ASCII, trailing dot removed); URLs, IP
  literals, wildcards and invalid labels are rejected. The target hostname + port is **immutable**
  after creation; label, check interval, paused/enabled state, tags and notes are editable.
- **Inventory and bulk actions** — organise endpoints with up to eight lowercase tags each and
  free-text notes, filter the endpoint list by tag chips, search across labels/hostnames/tags/ports,
  then pause, resume, check or delete selected endpoints in bulk. Every bulk operation is restricted
  to the signed-in owner and reports how many endpoints actually changed. The **Export CSV** action
  downloads the owner's endpoints with the current search/status/tag/sort filters applied, including
  the latest status and leaf fingerprint; spreadsheet-formula prefixes are neutralised.
- **Dashboard analytics** — portfolio status summary, fresh-and-verified coverage, 24-hour check
  success rate, an expiry-horizon distribution, upcoming expirations, a needs-attention list, open
  incidents, recent leaf-certificate changes and recent check results, all scoped to the signed-in
  account.
- **Safe checks** — one shared connection path for every check: DNS is resolved at check time, the
  whole answer set must be public (mixed or unsafe answers are rejected before any socket is
  opened), the approved IP is pinned for the connection while the original hostname is kept for SNI
  and verification. No proxies, no redirects, bounded DNS/connect/TLS timeouts.
- **Observed vs verified** — each check makes two TLS handshakes to the same pinned IP: an
  unverified observation handshake (so expired/untrusted certificates can still be described
  accurately) and a trusted verification handshake against the CA store for the original hostname.
  Differing leaf fingerprints are reported as *Check failed*, never healthy.
- **Honest status** — precedence `paused → pending → check_failed → expired → not_yet_valid →
  invalid → expiring → healthy`; freshness is separate and a result becomes stale after
  `max(2 × interval, 2 hours)` without a fresh completed check.
- **Scheduling and concurrency** — `certwatch:schedule` runs every minute: reserves due endpoints in
  bounded batches, recovers stale claims, re-dispatches pending alert deliveries. PostgreSQL
  constraints guarantee at most one active (`queued`/`running`) run per endpoint. "Check now" is
  rate-limited (6/user/minute, 2/endpoint/minute) and reuses the same reservation workflow.
- **Alerts** — per-user expiry thresholds (non-empty, positive, unique, `1..max_threshold_days`,
  at most `max_thresholds`) plus incident, recovery and certificate-change toggles. One e-mail per
  threshold per certificate fingerprint; when several thresholds are eligible on first observation
  only the smallest (most urgent) one is sent and the larger ones are recorded as superseded.
  Incidents open on expired / not yet valid / invalid / check failed and recover only after a later
  *verified* healthy or expiring result. When a completed check captures a leaf certificate whose
  SHA-256 fingerprint differs from the previous captured fingerprint for that endpoint, the result
  is recorded as a certificate change and (if the preference is enabled and the endpoint is not
  paused) one change e-mail is sent. Failed checks that capture no certificate never reset the
  comparison baseline.
- **Honest delivery states** — queued e-mails are claimed atomically; definitely pre-send failures
  are retried with backoff; an ambiguous SMTP handoff is recorded as `unknown` and never retried
  automatically. Unknown deliveries can be resolved or retried manually with an explicit duplicate
  warning, and the resolution is audited. **"Sent to transport" means the SMTP server accepted the
  message — not that it reached an inbox.**
- **Operations** — `/operations` page and `php artisan certwatch:diagnostics [--json]` show
  configuration validity, queue/Redis health, failed jobs, stuck runs, stale/overdue endpoints and
  delivery states. Per-account counts are scoped to the signed-in user. `/up` is a process-only
  health endpoint.
- **Retention** — `certwatch:prune` (scheduled daily at 03:15) deletes check history older than 90
  days and alert history older than 180 days in bounded chunks while preserving the latest result of
  every endpoint, active runs, incident state and unresolved deliveries.
- **UTC everywhere** — the application, database session and every displayed time are UTC, labelled
  as such.

## Verification status

Everything below was executed on the build machine (Windows 10/11, PHP 8.5.13, PostgreSQL 16.16 on
`127.0.0.1:5433`, Memurai 4.1.2 / Redis API 7.2.5 on `127.0.0.1:6380`, Mailpit 1.35.1) unless
marked otherwise. The test suite, Pint, PHPStan, Composer validation, both dependency audits and the
asset build were last re-run on 2026-12-28. The browser-journey evidence dates from 2026-12-22 and
was not regenerated after the 2026-12-27 dark-first UI redesign and logo-mark removal.

| Check | Result | Notes |
|---|---|---|
| `php artisan test` (PostgreSQL + Redis) | **289 passed, 0 failed, 0 skipped** | Unit + feature + integration tests; 1,402 assertions; last run 2027-01-02 |
| Real Redis worker + two concurrent scheduler processes | **passed** (2 tests) | Separate PHP processes; see `tests/Feature/Integration/RealQueueAndSchedulerTest.php` |
| Real SMTP handoff through Mailpit | **passed** | `MailpitIntegrationTest` sends over loopback SMTP 1025 and verifies the message via the Mailpit API |
| `vendor/bin/pint --test` | **passed** | |
| `vendor/bin/phpstan analyse --memory-limit=1G` (Larastan) | **0 errors** | |
| `composer validate --strict --no-check-publish` | **valid** | |
| `composer audit` | **no advisories** | Lockfile refreshed 2027-01-02 for new advisories (`livewire/livewire` 4.4.14, `predis/predis` 3.9.0, `spomky-labs/cbor-php` 3.5.2, `livewire/flux` 2.22.0); earlier refreshes 2026-12-27/28 |
| `npm audit --omit=dev` | **0 vulnerabilities** | Re-run 2027-01-02 after refreshing `vite-plus` 1.12.0 and Vite core 8.4.5000 for a new advisory |
| `npm run build` | **passed** | Vite+ production build; CSS 445.79 kB (45.72 kB gzip), passkeys JS 12.05 kB (3.90 kB gzip) |
| Migrations from empty DB → rollback → reapply | **passed** | 14 migrations on PostgreSQL 16 (including the 2026-01-02 inventory and certificate-change migration) |
| Headless-Chromium browser journey (register → verify via Mailpit → add endpoint → check now → alert e-mail → preferences → second-user isolation → delete; 320/375/768/1280 px) | **passed**, 25 screenshots (2026-12-22) | One-off evidence in [docs/evidence/e2e](docs/evidence/e2e/README.md); captures the earlier light UI and was not regenerated after the 2026-12-27 redesign. Uses public `example.com:443` for the TLS step and is not part of CI |
| Docker Compose stack (`compose.yaml`, `docker/Dockerfile`) | **not executed** | Docker is unavailable in the build environment; files are authored for parity only (YAML syntax checked) |
| GitHub Actions workflow (`.github/workflows/tests.yml`) | **passed on GitHub** (2026-12-27/28: runs [52175349616](https://github.com/hamzameziani/certwatch/actions/runs/52175349616), [52176488608](https://github.com/hamzameziani/certwatch/actions/runs/52176488608) on `7abf005`, and [52332718557](https://github.com/hamzameziani/certwatch/actions/runs/52332718557) on `a41f516`) | Both matrix legs passed — PHP 8.4 and PHP 8.5 — with `postgres:16` + `redis:7` services, Composer/asset setup, both audits, Pint, PHPStan, the test suite and the production build |
| Local test-CA TLS fixture server (valid / expired / hostname-mismatch) | **not built** | TLS outcomes are tested with an injected fake handshaker + locally generated certificates; real OpenSSL handshakes were exercised only by the one-off browser journey against `example.com:443` |

## Requirements

- **PHP ≥ 8.3** (tested on 8.5.13) with `openssl`, `pdo_pgsql`, `pgsql`, `intl`, `mbstring`, `xml`,
  `ctype`, `fileinfo`, `tokenizer`, `curl`, `zip`, `sodium`. On Linux, `pcntl` is needed for queue
  worker `--timeout` enforcement (the Docker image installs it).
- **Composer 2** and **Node.js 22+ / npm** for building front-end assets (Vite+ / Tailwind CSS 4).
- **PostgreSQL 16+** (two databases are used in development/tests: `certwatch` and `certwatch_test`).
- **Redis 7+** or a compatible server (Memurai 4.1.2 / Redis 7.2 API was used locally). The app uses
  `predis/predis`, so the `phpredis` PHP extension is optional.
- **SMTP server** for production alerts. Mailpit is used for local capture only, never as production
  SMTP.

## Quick start — local development (verified)

These are the steps equivalent to what was executed on the build machine.

```bash
composer install
cp .env.example .env                 # PowerShell: Copy-Item .env.example .env
php artisan key:generate
```

1. Create the PostgreSQL databases (or use the Docker services below). `.env.example` expects:

   | Variable | `.env.example` value |
   |---|---|
   | `DB_CONNECTION` | `pgsql` |
   | `DB_HOST` / `DB_PORT` | `127.0.0.1` / `5433` |
   | `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | `certwatch` / `certwatch` / *(empty — set one)* |

   Also create `certwatch_test` owned by a role that PHPUnit can use (see
   [Testing](#testing-and-quality-checks) for the exact credentials `phpunit.xml` pins).

2. Start Redis (or Memurai) on `127.0.0.1:6380` and — for local mail capture — Mailpit with SMTP on
   `127.0.0.1:1025` and its web UI/API on `127.0.0.1:8025`.

3. Run migrations and build assets:

   ```bash
   php artisan migrate --force
   npm ci
   npm run build
   ```

4. Start the three long-running processes (separate terminals or a process manager):

   ```bash
   php artisan serve --host=127.0.0.1 --port=8000
   php artisan queue:work redis --queue=certwatch-queue --sleep=1 --timeout=60 --tries=3
   php artisan schedule:work          # production: cron "* * * * * php artisan schedule:run"
   ```

5. Open <http://127.0.0.1:8000>, register, click the verification link (visible in Mailpit at
   <http://127.0.0.1:8025>), then add your first endpoint and press **Check now**.

Run `php artisan certwatch:diagnostics` at any time to check the runtime state.

## Quick start — Docker Compose (authored, not executed here)

`compose.yaml` defines `app` (PHP 8.5, `artisan serve` on `127.0.0.1:8000`), `worker`,
`scheduler`, `postgres:16-alpine` (`127.0.0.1:5433`, creates `certwatch` and `certwatch_test`),
`redis:7-alpine` (`127.0.0.1:6380`) and `mailpit` (`127.0.0.1:1025` / `127.0.0.1:8025`). All ports
bind to loopback only. **This stack was not run in the build environment (no Docker/WSL); treat it
as a reviewed starting point and verify it on your machine.**

```bash
cp .env.example .env
# Generate a key and paste it into APP_KEY in .env (APP_KEY is required before the first start):
php -r "echo 'base64:'.base64_encode(random_bytes(32)), PHP_EOL;"
# Optional: set DB_PASSWORD in .env (compose defaults to certwatch-local-only when empty).
docker compose up --build -d
docker compose ps
docker compose logs -f app worker scheduler
```

The `app` entrypoint waits for PostgreSQL and runs `php artisan migrate --force` (set
`CERTWATCH_SKIP_MIGRATE=1` to skip). `worker` and `scheduler` use the same image. The local mail
capture service (Mailpit) is **not** production SMTP; see [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md)
for production setup.

## Testing and quality checks

The test suite runs against **PostgreSQL and Redis**, never SQLite, and unit/feature tests never
contact the public internet (resolver, clock, TLS handshaker, mailer and queue are injected or
faked). `phpunit.xml` pins the test environment:

- `DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_PORT=5433`, `DB_DATABASE=certwatch_test`,
  `DB_USERNAME=postgres`, empty `DB_PASSWORD` (adjust `phpunit.xml` for your setup).
- `REDIS_CLIENT=predis`, `REDIS_HOST=127.0.0.1`, `REDIS_PORT=6380`, Redis DB `2` (cache DB `3`).
- `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`, `SESSION_DRIVER=array`, `MAIL_MAILER=array`.

```bash
php artisan test
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=1G
composer validate --strict --no-check-publish
composer audit
npm audit --omit=dev
npm run build
```

`composer test` chains `config:clear`, the Pint check, PHPStan and `php artisan test`.
`tests/Feature/Alerts/MailpitIntegrationTest.php` talks to a real local SMTP server on
`127.0.0.1:1025` and verifies the captured message through the Mailpit API on `127.0.0.1:8025`; it
skips itself when Mailpit is not listening. `tests/Feature/Integration/RealQueueAndSchedulerTest.php`
spawns real `queue:work` and `certwatch:schedule` child processes and skips itself if Redis is
unreachable.

The CI workflow (`.github/workflows/tests.yml`) provisions `postgres:16` on host port `5433` and
`redis:7` on host port `6380` so it matches `phpunit.xml`, then runs Composer validation, audits,
Pint, PHPStan, the test suite and the front-end build on PHP 8.4 and 8.5. Both matrix legs passed
on GitHub on 2026-12-27.

## Configuration

All CertWatch policy lives in `config/certwatch.php` and is documented variable by variable in
[docs/CONFIGURATION.md](docs/CONFIGURATION.md). Critical settings (`APP_TIMEZONE=UTC`, PostgreSQL
connection, ports, intervals, thresholds, timeouts, `JOB_TIMEOUT < lease < retry_after`, TLS
verification) are validated at boot; an invalid configuration fails clearly with
`InvalidConfigurationException`, and `php artisan certwatch:diagnostics` lists every problem.
`CERTWATCH_VERIFY_PEER=false` is rejected in production.

Common commands:

| Command | Purpose |
|---|---|
| `php artisan certwatch:schedule [--batch=N]` | One scheduler tick: reserve due checks, recover stalled runs, re-dispatch pending alerts |
| `php artisan certwatch:prune [--dry-run]` | Bounded retention cleanup (90 d checks / 180 d alerts) |
| `php artisan certwatch:diagnostics [--json]` | Health snapshot; exit `0` healthy, `1` invalid config, `2` attention needed |
| `php artisan schedule:work` / `schedule:run` | Runs the scheduled `certwatch:schedule` (every minute) and `certwatch:prune` (daily 03:15) |

## Documentation

- [docs/CONFIGURATION.md](docs/CONFIGURATION.md) — every environment variable, defaults and validation rules.
- [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) — production prerequisites, build, cron, workers, TLS/CA, mail, backups, reverse proxy, upgrades, security checklist.
- [docs/RUNBOOK.md](docs/RUNBOOK.md) — monitoring the monitor: queue/scheduler/cron failures, stuck runs, unknown deliveries, retention, restore and escalation.
- [docs/LIMITATIONS.md](docs/LIMITATIONS.md) — honest scope, known gaps and environment-specific notes.
- [docs/evidence/e2e/README.md](docs/evidence/e2e/README.md) — browser journey evidence and reproduction steps.
- [docs/PROJECT_PROGRESS.md](docs/PROJECT_PROGRESS.md) and [docs/IMPLEMENTATION_LOG.md](docs/IMPLEMENTATION_LOG.md) — step-by-step status and append-only build log.

## Project structure

```
app/
  Console/Commands/      certwatch:schedule, certwatch:prune, certwatch:diagnostics
  Contracts/             Clock, AddressResolver, TlsHandshaker
  Enums/                 endpoint status, outcomes, run/delivery/notification states
  Jobs/                  RunCheckJob, DeliverAlertJob
  Mail/                  AlertNotification
  Models/                Endpoint, CheckRun, CheckResult, AlertPreference, AlertDelivery, ThresholdState, IncidentState
  Policies/              EndpointPolicy, AlertDeliveryPolicy
  Services/
    Alerts/              AlertDecisionService, AlertDeliveryService, SmtpFailureClassifier
    Checks/              CheckRunner, CheckLifecycleService, ManualCheckService
    Dashboard/           DashboardInsights (portfolio analytics)
    Endpoints/           EndpointService, EndpointListing, HostnameNormalizer
    Network/             AddressClassifier, DnsAddressResolver
    Operations/          ConfigValidator, DiagnosticsService
    Status/              StatusEngine
    Tls/                 OpenSslTlsHandshaker, CertificateMetadataExtractor
app/Http/Controllers/    EndpointExportController (filtered owner-scoped CSV export)
config/certwatch.php     all operational policy
database/migrations/     14 migrations incl. 2026_01_01_000001..000008 (CertWatch tables) and 2026_01_02_000001 (inventory + change tracking)
resources/views/pages/   Livewire 4 single-file pages (dashboard, endpoints, alerts, operations, settings, auth)
resources/views/components/ui/  design-system Blade components
tests/                   Unit, Feature and Feature/Integration suites + fake support
compose.yaml, docker/    local Docker stack (authored, untested here)
.github/workflows/       CI with PostgreSQL + Redis services
```

## Security and limitations in brief

CertWatch connects only to addresses it resolves and classifies as public at check time, never
accepts IP literals or URLs as targets, and cannot disable certificate verification in production.
It does **not** check revocation (OCSP/CRL), does not follow redirects or use proxies, and observes
only the certificate presented to this server at check time. The starter kit has no "disable
account" feature (account deletion is supported and tested). See
[docs/LIMITATIONS.md](docs/LIMITATIONS.md) for the full list.

## License

MIT — see [LICENSE](LICENSE). Bootstrapped from the MIT-licensed Laravel Livewire starter kit.
