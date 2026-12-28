# CertWatch — Implementation Log

Append-only record of work performed. Timestamps are UTC.

## 2026-12-21 — S01 Inspect environment and establish progress

- **Prerequisite inspection:** `C:\Users\<user>\Projects` was empty. Probed PATH tools: PHP 8.5.13 (XAMPP), Composer 2.11.3, Node v26.15.0, npm (ps1 blocked, npm.cmd works), Git 2.55. No Docker, WSL, PostgreSQL, or Redis installed. Internet reachable (Packagist 200, npm 200, GitHub 200). `pdo_pgsql`/`pgsql` DLLs present in `C:\xampp\php\ext` but commented out in `php.ini`; `phpredis` DLL absent.
- **Planned changes:** Enable pdo_pgsql/pgsql in XAMPP `php.ini` (backed up), provision portable PostgreSQL 16.16 and Memurai 4.1.2 (Redis 7.2 API) under `C:\Users\<user>\Projects\_services`, create project dir from official `laravel/livewire-starter-kit` main (Laravel 13), create progress/log docs.
- **Files changed:** `docs/PROJECT_PROGRESS.md`, `docs/IMPLEMENTATION_LOG.md`, `C:\xampp\php\php.ini` (extensions + xdebug trigger mode, backup `php.ini.certwatch-backup`).
- **Services provisioned:**
  - PostgreSQL 16.16: `initdb` + `pg_ctl start` on 127.0.0.1:5433; databases `certwatch`, `certwatch_test`; verified `select version()` → PostgreSQL 16.16.
  - Memurai 4.1.2 (Redis API 7.2.5): extracted MSI via `msiexec /a`, config in `_services\memurai\data\memurai.conf` (bind 127.0.0.1, port 6380, no persistence); verified `PING` → `PONG`.
- **Tests run:** `php -m` shows pdo_pgsql/pgsql/openssl/intl/mbstring/xml/ctype/fileinfo/tokenizer; `pg_isready` accepting connections; `memurai-cli ping` PONG.
- **Fixes:** none.
- **Open risks:** Docker unavailable (Compose files will be authored but cannot be executed here); no pcntl on Windows; npm.ps1 blocked (use npm.cmd); portable services run in user space and must be restarted after reboot.
- **Next action:** S02 bootstrap.

## 2026-12-21/22 — S02 Bootstrap Laravel and local infrastructure

- **Done:** Cloned `laravel/livewire-starter-kit` main into `C:\Users\<user>\Projects\certwatch` (Laravel 13.48.0, Livewire 4, Fortify, Flux, PHPUnit 12, Pint, Larastan). Added `predis/predis ^3.8.2`. Configured local `.env` (PostgreSQL `127.0.0.1:5433` db `certwatch`, Redis `127.0.0.1:6380` DBs 0/1, queue/cache redis, session database, Mailpit SMTP `127.0.0.1:1025`). `.env.example` rewritten with placeholders and no secrets. Authored `compose.yaml`, `docker/Dockerfile`, `docker/entrypoint.sh`, `docker/postgres/init/01-test-database.sql` (later `.dockerignore`) as a loopback-only parity stack; not executed. Mailpit 1.35.1 provisioned locally. Fixed PostgreSQL listen addresses to include `127.0.0.1,::1` on port 5433.
- **Files:** `composer.json/lock`, `package-lock.json`, `.env.example`, `compose.yaml`, `docker/*`, `config/database.php`, `config/queue.php`, `routes/web.php`, starter pages.
- **Verification:** `composer validate --strict --no-check-publish` valid; `php artisan about` OK; `php artisan route:list` 65 routes; `/up` returns 200 (process-only); `npm.cmd run build` OK; app booted on `127.0.0.1:8000` with PostgreSQL + Redis reachable.
- **Open risks:** Docker stack not built/run (no Docker/WSL).
- **Next action:** S03 configuration/quality baseline.

## 2026-12-21/22 — S03 Baseline configuration and automated quality

- **Done:** Added `config/certwatch.php` (allowed ports, intervals, defaults, timeouts, worker/lease bounds, scheduler batch, manual rate limits, retention, alerts, TLS policy; env-driven via `CERTWATCH_*`). Added `ConfigValidator::assertValid()` called from `AppServiceProvider::boot()` (skipped under PHPUnit, tested directly): UTC timezone, non-sqlite DB, valid ports/intervals/thresholds/timeouts, `job_timeout < lease < retry_after`, production `verify_peer=false` rejected, CA bundle readable. `config/app.php` UTC hard-coded; PostgreSQL session timezone UTC. `phpunit.xml` pins `APP_ENV=testing`, PostgreSQL `127.0.0.1:5433` db `certwatch_test` user `postgres` empty password, Predis Redis `127.0.0.1:6380` DBs 2/3, array mail/cache/session, sync queue. Authored `.github/workflows/tests.yml` (PHP 8.4/8.5 matrix, `postgres:16` on 5433, `redis:7` on 6380, validate/audit/pint/phpstan/test/build).
- **Verification:** `ConfigValidatorTest` covers each rule; tests run on PostgreSQL/Redis without public internet; YAML syntax of workflow validated later with `symfony/yaml`; `php artisan config:show certwatch` OK.
- **Open risks:** CI workflow never ran on GitHub.
- **Next action:** S04 auth boundaries.

## 2026-12-22 — S04 Authentication and account boundaries

- **Done:** Kept starter-kit registration/login/logout, email verification, password reset, password confirmation, 2FA and passkeys. All monitoring routes (`/dashboard`, `/endpoints`, `/endpoints/create`, `/endpoints/{endpoint}`, `/endpoints/{endpoint}/edit`, `/alerts`, `/operations`) placed in `web` + `auth` + `verified` group; `/settings/security` also `RequirePassword`. Customized auth screens to the design system without removing accessibility/functional flows. Fortify rate limiters in place. No account-disabling feature exists in the starter kit (profile self-deletion only) — documented.
- **Files:** `routes/web.php`, `routes/settings.php`, `config/fortify.php`, `app/Providers/FortifyServiceProvider.php`, auth pages/layouts, auth tests.
- **Verification:** `tests/Feature/Auth/*` (Authentication, EmailVerification, PasswordConfirmation, PasswordReset, Registration, TwoFactorChallenge) + `tests/Feature/Settings/*` pass; verified routes redirect unverified users to `/email/verify`; unauthenticated users to `/login`.
- **Open risks:** none beyond disclosed missing account-disable feature.
- **Next action:** S05 schema.

## 2026-12-22 — S05 Database schema, indexes and model relationships

- **Done:** 13 migrations total; CertWatch migrations `2026_01_01_000001`–`000008` create `endpoints`, `check_runs`, `check_results`, `alert_preferences`, `alert_deliveries`, `threshold_state`, `incident_state` (+ starter tables). Constraints include unique `(user_id, hostname, port)`, partial unique index for active (`queued`/`running`) run per endpoint, unique `check_results.check_run_id` (one immutable result per completed run), unique `(endpoint_id, fingerprint_sha256, threshold_days)`, unique delivery intent keys, cascading FKs from endpoints/users; indexes for due scheduling (`enabled, next_check_at, id`) and history lookups. Eloquent models with `immutable_datetime` casts + relationships + factories for endpoint, check run/result, alert preference/delivery, threshold state, incident state.
- **Verification:** `migrate:fresh` → `migrate:rollback` → `migrate` exit 0 on PostgreSQL 16 (13 migrations); schema constraint/factory/relationship tests pass in the feature suites.
- **Open risks:** none.
- **Next action:** S06 policies/validation.

## 2026-12-22 — S06 Access policies and endpoint input validation

- **Done:** `HostnameNormalizer` (IDNA → lowercase ASCII, trailing dot stripped; rejects URLs, IP literals, wildcards, invalid labels/empty), `EndpointService` (create/update/delete/check-now, owner-scoped, validates allowed ports and approved intervals, catches duplicate races via DB constraint, preserves immutable target, never accepts `user_id` from input), `EndpointPolicy`. Cross-user access returns 404 on Livewire pages/actions.
- **Verification:** `EndpointServiceTest` (canonicalization, malformed/encoded hosts, duplicate handling, ports, intervals, ownership/input tampering), `LivewirePagesTest` cross-user action tests (`checkNow`, `resolveUnknown` on another user's resources → 404, no state change); all passing.
- **Open risks:** none.
- **Next action:** S07 network safety.

## 2026-12-22 — S07 Destination policy, DNS safety and pinned connections

- **Done:** Contracts `Clock`, `AddressResolver`, `TlsHandshaker`; `AddressClassifier` (IPv4/IPv6 public vs private/loopback/link-local/CGNAT/multicast/documentation/reserved, IPv4-mapped IPv6 and transition address normalization; fail-closed on any non-public answer; empty/malformed answers rejected); `DnsAddressResolver` resolves at check time; `CheckRunner` uses one shared path for every check, resolves immediately before connecting, pins the approved numeric IP while preserving original hostname for SNI/verification, never uses proxies or redirects, bounded DNS/connect/TLS timeouts via stream contexts, closes sockets in `finally`.
- **Verification:** `AddressClassifierTest` (all ranges/normalization), `CheckRunnerTest` (mixed public/private answers fail before connector, loopback/link-local blocked, DNS failure/empty answer, pinned IP + original hostname verified on fake handshaker, DNS rebind simulation, timeout/connect/TLS error mapping, unexpected exception → internal failure).
- **Open risks:** none.
- **Next action:** S08 TLS observation/verification.

## 2026-12-22 — S08 TLS observation and independent verification

- **Done:** `OpenSslTlsHandshaker` performs bounded TLS handshakes against the pinned IP with SNI/peer-name for the original hostname; `CheckRunner` performs an unverified observation handshake and an independent verified handshake against the CA store (system or `CERTWATCH_CA_BUNDLE`), explicitly compares leaf fingerprints, records incoherent/incomplete evidence as never-healthy failure; `CertificateMetadataExtractor` extracts subject/issuer/SAN/validity/fingerprint via PHP OpenSSL; safe error categories without raw OpenSSL string parsing; typed immutable result/outcome values.
- **Verification:** `CheckRunnerTest` + `CheckLifecycleTest` with `FakeTlsHandshaker` and locally generated certs (`tests/Support/CertFixtures.php`): success, verification failure keeps observed metadata, mismatched fingerprints inconsistent, verified handshake without captured cert indeterminate, observation disabled, timeouts, TLS errors, incoherent dates. Real OpenSSL path exercised by the one-off E2E against `example.com:443`.
- **Not done:** isolated local test-CA TLS fixture server (valid/expired/hostname-mismatch) was not built; disclosed in LIMITATIONS and progress.
- **Next action:** S09 status engine.

## 2026-12-22 — S09 Status engine and time semantics

- **Done:** Pure clock-injected `StatusEngine`: precedence `paused → pending → check_failed → expired → not_yet_valid → invalid → expiring → healthy`; expired/not-yet-valid applied from coherent captured leaf dates before generic invalid; expiring when verified valid leaf remaining ≤ largest configured threshold; unverified/inconsistent evidence never healthy; freshness independent (stale after `max(2×interval, 2h)`); presentation labels/explanations mapped per state.
- **Verification:** `tests/Unit/StatusEngineTest.php` table-driven boundaries 0/1 s/1/7/14/30 days, time zones, future validity, inconsistent fingerprints, paused/absent results, stale deadline, invalid verification; all passing.
- **Open risks:** none.
- **Next action:** S10 lifecycle persistence.

## 2026-12-22 — S10 Persist check runs and lifecycle

- **Done:** `CheckLifecycleService` reserves runs transactionally with row locks, claim sets `running` with lease (`started_at`, `attempt_count`), finalize is idempotent and transactional: completed runs get exactly one immutable `check_result` (network failures included); endpoint deleted mid-check → run `failed` (abandoned) with no result; internal failure → completed + `check_failed`; due-exhausted stale claim with existing endpoint → internal-failure result finalized completed; projection (`latest_check_id`, `last_checked_at`, `next_check_at`) updated only when newest by `observed_at` with id tie-breaker; `next_check_at` advances by interval from newest observation and never backwards; I/O outside DB transactions.
- **Verification:** `CheckLifecycleTest` (reserve, claim lease/double-claim refusal, finalize exactly one result, duplicate finalize, older result never replaces newer, schedule advance/never-backwards, deleting endpoint abandons active runs without result and cascades history, job end-to-end with fake network, retry then internal failure, recover stale claims/exhausted attempts) + `CheckRunnerTest`; all passing.
- **Open risks:** none.
- **Next action:** S11 scheduler/queue/manual checks.

## 2026-12-22 — S11 Scheduler, queue, manual checks and recovery

- **Done:** `certwatch:schedule [--batch=N]` reserves due enabled endpoints in bounded batches (`CERTWATCH_SCHEDULER_BATCH`), requeues stale claims, re-dispatches queued runs with lost jobs after grace, sweeps stale sending alerts → `unknown` and pending deliveries after grace; writes shared-cache heartbeat `certwatch:scheduler:last_tick`; logged summary table + structured `scheduler.tick` / `scheduler.tick_failed` (with correlation id). Registered every minute in `routes/console.php` with `withoutOverlapping(5)->onOneServer()`; retention prune daily 03:15. `ManualCheckService` + `requestManual` enforce per-user (6/min) and per-endpoint (2/min) limits and reuse reservation; already-active state returns truthful feedback. `RunCheckJob`/`DeliverAlertJob` queued on Redis queue `certwatch-queue`; `job_timeout` 45 s < lease 120 s = `retry_after` 120 s.
- **Verification:** `CheckLifecycleTest` scheduler tests (batch limit, ordering, paused/future/busy untouched, next_check_at advanced), `ManualCheckTest` (rate limits, duplicate active run, queued feedback), `RealQueueAndSchedulerTest` with real Redis + two overlapping `certwatch:schedule` subprocesses reserving a due endpoint exactly once; all passing.
- **Open risks:** none.
- **Next action:** S12 alerts/incidents.

## 2026-12-22 — S12 Alert decisions and incident state

- **Done:** `AlertDecisionService` evaluates alert preferences (thresholds + incident/recovery toggles), threshold eligibility only for verified currently valid leaf when `0 < remaining ≤ N×86400`; on multiple eligible thresholds sends only smallest `N` and records larger eligible configured thresholds as `superseded` in `threshold_state` in the same transaction as the alert intent; one delivery per threshold per certificate fingerprint; renewal resets evaluation; incident opens on invalid/expired/not_yet_valid/check_failed and closes only after a later verified healthy/expiring result; durable unique delivery intents created transactionally; re-evaluation of older results ignored.
- **Verification:** `tests/Feature/Alerts/AlertDecisionTest.php` matrix (boundaries, first observation inside multiple thresholds, superseded rows, renewal, already expired, preference changes, incident open/recovery, duplicates, concurrent/out-of-order eval); all passing.
- **Open risks:** none.
- **Next action:** S13 delivery/history.

## 2026-12-22 — S13 Email delivery, retries and delivery history

- **Done:** `AlertDeliveryService` atomically claims `pending` deliveries, marks `sending`, sends `AlertNotification` (HTML + text, UTC, subject includes threshold/incident context, no sensitive data) to the user's verified account email; on success marks `sent` + `sent_at` with log `alert.sent_to_transport`; definite pre-send failures retried with backoff `[30,120,300]` up to `CERTWATCH_ALERT_MAX_ATTEMPTS`, then `failed`; ambiguous handoff or stale `sending` (>300 s) → `unknown`, never retried automatically; `resolveUnknown` authorization + audit (`resolved_at`, `resolved_by`, `resolution_note`) with duplicate warning for retry; `sweepPending` re-dispatches lost jobs. Delivery history scoping validated.
- **Verification:** `tests/Feature/Alerts/AlertDeliveryTest.php` (content, dedupe, pending recovery, transport acceptance, retryable failure/backoff, ambiguous → unknown, exhaustion, stale sending, manual resolution/retry authorization/audit) + `MailpitIntegrationTest` (real loopback SMTP → Mailpit 1025, verified via Mailpit API 8025; passed in final run, auto-skips if Mailpit absent) + `SmtpFailureClassifierTest`; real worker delivery verified by `RealQueueAndSchedulerTest` (log mailer, `sent_to_transport`, subject `[CertWatch] Main site expires within 14 days`).
- **Open risks:** real external SMTP relay unverified; "sent" means transport acceptance only.
- **Next action:** S14 design system/shell.

## 2026-12-22 — S14 Design system and application shell

- **Done:** Warm-neutral canvas, deep slate text, single teal accent, thin borders, compact system font stack; removed Instrument Sans/@fonts and bunny font plugin from `vite.config.js`; tokens/focus rings in `resources/css/app.css`; reusable Blade UI components (`x-ui.button`, `input`, `card`, `alert`, `empty-state`, `badge`, `page-header`, icons, etc.); responsive app shell in `resources/views/layouts/app/sidebar.blade.php` (desktop sidebar, mobile top bar with `aria-controls="mobile-navigation"` button + drawer, navigation Dashboard/Endpoints/Alerts/Operations + settings/logout); auth layout customized.
- **Verification:** `npm.cmd run build` passes; output assets only `app-*.css` (417.97 kB / 43.57 kB gzip), `app-*.js` (0 kB), `passkeys-*.js` (12.07 kB); no font assets. Browser evidence: 25 screenshots, zero horizontal overflow at 320/375/768/1280 across dashboard/endpoints/endpoint detail/alerts/operations; mobile drawer at 375 opens (`aria-expanded=true`), navigates and closes; login Tab order shows visible focus on all interactive controls.
- **Not done:** screen-reader/axe audit.
- **Next action:** S15 dashboard/listing.

## 2026-12-22 — S15 Dashboard and endpoint listing

- **Done:** Dashboard Livewire page computes aggregates from scoped user data using `StatusEngine` (counts by status, open incidents, recent incidents/endpoints, empty state with "Add your first endpoint" CTA, never infers healthy from stale/unknown); `/endpoints` uses `EndpointListing` with server-side scoped search/status/interval filters, stable sorting and `LengthAwarePaginator`, status computed over eager-loaded endpoints (single query, no N+1), freshness shown separately (stale badge after `max(2×interval, 2h)`), accessible table/cards, responsive layout, check-now action with loading/feedback.
- **Verification:** `DashboardTest`, `LivewirePagesTest` (isolation, counts, filters across pagination, search/sort, empty state, stale, no false healthy); browser journey shows empty dashboard then populated dashboard.
- **Open risks:** none.
- **Next action:** S16 endpoint pages.

## 2026-12-22 — S16 Endpoint create, edit, detail and history

- **Done:** Livewire pages `endpoints/create`, `endpoints/show`, `endpoints/edit`; owner enforced via `mount(Endpoint $endpoint)` + `abort_unless($endpoint->user_id === auth()->id(), 404)`; create validates/normalizes hostname, allowed port and interval, shows allowed values and policy explanation; edit permits label/interval/enabled only and explains immutable target; delete uses `wire:confirm` native confirmation, cascades history, redirects to `/endpoints` with flash "Endpoint deleted along with its check history" (also shown in empty state); detail shows canonical target, status + freshness, last check UTC, observed vs verified sections, subject/issuer/SAN/fingerprint/validity when available, safe error categories, paginated history table; check-now button with truthful queued feedback.
- **Verification:** `EndpointServiceTest`, `LivewirePagesTest` (create/edit/delete redirects + flash, validation retention, cross-user 404/tampering, pagination, check-now), `PagesSmokeTest`; browser journey covered create → pending → healthy → expiring → edit page → delete confirmation → flash → 404 after delete.
- **Open risks:** target changes are not supported (immutable by design, blueprint-permitted).
- **Next action:** S17 alerts screens.

## 2026-12-22 — S17 Alert preferences and notification screens

- **Done:** `/alerts` Livewire page: thresholds as comma/newline text parsed into non-empty positive unique sorted bounded list (`1..CERTWATCH_MAX_THRESHOLD_DAYS`, count ≤ `CERTWATCH_MAX_THRESHOLDS`) with clear validation messages; incident/recovery toggles; verified recipient email displayed; UTC interpretation + default thresholds + delivery semantics explained; default thresholds come from `User::alertPreference()` lazy `firstOrCreate` defaults; delivery history table with filters (state/type) + pagination, honest labels ("Sent to transport" for `sent`, queued/sending/failed/unknown explained, never "delivered"); unknown deliveries offer resolve/retry with explicit duplicate warning, calling `AlertDeliveryService::resolveUnknown` (audit + authorization via `AlertDeliveryPolicy`/Gate); all queries scoped to signed-in user.
- **Verification:** `LivewirePagesTest` (defaults, validation matrix, save + persist, toggles, history filtering/pagination, resolve/retry authorization including cross-user 404, duplicate warning), `AlertDecisionTest` preference effects; browser journey: saved thresholds `90, 60, 30`, toggle round-trip persisted, delivery row shows "Sent to transport".
- **Open risks:** none.
- **Next action:** S18 operations/diagnostics/retention.

## 2026-12-22 — S18 Operational health, logs, diagnostics and retention

- **Done:** `DiagnosticsService` snapshot (config validity, app/runtime, checks queued/running/completed 24h/failed 24h/stuck running/queued beyond grace, endpoints total/enabled/stale/overdue/problem, deliveries pending/sending/sent 24h/failed 24h/unknown unresolved/stale sending, Redis PING health + queue depth, failed_jobs, scheduler heartbeat) and attention items; `/operations` Livewire page with per-account counts scoped to signed-in user and global infra sections without other users' endpoint/delivery/run details; `php artisan certwatch:diagnostics [--json]` exit codes 0 healthy / 1 invalid config / 2 attention needed; structured logs (`scheduler.tick`, `scheduler.tick_failed` + correlation id, `check.started/completed/failed/retry`, `alert.sent_to_transport`, `alert.delivery_unknown`) with redaction (no message bodies, PEM, credentials, cookies); `certwatch:prune [--dry-run]` bounded chunks of 500: deletes check results/runs older than 90 d and terminal deliveries older than 180 d, preserves latest result per endpoint, active runs, incident state, pending/sending/unresolved unknown deliveries, prunes obsolete threshold_state rows for non-current fingerprints; scheduled daily 03:15; `/up` is framework process-only health.
- **Verification:** `DiagnosticsTest` (snapshot, scoping, attention items, CLI output/exit codes 0/1/2, redaction), `PruneCommandTest` (retention boundaries, preservation rules, chunking, dry-run, threshold state pruning), `LivewirePagesTest` operations page scoping; diagnostics executed on dev stack → config valid, Redis OK, exit 0; browser journey `/operations` rendered config valid + recipient and no leak to second user.
- **Open risks:** cron/worker liveness must be monitored externally (documented in RUNBOOK).
- **Next action:** S19 full regression/security.

## 2026-12-22 — S19 Comprehensive backend and security regression

- **Done / findings:** Full review of authorization, SSRF boundary, state machines, transactions, concurrency, retries, freshness. Added cross-user Livewire action tests (`checkNow` and `resolveUnknown` with another user's endpoint/delivery → 404, no state/queue change) and service-level ownership/target tampering test. Fixed transient scheduling hysteresis: completed check advances `next_check_at` by interval (never backwards) in projection with tests. Fixed `DatabaseTruncation` cross-test leak in `RealQueueAndSchedulerTest` (manual `TRUNCATE ... RESTART IDENTITY CASCADE` + Redis flush in setUp/tearDown, no `DatabaseTruncation`). Verified session/CSRF defaults via tinker: `web` middleware includes `PreventRequestForgery`, `session.http_only=true`, `same_site=lax`, `encrypt=false`, timezone UTC. Final dependency audit finding: `composer audit` on 2026-12-22 flagged `league/commonmark` <2.11.1 (PKSA-pfdn-kcbw-n4m7, reported 2026-12-22T01:50Z); updated with `composer update league/commonmark --with-dependencies --no-interaction` to 2.11.1, then re-ran full suite.
- **Verification (final run):** `php artisan test` → **264 passed, 0 failed, 0 skipped** (~28 s, PostgreSQL 16 + Memurai + Mailpit); `vendor/bin/pint --test` passed; `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` 0 errors; `composer validate --strict --no-check-publish` valid; `composer audit` "No security vulnerability advisories found."; `npm.cmd audit --omit=dev` 0 vulnerabilities; `npm.cmd run build` passed; secret scan of project files (private keys, long base64, GitHub/AWS/OpenAI tokens) found none; `.env` ignored by git and untracked.
- **Open risks:** none open at commit time; advisories can change later — re-run `composer audit`/`npm audit` on schedule.
- **Next action:** S20 E2E/UI QA.

## 2026-12-22 — S20 End-to-end and interface quality assurance

- **Setup:** Started `php artisan serve --host=127.0.0.1 --port=8000`, real `php artisan queue:work redis --queue=certwatch-queue --sleep=1 --timeout=60 --tries=3`, and `php artisan schedule:work` against PostgreSQL 16 + Memurai + Mailpit. Installed Playwright + Chromium in a temp directory (one-off, not a project dependency). Wrote `journey.js` (copied as `docs/evidence/e2e/journey.cjs`).
- **First attempt:** Completed all owner steps but failed at the second-user step because of a variable-shadowing bug in the throwaway script (`second` check result shadowed the second user object). Fixed script variable name; reset dev DB (`migrate:fresh`) + Redis DBs 0/1; deleted stale evidence; reran.
- **Final attempt — PASS (0 errors, 31 steps, 25 screenshots, 20 responsive checks, ~28 s):**
  - **Browser (Playwright headless Chromium):** register (`e2e-owner-…@example.test`) → redirected to `/email/verify`; verification e-mail captured in Mailpit ("Verify your email address"); clicked link → `/dashboard`; empty state "Add your first endpoint"; created endpoint `example.com:443` "Example site"; "Check now" → queued feedback → real Redis worker completed (~1.8 s) → status `Healthy`, 1 history row, no alert at default thresholds (30/14/7/1).
  - **Local SMTP / Mailpit (local transport test only):** captured alert `[CertWatch] Example site expires within 90 days` to owner after saving thresholds `90, 60, 30` and running second check (`Expiring soon`, ~63 days remaining on `example.com` cert at the time); body explains 63 days vs 90-day threshold; `/alerts` delivery history shows "Sent to transport"; delivery row + subject present.
  - **Network (real public TLS observation):** `example.com:443` real handshake by app (subject/issuer/SAN/fingerprint/validity recorded in DB); used only for this one-off journey, not for automated tests/CI.
  - **Preference change:** unchecking recovery + saving → after reload `recoveryAfter=false`, thresholds still `90, 60, 30`; re-checked and saved.
  - **Pages:** `/operations` shows config valid and mentions owner e-mail; dashboard mentions "Example site"; edit page explains immutable target.
  - **Responsive / shell:** zero overflow at 320/375/768/1280 on dashboard, endpoints, endpoint detail, alerts, operations; mobile drawer at 375 opens (`aria-expanded=true`), navigates to `/endpoints`, closes.
  - **Second user isolation:** registered + verified `e2e-second-…@example.test`; empty dashboard, no owner data leak on `/endpoints` or `/alerts`; owner's `/endpoints/1` and `/endpoints/1/edit` return **404**; no owner delivery leak.
  - **Delete:** native `confirm` text "Delete Example site and all of its history? This cannot be undone." accepted → redirect to `/endpoints` → flash shown → endpoint URL returns 404.
  - **Keyboard:** login page Tab order — password, submit, "Forgot your password?", remember checkbox show `focusVisible=true` with visible outline.
  - **Fix made from journey:** endpoints index now renders the `session('status')` flash both when endpoints exist and in the empty state; regression test added (`LivewirePagesTest` asserts flash after delete → index shows message; suite then 264 passed).
- **Artefacts:** `docs/evidence/e2e/` (25 PNGs, `results.json`, `journey.cjs`, `README.md`).
- **Limitations:** one-off evidence outside CI; uses public `example.com:443`; no screen-reader audit; keyboard check limited to login page.
- **Cleanup:** After E2E stopped server/worker/scheduler processes, reset dev DB (`migrate:fresh`), flushed Redis DBs 0/1.
- **Next action:** S21 docs.

## 2026-12-22 — S21 Deployment documentation and release checks

- **Done:** Replaced starter README with full CertWatch README (features, verification status table, requirements, quick start, testing, CI, config, commands, docs links, project structure, limitations, license). Wrote `docs/CONFIGURATION.md` (every env var in `config/certwatch.php` + app/DB/Redis/session/mail vars, validation rules), `docs/DEPLOYMENT.md` (processes, production install without Docker, first user/verification, systemd worker, cron/scheduler, CA bundle, mail, backups/restore, retention, egress restrictions, TLS observation limits, reverse proxy/HTTPS, upgrades/vulnerability checks, Compose stack labelled not executed, deployment checklist, troubleshooting), `docs/RUNBOOK.md` (diagnostics exit codes/counters, scheduler/worker/Redis failures, check failures/incidents, unknown delivery resolution + audit, failed jobs, retention/data-loss notes, backup/restore drill, config changes, escalation matrix, log redaction, `/up`), `docs/LIMITATIONS.md` (untested items + product scope limits), `docs/evidence/e2e/README.md`.
- **Hardening of authored Compose files:** added `.dockerignore`; compose now passes `DB_PASSWORD: ${DB_PASSWORD:-certwatch-local-only}` to app/worker/scheduler so it matches the postgres service default; YAML syntax of `compose.yaml` and `.github/workflows/tests.yml` validated with `symfony/yaml` (both parse; top-level keys correct). Docker stack remains **unexecuted** (no Docker).
- **Verification:** All documented PHP/npm commands match actual executed commands/outputs; README links checked against existing files; no secrets in docs; `.env.example` placeholders only.
- **Open risks:** Docker Compose and GitHub Actions unexecuted (disclosed prominently).
- **Next action:** S22 final verification/handoff.

## 2026-12-22 — S22 Final review, full verification and handoff

- **Final verification (in order, after last code/dependency/doc change; PHP commands with `XDEBUG_MODE=off`):**
  - `vendor/bin/pint --test` → `{"tool":"pint","result":"passed"}` (exit 0).
  - `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` → `{"tool":"phpstan","result":"passed","errors":0}` (exit 0).
  - `php artisan test` → **passed: 264 tests, 264 passed, 0 failed, 0 errors, 0 skipped** (27–28 s) on PostgreSQL 16 + Memurai 4.1.2 + Mailpit 1.35.1 (real Redis worker/scheduler subprocess tests and Mailpit SMTP test included, none skipped).
  - `composer validate --strict --no-check-publish` → `./composer.json is valid` (exit 0).
  - `composer audit` → `No security vulnerability advisories found.` (exit 0) after updating `league/commonmark` 2.10.15 → 2.11.1.
  - `npm.cmd audit --omit=dev` → `found 0 vulnerabilities` (exit 0).
  - `npm.cmd run build` → built in ~1.0 s; `app-CbhGVZBr.css` 417.97 kB (gzip 43.57 kB), `app-BvRk9kiK.js` 0.00 kB, `passkeys-CsxEE3hN.js` 12.07 kB (gzip 3.90 kB); no font assets.
  - `php artisan migrate:fresh --force` → 13 migrations DONE (exit 0); `php artisan migrate:rollback --force` → all rolled back (exit 0); `php artisan migrate --force` → all reapplied (exit 0).
  - Redis dev DBs 0/1 flushed; `php artisan certwatch:diagnostics` → Configuration valid, Redis OK, "No items currently need attention." (exit 0; heartbeat "none recorded" expected after cache flush/stops).
  - `php artisan route:list --json` → 65 routes; monitoring routes show `web, Authenticate, EnsureEmailIsVerified`; `/up` with no middleware.
  - YAML parse check (`symfony/yaml`) → `.github/workflows/tests.yml` and `compose.yaml` parse cleanly.
  - Secret scan: no private keys/tokens/long base64 in project files; `.env` ignored by `.gitignore` and untracked.
  - Stopped background server/worker/scheduler processes; dev DB left freshly migrated with no E2E data.
- **Progress audit:** all S01–S22 rows updated with evidence and caveats; untested items listed in `docs/PROJECT_PROGRESS.md` and `docs/LIMITATIONS.md`.
- **Known unverified items (disclosed, not blocking blueprint gates):** Docker Compose stack (no Docker/WSL), GitHub Actions run on GitHub (no runner), local test-CA TLS fixture server (not built), production web server/HTTPS/production SMTP relay (not exercised), screen-reader/axe audit (not performed), Linux runtime (only via unexecuted Dockerfile).
- **Commit:** all project work committed to the existing git repository (`.env`, `vendor`, `node_modules`, build outputs excluded; evidence screenshots + results committed).
- **Next action:** none required for blueprint scope; follow-ups listed in `docs/PROJECT_PROGRESS.md` (run Compose on a Docker host, push to trigger CI, optional TLS fixture tests + accessibility audit).

## 2026-12-22 — Post-blueprint UI fix, polish and branding pass

- **Trigger:** review of `/settings/profile` in a dark-preference OS showed white headings and dark-scheme Flux controls on the light canvas; the stock Flux settings/auth screens also clashed with the custom CertWatch design system and the starter-kit logo/favicon was still generic.
- **Root cause:** Tailwind/Flux `dark:` utilities followed `prefers-color-scheme` (no class-based dark variant was configured); CertWatch is intentionally light-only. The stock settings pages also offered a non-functional Dark/System appearance toggle.
- **Done:**
  - `resources/css/app.css`: added `@custom-variant dark (&:where(.dark, .dark *));` so `dark:` styles only apply under an explicit `.dark` class (never applied); token-based overrides for the remaining Flux primitives (modal surface/backdrop, labels, focus rings).
  - **Logo/branding:** new mark (teal rounded tile with white shield + pulse line) and compact lockup (`Cert` semibold + `Watch` medium + "TLS certificate monitor" descriptor) in `components/app-logo.blade.php` and `components/app-logo-icon.blade.php`; regenerated `public/favicon.svg`, `public/favicon.ico` (16/32/48 px PNG entries) and `public/apple-touch-icon.png` (180 px opaque full-bleed tile).
  - **App shell:** rebuilt `layouts/app/sidebar.blade.php` on the CertWatch tokens (desktop sidebar with brand header, accent active state and user footer; mobile top bar + slide-over drawer; same `aria-controls="mobile-navigation"`, `aria-expanded`, `#mobile-navigation`, skip link and `data-test="logout-button"` hooks); `layouts/app.blade.php` no longer wraps pages in `flux:main`.
  - **Settings:** new settings header + tab navigation (Profile / Security / Appearance) in `partials/settings-heading.blade.php` and `pages/settings/layout.blade.php`; profile, security (password, 2FA card with status badge, recovery codes panel, passkeys list/empty state, passkey registration), appearance and delete-account card rebuilt with `x-ui.*`/CertWatch tokens. Livewire component classes, actions, validation and tests are unchanged. The Flux delete-account, passkey-delete and 2FA setup modals (QR code, manual key with copy button, OTP verification step) were restyled to match.
  - **Appearance:** replaced the non-functional Light/Dark/System radio group with an honest light-only theme card; `appearance.edit` route and verified middleware unchanged.
  - **Auth:** rebuilt `layouts/auth/simple.blade.php` (branded top bar + centered card on the warm canvas) and every auth page (login, register, forgot/reset password, verify email, confirm password, two-factor challenge) plus `passkey-verify` / `passkey-registration` and `auth-header` / `auth-session-status` on `x-ui.*` components; all input names, form actions, text and `data-test` hooks preserved.
  - **UI components:** refined `x-ui.button`, `x-ui.input` (adds optional password reveal control), `x-ui.card`, `x-ui.stat`, `x-ui.page-header`, `x-ui.empty-state`; added `key`, `sun`, `eye`, `eye-off`, `copy`, `finger-print`, `layers`, `external` icons to `x-ui.icon`.
  - **Cleanup:** removed unused starter-kit layout/partials (`layouts/app/header.blade.php`, `layouts/auth/card.blade.php`, `layouts/auth/split.blade.php`, `components/desktop-user-menu.blade.php`).
- **Verification:** `php artisan test` **264 passed / 0 failed / 0 skipped** (1137 assertions); `vendor/bin/pint --test` passed; `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` 0 errors; `npm.cmd run build` passed (`app-DA1haf1R.css` 433.80 kB / 44.03 kB gzip; `app-BvRk9kiK.js` 0.00 kB; `passkeys-CsxEE3hN.js` 12.07 kB / 3.90 kB gzip; no font assets).
  - One-off headless-Chromium checks against the local running stack with forced dark OS preference (`colorScheme: 'dark'`): `/login`, `/` welcome, `/register`, `/forgot-password`, `/reset-password`, `/email/verify` (after a real registration), `/two-factor-challenge` (code + recovery-code steps, completed via recovery code), `/dashboard`, `/endpoints`, `/endpoints/create`, `/endpoints/{id}` (real `example.com:443` check → Healthy), `/endpoints/{id}/edit`, `/alerts`, `/operations`, `/settings/profile` (+ delete-account modal), `/settings/security` (confirm-password gate, 2FA setup modal + verification step, enabled state with recovery codes), `/settings/appearance`; 1280×900 and 375×800 viewports; zero console/page errors.
  - Scheme probe confirmed computed heading/input/body colors in forced dark OS scheme now equal the light theme (`rgb(16, 24, 40)` on `rgb(246, 243, 236)` / white inputs); light scheme spot-checked on login and profile.
  - QA users `qa-ui@example.test` / `qa-verify@example.test` and their endpoint/check data were removed from the dev DB afterwards; only the real user remains.
- **Caveats:** the committed `docs/evidence/e2e/` screenshots and `results.json` predate this UI pass and were not regenerated; the browser checks above are one-off evidence, not CI. CertWatch remains intentionally light-only (no dark theme). Appearance route still exists only for the info page.
- **Next action:** optional — re-run `docs/evidence/e2e/journey.cjs` to refresh committed screenshots; otherwise no open work.

## 2026-12-27 — PRECISION OBSERVATORY dark-first redesign

- **Trigger:** requested full visual redesign of CertWatch as a refined, memorable security-operations console using the existing Laravel/Livewire/Blade/Tailwind/Flux stack, without changing routes, authorization, validation, backend behaviour or schema.
- **Decision:** superseded the light-only theme from the 2026-12-22 pass with a single, deliberately dark "Precision Observatory" theme. `<html class="dark">` is set by the two app layouts and the Tailwind `dark:` variant stays scoped to `.dark`, so operating-system colour preference neither flips nor breaks the interface. No theme switch is offered; the Appearance page now says so honestly.
- **Design system (`resources/css/app.css`):**
  - Replaced the warm-neutral tokens with dark tokens while keeping every semantic token name pages already use: deep ink canvas `#050c0f` with a 48 px measurement grid and one restrained radial mint glow, rail `#071115`, surface `#0b171c`, raised `#102228`, subtle `#0e1e24`, lines `#172c32` / `#29454c`, type `#e9f5f3` / `#b8cbc9` / `#7e9698`, electric-mint brand `#2dd4bf` / `#5eead4` / `#0a2b2a` / `#1c5551`, ok `#34d399`, warn `#fbbf24`, danger `#fb7185` / `#fecdd3` plus solid danger `#c81e4a` for destructive buttons.
  - Added `.cw-card`, `.cw-inset`, `.cw-glow-top`, `.cw-rail`, `.cw-input`, `.cw-label`, `.cw-hint`, `.cw-error`, `.cw-link`, `.cw-table-th`, `.cw-table-td`, `.cw-mono`, `.cw-eyebrow`, `.cw-kicker` component classes; grid background, selection colour, dark scrollbars, `color-scheme: dark`, `:focus-visible` mint outline, reduced-motion rule preserved.
  - Flux free primitives still in use follow the palette via overrides: modal dialog/backdrop, modal headings, field labels, focus rings, OTP inputs (monospace), square buttons, accent variables.
- **Shell and branding:**
  - `layouts/app/sidebar.blade.php`: observatory rail with grouped navigation (Monitor: Dashboard, Endpoints, Alerts; System: Operations), glowing active marker + `aria-current="page"`, persistent UTC clock (Alpine), account footer, mobile top bar + slide-over drawer, footer disclaimer with "Precision Observatory" mark. Preserved skip link, `#main-content`, `aria-controls="mobile-navigation"`, `aria-expanded`, `#mobile-navigation`, `data-test="logout-button"`, routes and logout form.
  - `layouts/auth/simple.blade.php`: branded dark top bar + framed card with "Account access" eyebrow; all auth pages inherit the tokens unchanged.
  - `partials/head.blade.php`: `color-scheme: dark`, `theme-color: #050c0f`.
  - `components/app-logo-icon.blade.php`, `components/app-logo.blade.php`: white shield + pulse on a teal tile with restrained teal glow; lockup "Cert Watch / TLS certificate monitor".
- **Shared UI primitives:** refreshed `x-ui.button` (mint primary, raised secondary, ghost, solid danger, danger-ghost; sm/md), `x-ui.card` (`cw-card`), `x-ui.stat` (tone-coloured value + icon chip + top accent, optional link hover), `x-ui.status-badge` and `x-ui.delivery-badge` (dot + text, semantic tones, separate Stale and "Unknown (resolved)" badges), `x-ui.alert`, `x-ui.empty-state` (glow top), `x-ui.page-header`, `x-ui.pagination`, `x-ui.time` (monospace tabular), `x-ui.checkbox` (mint accent). Added a `moon` icon to `x-ui.icon` for the dark appearance page/tab.
- **Pages:**
  - Tokens carried the dashboard, endpoints list, endpoint detail, create/edit forms, alerts/delivery history, operations, auth and settings screens onto the new palette without markup rewrites of their logic; reviewed every screen visually and fixed the one layout defect found (see below).
  - Dashboard: "Open incidents" rows now stack the status badge under the endpoint below `sm` and both two-column sections use `min-w-0`, eliminating a 25 px horizontal overflow at 320 px.
  - Settings: `pages/settings/appearance.blade.php` rewritten to describe the actual single dark "Precision Observatory" theme with core-palette swatches and an honest note that OS colour settings are ignored and no separate light theme exists yet; settings tab icon changed `sun` → `moon`.
  - No change to Livewire classes, routes, middleware, authorization, validation rules, form field names, database schema, backend services or email templates.
- **Verification (after final code change; 2026-12-27, Windows, PHP 8.5.13, `XDEBUG_MODE=off`):**
  - `npm.cmd run build` → succeeded in 649 ms; `app-my6bm7NX.css` 444.35 kB (gzip 45.61 kB), `app-BvRk9kiK.js` 0.00 kB, `passkeys-CsxEE3hN.js` 12.07 kB (gzip 3.90 kB).
  - `php artisan test` → **264 passed, 0 failed, 0 skipped** (1137 assertions, 37.1 s) against PostgreSQL + Memurai + Mailpit.
  - `vendor/bin/pint --test` → passed. `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` → 0 errors.
  - One-off Playwright 1.66.1 headless Chromium checks against the local stack (`artisan serve` at `http://127.0.0.1:8000` + PostgreSQL 5433 + Memurai 6380 + Mailpit 1025/8025):
    - Fixtures: `qa.obs@example.test` with 11 endpoints (healthy fresh, healthy-stale, expiring soon, expired + open incident, verification failed + open incident, not yet valid, DNS check failed + open incident, pending first check, paused + stale, extra healthy) and 5 deliveries (sent, failed, unresolved unknown, resolved unknown, older sent); `qa.empty@example.test` with no endpoints or deliveries.
    - Full screenshot sweep under `colorScheme: 'dark'` (44 full-page screenshots): 1280 px for dashboard, endpoints (+ no-results and attention filters), two endpoint details (failed check and expired), create, edit, alerts (+ unknown-unresolved filter), operations, settings profile/security/appearance, welcome, and logged-out login/register/forgot-password; 768/375/320 px for dashboard, endpoints, endpoint detail, create, alerts, operations, security; 375 px nav drawer open; logged-out auth at 375 px. Result: 0 console/page errors, 0 HTTP 5xx, 0 horizontal overflow in that sweep.
    - Interaction run under `colorScheme: 'light'` (proving OS scheme has no effect): skip link receives focus on first Tab at 1280 (visible, top 16 px); 2FA setup modal opens as a 448×589 dialog and closes on Escape; delete-account modal opens and closes on Escape; empty and malformed-hostname submissions on `/endpoints/create` set `aria-invalid="true"` and show `Enter a hostname to monitor.` / `Enter a bare hostname only — no scheme, port, path, credentials or wildcard.`; mobile drawer at 375 and 320 toggles `aria-expanded` false→true→false and hides on Escape; 0 errors.
    - 320 px sweep across 17 URLs (qa.obs: dashboard, endpoints, two details, create, edit, alerts, alerts filter, operations, three settings tabs, welcome; logged out: welcome, login, register, forgot-password): 0 pages with horizontal overflow.
    - WCAG contrast computed from token hex values for 17 foreground/background pairs: all ≥ 5.23:1; lowest was `ink-muted` on `raised` (5.23), body `ink` on surface 16.31, primary button text 11.45, healthy 8.01 on soft / 9.47 on surface, warning 9.60 on soft, danger 6.76 on surface, danger-strong 12.48 on soft, white on solid danger 5.61.
  - Cleanup: both QA users deleted (cascade removed 11 endpoints and their runs/results/deliveries/incident/threshold rows); temp Playwright workspace removed. Dev DB now holds only the pre-existing account (id 1), 0 endpoints/check runs/results/deliveries/incident state/threshold state and its 1 alert preference row.
- **Caveats / not verified this pass:** committed `docs/evidence/e2e/` screenshots and `results.json` still predate the redesign (journey not re-run); no real external TLS check (`example.com:443`) or Mailpit delivery was exercised; check-now queued feedback, pause/enable, alert preference save, unknown-delivery resolve/retry, endpoint deletion, 2FA enrollment completion, passkey registration/removal, populated recovery codes and populated passkey rows were not re-exercised; email template was not restyled; no screen-reader/axe scan, forced-colors, print or non-Chromium browser checks; Livewire validation errors are linked with `aria-invalid`/`aria-describedby` but focus is not automatically moved to the first invalid field; 404/403/500 pages and toast styling were not visually inspected. Docker Compose and GitHub Actions remain unrun as before.
- **Next action:** re-run `docs/evidence/e2e/journey.cjs` to refresh committed screenshots and results against this theme; optionally add focus-to-first-invalid-field behaviour and an axe-core pass.

### 2026-12-27 follow-up — brand logo mark removed

- Removed the shield/pulse logo mark from `components/app-logo.blade.php` (wordmark "CertWatch" + "TLS certificate monitor" descriptor kept) and deleted the now-unused `components/app-logo-icon.blade.php`. Applies to the desktop sidebar, mobile top bar/drawer, auth layout/card header and welcome header; favicons are unchanged.
- Verified: `npm.cmd run build` passed (`app-Boi2-XeP.css` 443.42 kB / 45.49 kB gzip); `php artisan test` 264 passed / 0 failed / 0 skipped (1137 assertions); headless Chromium check confirmed no `<svg>` in the brand link on welcome, login and sidebar, zero console/page errors; QA account `qa.logo@example.test` removed afterwards.

## 2026-12-27 — repository publication preparation

- **Audit before publishing:** scanned the tracked tree (270 files) and all reachable history blobs (5 commits) for private keys, tokens, cloud/SMTP credentials and `.env` content — none found. `.env` is untracked and ignored, its `APP_KEY` does not appear in the tree or history, and `.env.example` contains placeholders only. The local Windows username was removed from `docs/IMPLEMENTATION_LOG.md`, `docs/LIMITATIONS.md` and `docs/PROJECT_PROGRESS.md` (placeholder `C:\Users\<user>\Projects`); the old local history (kept only on the local `pre-publish-history` branch) still contains it, while the published history starts from a fresh single initial commit.
- **Dependency advisories:** `composer audit` reported advisories published 2026-12-23/26 for `nesbot/carbon` < 3.17.0 and `spomky-labs/pki-framework` >= 1.6.2,< 1.6.5. Updated only those two locked packages (`composer update nesbot/carbon spomky-labs/pki-framework --with-dependencies` → 3.17.0 and 1.7.0; `composer.lock` changed, `composer.json` unchanged); `composer audit` now reports no advisories.
- **README / licence:** refreshed `README.md` status date, verification table (current build size, lockfile refresh note, date and UI caveat for the 2026-12-22 browser journey) and wording fixes; added `LICENSE` (MIT). Noted in `docs/evidence/e2e/README.md` that its screenshots predate the redesign.
- **Verification after these changes:** `php artisan test` 264 passed / 0 failed / 0 skipped (1137 assertions); `vendor/bin/pint --test` passed; `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` 0 errors; `composer validate --strict --no-check-publish` valid; `composer audit` no advisories; `npm audit --omit=dev` 0 vulnerabilities; `npm run build` passed (`app-Boi2-XeP.css` 443.42 kB / 45.49 kB gzip).
- **Publication history:** the published history starts from a fresh single initial commit authored as `Hamza Meziani <254937504+hamzameziani@users.noreply.github.com>`; the pre-publication history is preserved only on the local `pre-publish-history` branch (not pushed) and still contains the local Windows username in old doc revisions (no credentials or secrets). Docker Compose and GitHub Actions were not run locally.

## 2026-12-27 — private GitHub repository and first CI run

- **Created privately:** `hamzameziani/certwatch` (private) with description "Self-hosted TLS certificate expiry and validity monitoring built with Laravel, Livewire and Fortify." and 11 topics; pushed the single root commit (271 files) from the orphan history; `origin` now points at the new repository and the starter-kit remote was renamed `upstream` (never pushed to). Anonymous `github.com`, `api.github.com` and `raw.githubusercontent.com` requests returned 404 while private. GitHub reported the commit author as `Hamza Meziani` / `254937504+hamzameziani@users.noreply.github.com` (unverified signature).
- **CI failure and fix:** the first Actions run (push, `git push`-triggered) failed in 11 s in the "Set up job" phase because `.github/workflows/tests.yml` pinned a mistyped `actions/setup-node` SHA (`949feb2413d6458794d6491c4babbbce0c15c1`) that does not exist; the correct v7.1.0 commit is `949feb2413d6458794dcd2491c4babbbce0c15c1`. Fixed the one character, amended the root commit (same author/committer) and force-pushed with lease.
- **CI result:** run `52175016101` passed on both matrix legs — PHP 8.4 (1m10s) and PHP 8.5 (1m18s) — including PostgreSQL 16 + Redis 7 services, Composer validation/audit, npm audit, Pint, PHPStan, `php artisan test` and the front-end build. `README.md`, `docs/PROJECT_PROGRESS.md`, `docs/LIMITATIONS.md` and this log were updated to record the result.
- **Dependabot:** opened PR #1 (`shivammathur/setup-php` 2.40.0 → 2.41.0) automatically after the first push and auto-closed it seconds later, before the SHA fix was force-pushed; the only `pull_request` workflow run failed against the pre-fix workflow, so a passing pull_request-triggered run has not yet been observed. No action was taken on the PR.
- **Still unexecuted:** Docker Compose stack; browser journey not re-run since the 2026-12-27 redesign.

## 2026-12-28 — rafraîchissement du verrou et préparation du rendu

- **Avis de sécurité et mise à jour ciblée** : `composer audit` a signalé 3 avis publiés les 27–28 décembre (`egulias/email-validator` ≤ 4.0.5, `league/commonmark` < 2.12.0). `composer update league/commonmark egulias/email-validator --with-dependencies` a mis à jour `league/commonmark` 2.11.1 → 2.12.0, `egulias/email-validator` 4.0.5 → 4.0.7 et `nette/utils` v4.1.6 → v4.1.7 (verrou uniquement, `composer.json` inchangé). `composer audit` est propre.
- **Vérifications** : `php artisan test` 264 réussis / 0 échec / 0 ignoré (1 137 assertions) ; `pint --test` réussi ; `phpstan` 0 erreur ; `composer validate --strict --no-check-publish` valide ; `npm audit --omit=dev` 0 vulnérabilité ; `npm run build` réussi (`app-Boi2-XeP.css` 443,42 kB / 45,49 kB gzip, `app-BvRk9kiK.js`, `passkeys-CsxEE3hN.js` 12,07 kB / 3,90 kB gzip).
- **Captures réelles du 27 décembre 2026 (hors dépôt)** : 11 captures Chromium headless sur la pile locale en thème sombre, avec le compte QA local `qa.owner@example.test` et trois endpoints réellement contrôlés : `example.com:443` (Expiring soon, valide jusqu'au 2027-02-22, livraison de seuil 60 j `sent` via Mailpit), `www.apple.com:443` (Healthy, valide jusqu'au 2027-05-13), `github.com:443` (Check failed / `unsafe_destination` : adresse NAT64 renvoyée par le DNS local, refusée par la politique SSRF ; incident ouvert, livraison `sent`). 0 erreur console/page. Les données QA restent en base locale pour la démonstration vidéo et ne sont pas commitées.
- **Rendu** : rapport PDF (15 pages, HTML/CSS imprimé via Chromium headless), script vidéo chronométré et checklist finale produits dans le dossier de rendu local hors dépôt. Page de garde : Hamza Meziani, 27 décembre 2026, `[Établissement]`, `[Module]`, `[Enseignant]` laissés en espaces réservés à la demande de l'utilisateur. La vidéo n'a pas été enregistrée (pas d'accès écran/micro côté agent) ; le script fournit les étapes.
- **CI** : le run `52332718557` déclenché par le push de `a41f516` est vert sur les deux jambes — PHP 8.4 (1 min 03 s) et PHP 8.5 (4 min 32 s) — incluant PostgreSQL 16 + Redis 7, `composer validate`, `composer audit`, `npm audit`, Pint, PHPStan, `php artisan test` et le build des assets. `README.md`, `docs/PROJECT_PROGRESS.md` et ce journal sont mis à jour dans le commit de documentation qui suit.
