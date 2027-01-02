# CertWatch Limitations and Verification Gaps

This is the honest ledger of what CertWatch does **not** do, what could not be executed in the build
environment, and what was verified by a narrower method than a production deployment. If something
here matters for your use case, treat it as a requirement to close before relying on CertWatch for
critical certificates.

## Verification gaps (not executed or only partially verified)

| Area | Status | Detail |
|---|---|---|
| Docker Compose stack (`compose.yaml`, `docker/Dockerfile`, `docker/entrypoint.sh`, `docker/postgres/init/01-test-database.sql`, `.dockerignore`) | **Not executed** | Docker/WSL were unavailable on the build machine (non-admin Windows). The files are authored to mirror the verified local setup (PostgreSQL 16, Redis 7, Mailpit, PHP 8.5 with `pcntl`, Node 24 asset build) but have never been built or run. Expect to debug small issues on first use. |
| GitHub Actions CI (`.github/workflows/tests.yml`) | **Passed on GitHub (2026-12-27)** | First run failed before starting a job because the `actions/setup-node` commit SHA in the workflow had a one-character typo; the SHA was corrected (`949feb2413d6458794dcd2491c4babbbce0c15c1`, v7.1.0) and run [52175016101](https://github.com/hamzameziani/certwatch/actions/runs/52175016101) then passed on both matrix legs (PHP 8.4 in 1m10s, PHP 8.5 in 1m18s) with `postgres:16` on host port `5433` and `redis:7` on host port `6380` (matching `phpunit.xml`): Composer validation/audit, npm audit, Pint, PHPStan, `php artisan test` and the front-end build. |
| Local test-CA TLS fixture server (valid / expired / hostname-mismatch handshakes) | **Not built / not executed** | TLS outcomes are covered by unit/feature tests that inject a fake `TlsHandshaker` and locally generated certificates (`tests/Support/CertFixtures.php`, `FakeTlsHandshaker`); the real `OpenSslTlsHandshaker` was exercised only by the one-off browser journey against a real public host (`example.com:443`), not by an automated local TLS server with a test-only CA. |
| Browser journey | **One-off evidence, not CI** | A headless Chromium (Playwright) journey was run manually on 2026-12-22 against a live local stack; artefacts are in [evidence/e2e](evidence/e2e/README.md). It is not a committed automated test and is not wired into CI. |
| Accessibility | **Partial manual check only** | Keyboard Tab order and computed focus visibility were checked on the login page; responsive overflow was checked at 320/375/768/1280 px on the main pages; the mobile drawer was exercised at 375 px. No screen-reader pass, no automated axe/WAVE scan, and no manual contrast audit of every state were performed. |
| Production web server | **Not exercised** | All browser and HTTP verification used `php artisan serve` on loopback. nginx/Apache + PHP-FPM, HTTPS termination, `SESSION_SECURE_COOKIE=true` and real reverse-proxy headers were not run. |
| Production SMTP relay | **Not exercised** | Delivery was verified with the array/log mailer and the real local Mailpit SMTP server (loopback 1025/8025). No external SMTP provider, STARTTLS/`smtps`, or authentication flow was tested. |
| Linux runtime | **Not exercised** | Everything ran on Windows 10/11 with PHP 8.5.13. The Docker image installs the Linux extensions (`pcntl`, etc.) but was not built. |

## Environment-specific notes from the build machine

- **Portable services instead of Docker:** PostgreSQL 16.16, Memurai Developer 4.1.2 (Redis API 7.2.5)
  and Mailpit 1.35.1 were run as loopback-only user-space binaries under `C:\Users\<user>\Projects\_services`
  on ports `5433`, `6380`, `1025/8025`. They are not managed services and were not installed system-wide.
- **No `pcntl` on Windows:** the queue worker's `--timeout` cannot forcibly interrupt a stuck job on
  Windows. CertWatch's own job-level `CERTWATCH_JOB_TIMEOUT` (45 s), check lease (120 s) and stale-claim
  recovery keep checks from getting permanently stuck regardless. On Linux (and in the Docker image)
  `pcntl` is available for worker timeouts and `queue:restart`.
- **Predis instead of `phpredis`:** the `phpredis` PHP extension is absent, so `.env.example` and the
  tests set `REDIS_CLIENT=predis` (pure PHP). Doctrine-style Redis cluster is not used.
- **Dev `.env` credentials:** the local build used PostgreSQL user `postgres` with trust auth and an
  empty password on loopback (`127.0.0.1:5433`). That is a local-only convenience and must never be
  copied to production; `.env.example` already defaults to a dedicated `certwatch` role.

## Scope limitations of the product

### Certificate and network observation

- **No revocation checking.** OCSP and CRL are not queried. A revoked but otherwise valid certificate
  is reported as Healthy / Expiring.
- **Only the leaf certificate is evaluated and stored.** Subject, issuer, SAN, validity window and
  SHA-256 fingerprint are shown; chain structure, intermediates and root details are not displayed or
  stored.
- **The check sees only what this worker is served at check time.** Geo-DNS / CDN / load-balanced
  endpoints can present different certificates to CertWatch than to other clients. CertWatch resolves
  once per check and pins the approved address.
- **Direct TLS ports only.** Ports in `CERTWATCH_ALLOWED_PORTS` (default 443 and 8443) must speak TLS
  immediately. STARTTLS upgrade protocols (SMTP 25/587, IMAP, FTP, XMPP…), redirects, client
  certificates and proxy-required networks are not supported.
- **No proxies, no redirects.** If the worker host cannot reach the public internet directly, checks
  fail.
- **Public addresses only (SSRF policy).** Endpoints that resolve to private, loopback, link-local,
  CGNAT, multicast, documentation, reserved, or transition/mapped addresses are rejected as
  *Check failed*; you cannot monitor internal/private certificates with CertWatch.
- **Ambiguous transports are failures.** Timeouts and TLS errors are reported as `check_failed`
  (with a safe category). Errors from OpenSSL are mapped to categories rather than raw strings, so
  diagnostics are intentionally coarse.
- **Two handshakes, same IP.** The unverified observation handshake and the verified handshake run
  back-to-back against the pinned IP; if the server rotates certificates between them, fingerprints
  differ and the check is recorded as *Check failed* rather than guessing.
- **No wildcard monitoring.** You add a concrete hostname; `*.example.com` is rejected. Subdomains
  must be added individually (up to your operational limits; there is no per-user endpoint quota).
- **"Sent to transport" ≠ inbox delivery.** CertWatch records SMTP acceptance by your relay. Bounces,
  spam filtering and downstream delivery failures are outside its visibility. Ambiguous SMTP outcomes
  become `unknown` and require manual resolution.

### Target editing and inventory

- **Hostname and port are immutable after creation.** The blueprint allowed "prefer immutable target if
  robust editing cannot be implemented"; editing only supports label, check interval,
  enabled/paused state, tags and notes. To monitor a different host or port, delete the endpoint and
  add the new one. The UI explains this on the edit page. Consequently there is no "target changed"
  migration of history — deleting an endpoint cascades its runs, results, threshold state, incident
  state and deliveries immediately and irreversibly.
- **Tags and notes are owner-only metadata.** Up to eight lowercase tags (24 characters each) and
  free-text notes (up to 2,000 characters) can be stored per endpoint. Notes are shown only on that
  endpoint's page to the owner and are intentionally omitted from alert e-mails. Tags and notes are
  included in the owner-scoped CSV export; notes are plain text, not rendered Markdown or HTML.
- **Bulk actions and CSV export are synchronous per request.** Bulk pause/resume/delete and CSV
  export operate on the signed-in owner's endpoints only; bulk check still goes through the normal
  rate-limited manual-check workflow, so a large selection can be partially rate-limited and the
  result reports queued, already-active, rate-limited and skipped-paused counts separately. The CSV
  export is a filtered snapshot of the endpoint list (latest result only), not full check history.
- **Certificate-change detection is a fingerprint comparison.** A change is recorded when a check
  captures a leaf certificate whose SHA-256 fingerprint differs from the most recent earlier result
  with a captured fingerprint. It therefore reports rotations visible to this worker only, and a
  rotation between two checks followed by a return to the original certificate shows up as two
  changes. Failed checks without a captured certificate never reset the baseline. The first captured
  certificate for an endpoint is never treated as a change, and historical results are backfilled
  once by the migration using the same rule.

### Accounts and security

- **No account-disabling/suspension feature.** The Laravel Livewire starter kit does not ship one;
  users can delete their own profile (which deletes their endpoints and history), and registration,
  login, e-mail verification, password reset, password confirmation, 2FA and passkeys are supported.
  If you need to block an abusive account, remove/deactivate it in the database or add a feature.
- **No teams, roles or shared access.** Every endpoint, tag, note and alert delivery belongs to
  exactly one user; there is no admin role, shared dashboard or tag sharing across accounts. The
  first registered user has no special privileges. CSV export and bulk actions enforce the same
  owner scoping as the rest of the UI.
- **`.env.example` ships `APP_DEBUG=true`.** It is intended for local development; production must set
  `APP_DEBUG=false` and `APP_ENV=production` (see the deployment checklist).
- **`SESSION_ENCRYPT=false` by default.** Session cookies are signed/encrypted by Laravel's
  `EncryptCookies` middleware via `APP_KEY`, but the database-stored session payload is not encrypted
  at rest by default. Set `SESSION_ENCRYPT=true` if that matters for your threat model.
- **No CSP/security-header middleware beyond Laravel defaults** is configured; add headers at your
  reverse proxy if required.
- **`/up` is process-only.** It does not check PostgreSQL, Redis, cron or workers. Use
  `certwatch:diagnostics` or `/operations` for real health.
- **Rate limits** exist for "Check now" (per-user and per-endpoint per minute) and Fortify auth flows.
  There is no per-user limit on the number of endpoints or on how many checks the system runs; size
  `CERTWATCH_SCHEDULER_BATCH` and worker capacity for your expected load.

### Retention and data

- **Pruning is irreversible.** Check history older than 90 days and terminal alert deliveries older
  than 180 days are deleted by default. Only the latest result per endpoint, active runs, incident
  state and unresolved deliveries are preserved. The CSV export covers the current endpoint list
  and latest result snapshot only; there is no full-history or alert-delivery archive/export.
- **Deleting an endpoint deletes its history** (runs, results, thresholds, incident state and
  deliveries) through database cascades.
- **No built-in backup tooling.** Use `pg_dump`/`pg_restore` and protect `.env`/`APP_KEY` separately.
- **Redis is not a source of truth.** Queue jobs lost from Redis are re-dispatched by the scheduler
  sweep for runs/deliveries still marked active/pending, and cache data (including the scheduler
  heartbeat and rate-limit counters) can be lost on restart.

### Operations and observability

- **The app cannot verify external processes.** It does not know whether cron or the queue worker is
  running; a stale scheduler heartbeat or undrained queue is the only indirect signal. Monitor them
  externally.
- **Logging** is to `storage/logs` (Laravel channels), not a log shipper or metrics endpoint. There is
  no Prometheus/OpenTelemetry exporter; `certwatch:diagnostics --json` is the machine-readable
  snapshot.
- **No user-facing time zone support.** All timestamps are UTC and labelled `UTC`.
- **Single-region, single-instance design.** The scheduler relies on the shared Redis cache for
  `onOneServer()` / `withoutOverlapping()`. Multiple instances behind a load balancer are not tested.
  The Docker `app` service uses `artisan serve` for simplicity, not as a production web server.

### Testing limitations

- Automated tests run on PostgreSQL 16 and a local Redis-compatible server, but two integration tests
  are environment-dependent:
  - `tests/Feature/Alerts/MailpitIntegrationTest.php` skips itself when nothing is listening on
    `127.0.0.1:1025`. It passed in the verified run (Mailpit was running).
  - `tests/Feature/Integration/RealQueueAndSchedulerTest.php` skips itself when Redis is unreachable.
    It passed in the verified run and spawns real `queue:work` / `certwatch:schedule` child processes.
- Unit and feature tests never contact the public internet; the resolver, TLS handshaker, clock and
  mail transport are injected/faked (`tests/Support`). TLS fixtures use locally generated certificates.
- The single browser journey uses the public host `example.com:443` for its TLS step (outside CI).
  Its "expiring soon" alert depended on `example.com`'s certificate having fewer than 90 days left on
  2026-12-22 (~63 days observed at the time); re-running later can legitimately yield a different
  status/subject if the certificate has been renewed.
- The test suite's `phpunit.xml` pins local credentials (PostgreSQL port 5433, user `postgres`, empty
  password; Redis port 6380, DBs 2/3). Adjust it for a different setup or rely on the CI service
  mappings.
