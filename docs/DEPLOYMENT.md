# CertWatch Deployment Guide

This guide covers running CertWatch in production and the authored local Docker Compose stack.
Everything was written against the actual files in this repository. Commands marked **verified** were
executed on the build machine (Windows 10/11, PHP 8.5.13, PostgreSQL 16.16, Memurai 4.1.2, Mailpit
1.35.1); commands marked **not executed** were authored but could not be run there (no Docker).
The GitHub Actions workflow was later executed on GitHub and passed on PHP 8.4 and 8.5
(2026-12-27). See [LIMITATIONS.md](LIMITATIONS.md) for the full honesty ledger.

## 1. What runs

CertWatch needs four cooperating pieces:

| Process | Command | Role |
|---|---|---|
| Web | `php artisan serve --host=127.0.0.1 --port=8000` (dev) or PHP-FPM + nginx/Apache (production) | UI, auth, Livewire actions |
| Queue worker | `php artisan queue:work redis --queue=certwatch-queue --sleep=1 --timeout=60 --tries=3 --max-time=3600` | Runs TLS checks and sends alert e-mails |
| Scheduler | cron: `* * * * * cd /path/to/certwatch && php artisan schedule:run >> /dev/null 2>&1` (or `php artisan schedule:work` for a long-running process) | Every minute `certwatch:schedule`; daily 03:15 UTC `certwatch:prune` |
| PostgreSQL 16+ and Redis 7+ | — | Durable state and locks / queue / cache / rate limits |
| SMTP server | — | Real delivery of verification and alert e-mails |

The application **cannot verify that cron or a queue worker is running**. `/operations` and
`certwatch:diagnostics` show a scheduler heartbeat (`certwatch:scheduler:last_tick` in the shared
cache) and queue/run/delivery state, but you must monitor the processes themselves (systemd,
supervisord, container restart policy, or an external heartbeat). See [RUNBOOK.md](RUNBOOK.md).

## 2. Requirements

- **PHP ≥ 8.3** (built and tested on 8.5.13) with `openssl`, `pdo_pgsql`, `pgsql`, `intl`, `mbstring`,
  `xml`, `ctype`, `fileinfo`, `tokenizer`, `curl`, `zip`, `sodium`. **Linux only:** `pcntl` is
  required for queue worker `--timeout` enforcement and graceful `queue:restart`; the Docker image
  installs it.
- **Composer 2** and **Node.js 22+ / npm** on the build host (assets are pre-built in Docker).
- **PostgreSQL 16+** (14 migrations; UTC session timezone is set in `config/database.php`).
- **Redis 7+** or compatible (Memurai 4.1.2 / Redis API 7.2.5 was used locally). CertWatch uses
  `predis/predis`, so the `phpredis` extension is not required. Redis must not be publicly reachable.
- **SMTP server** for production alerts. Mailpit is for local capture only.
- **Outbound network**: DNS (UDP/TCP 53 to your resolver) and TCP to the configured
  `CERTWATCH_ALLOWED_PORTS` on **public** addresses only. No inbound ports other than your web
  server / reverse proxy.

## 3. Environment configuration

Start from `.env.example` (no secrets) and set real values in `.env`. The full variable reference is
in [CONFIGURATION.md](CONFIGURATION.md). Minimum production changes from `.env.example`:

| Variable | Production value |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` (`.env.example` ships `true` for local development) |
| `APP_KEY` | generate once with `php artisan key:generate`; never commit it |
| `APP_URL` | your public HTTPS URL, e.g. `https://certwatch.example.com` |
| `APP_TIMEZONE` | `UTC` (hard-coded in `config/app.php`, validated at boot) |
| `LOG_LEVEL` | `info` or `warning` (not `debug`) |
| `DB_CONNECTION` / `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | `pgsql` and a dedicated least-privilege role with a strong password |
| `REDIS_PASSWORD` | set if Redis is not isolated to loopback/private network |
| `MAIL_MAILER` / `MAIL_SCHEME` / `MAIL_HOST` / `MAIL_PORT` / credentials | your real SMTP relay; `smtps` on 465 or `smtp` on 587 with STARTTLS |
| `MAIL_FROM_ADDRESS` | a sender domain your SMTP relay is allowed to send for |
| `SESSION_SECURE_COOKIE` | `true` when served over HTTPS |
| `CERTWATCH_CA_BUNDLE` | optional absolute path to a PEM bundle when you need a custom trust store |

Keep `CERTWATCH_VERIFY_PEER=true`; `false` is rejected at boot when `APP_ENV=production`.

## 4. Production installation (without Docker) — Linux

The following was exercised on Windows with `artisan serve`; on Linux substitute your web server.
The Artisan commands themselves are identical and were all run on the build machine.

```bash
# 1. Code and PHP dependencies
git clone <your-repo> /var/www/certwatch && cd /var/www/certwatch
composer install --no-dev --optimize-autoloader --no-interaction

# 2. Environment and key
cp .env.example .env
php artisan key:generate --force
$EDITOR .env                                  # apply the production values from section 3

# 3. Front-end assets (build on the host or CI and copy public/build)
npm ci
npm run build

# 4. Database and caches
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

# 5. Verify configuration and connectivity
php artisan certwatch:diagnostics             # exit 0 = healthy
```

File permissions: the web server / worker user needs write access to `storage/` and `bootstrap/cache/`
only. `.env` should be readable by the service user and not world-readable (`chmod 640`).

### Creating the first account and verifying it

CertWatch has no seeded admin. Register the first user through the UI at `/register`. With production
SMTP the verification e-mail arrives in that mailbox; click the link. An account cannot reach
`/dashboard`, `/endpoints`, `/alerts` or `/operations` until its e-mail address is verified.

For local development, mail goes to Mailpit (`http://127.0.0.1:8025`) instead of a real inbox; open the
captured message and click the verification link (this exact flow was verified in the browser
journey, see [evidence/e2e/README.md](evidence/e2e/README.md)).

### Process supervision

Run the web server under PHP-FPM + nginx/Apache (or `artisan serve` only for development) and keep the
worker alive with systemd or supervisord. Example systemd units:

```ini
# /etc/systemd/system/certwatch-worker.service
[Unit]
Description=CertWatch queue worker
After=network.target postgresql.service redis.service

[Service]
User=www-data
WorkingDirectory=/var/www/certwatch
ExecStart=/usr/bin/php artisan queue:work redis --queue=certwatch-queue --sleep=1 --timeout=60 --tries=3 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

Scheduler — either cron (one line, simplest) or a long-running `schedule:work` service:

```cron
* * * * * cd /var/www/certwatch && php artisan schedule:run >> /dev/null 2>&1
```

`certwatch:schedule` is safe to overlap: PostgreSQL row locks and a partial unique index guarantee at
most one active (`queued`/`running`) run per endpoint, and the scheduled jobs use
`withoutOverlapping(5)` + `onOneServer()` against the shared cache.

After deploying new code always run:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart          # lets workers finish the current job and exit
```

## 5. Trusted CA configuration

By default the verification handshake uses PHP/OpenSSL's system trust store. To pin a custom bundle
(for example a corporate or distribution CA bundle):

```dotenv
CERTWATCH_CA_BUNDLE=/etc/ssl/certs/ca-certificates.pem
```

The path must be absolute and readable or the application refuses to boot (clear error from
`ConfigValidator`). The bundle is used only for the **verified** handshake; the unverified
observation handshake still captures the served leaf so expired/untrusted certificates can be
described honestly. Observation never produces a "Healthy" status on its own.

## 6. Mail

- **Production:** any SMTP server. `MAIL_SCHEME=smtps` for implicit TLS (usually port 465),
  `MAIL_SCHEME=smtp` for STARTTLS submission (usually 587), or `null` for plain SMTP on a trusted
  private relay. `MAIL_FROM_ADDRESS` must be a domain the relay accepts.
- **Local development only:** Mailpit captures everything on `127.0.0.1:1025`, UI/API at
  `http://127.0.0.1:8025`. It is **not** a production mail path.
- **What "Sent to transport" means:** the SMTP server accepted the message. CertWatch does not and
  cannot confirm inbox delivery. Ambiguous SMTP failures are marked `unknown` and are never retried
  automatically; resolve them manually on `/alerts` after checking the mail server logs (duplicate
  warning applies).

## 7. Backups and restore

What to back up:

1. **PostgreSQL database** — all accounts, endpoints, check history, alert preferences, deliveries,
   incident state and threshold state.
2. **`.env` / `APP_KEY`** — store securely outside the repository. Losing `APP_KEY` invalidates
   encrypted cookies/sessions; the database itself is not encrypted with it.
3. **Redis** — not a source of truth. Queue jobs are re-created by the scheduler sweep, and cache
   (including rate-limit counters and the heartbeat) can be rebuilt. `appendonly yes` is enabled in
   the Compose stack, but do not rely on Redis for durable state.

```bash
# Backup (run from cron; replace role/db/host)
pg_dump --format=custom --no-owner -h 127.0.0.1 -p 5432 -U certwatch certwatch \
  > /var/backups/certwatch-$(date -u +%Y%m%dT%H%M%SZ).dump

# Restore into an empty database
pg_restore --clean --if-exists --no-owner -h 127.0.0.1 -p 5432 -U certwatch -d certwatch backup.dump
php artisan migrate --force
php artisan certwatch:diagnostics
```

Run a restore drill at least once. Deleting an endpoint cascades its runs, results, threshold state and
deliveries, so a backup is the only way to recover deleted history. Old history is pruned by
`certwatch:prune` (90 days checks, 180 days alerts); see [RUNBOOK.md](RUNBOOK.md) for retention rules.

## 8. Retention

`certwatch:prune` is scheduled daily at 03:15 (application time, UTC) with `withoutOverlapping(60)`.
It processes in chunks of 500 rows and always preserves:

- the latest `check_result` of every endpoint,
- active (`queued`/`running`) check runs,
- incident state (never pruned),
- `pending`, `sending` and unresolved `unknown` alert deliveries,
- everything still inside the retention window (default check 90 days, alert 180 days).

Test a change first with `php artisan certwatch:prune --dry-run`.

## 9. Network and egress restrictions

- CertWatch resolves the hostname at check time and **rejects the whole answer set** if any address
  is non-public (private, loopback, link-local, CGNAT, multicast, documentation, reserved, IPv4-mapped
  IPv6 and transition addresses are normalised and classified). It pins the approved numeric IP for
  the connection while keeping the original hostname for SNI and verification.
- There are **no proxies and no redirects**. If your network requires an outbound HTTP proxy, CertWatch
  will not use it; allow direct egress from the worker host to the internet on
  `CERTWATCH_ALLOWED_PORTS` (default 443 and 8443) and to your DNS resolver.
- Restrict egress to those ports and to public address space if your firewall supports it. Blocking
  the worker host from reaching internal ranges is defense in depth, not a substitute for the
  in-application address classifier.
- Inbound: expose only the web port through your reverse proxy; PostgreSQL and Redis should bind to
  loopback or a private network. The Compose stack publishes every port on `127.0.0.1` only.

## 10. TLS observation limitations

- CertWatch checks the certificate **actually presented to this worker** at check time on the pinned
  IP. CDN/geo-DNS answers may differ from what other regions or clients see.
- It performs two handshakes to the same pinned IP: an unverified observation handshake (to describe
  expired/untrusted leaves accurately) and a trusted verification handshake against the CA store for
  the original hostname. If the leaf fingerprints differ between the two, the status is **Check
  failed**, never healthy.
- Only the leaf is evaluated (subject, issuer, SAN, validity window, SHA-256 fingerprint). Chain
  details are not stored or displayed.
- **No revocation checking** (OCSP/CRL) is performed.
- Only direct TLS ports are supported. STARTTLS upgrade protocols (SMTP 25/587, IMAP, etc.), redirects
  and client-certificate endpoints are not monitored.
- Check outcomes are recorded with UTC timestamps; all UI times are UTC.

## 11. Reverse proxy and HTTPS

Terminate TLS at your reverse proxy and forward to PHP-FPM or `artisan serve` over loopback. Set
`APP_URL` to the public HTTPS URL so verification and alert e-mail links are correct, and set
`SESSION_SECURE_COOKIE=true`. Trust the proxy's forwarded headers according to Laravel's standard
trusted-proxy configuration if you use one. Keep session defaults (`http_only=true`, `same_site=lax`,
driver `database`); `SESSION_ENCRYPT=true` is optional cookie-payload encryption. CSRF protection is
provided by Laravel's `web` middleware group (`PreventRequestForgery`).

`/up` is a process-only health endpoint: it returns HTTP 200 when the application boots. It does not
check PostgreSQL, Redis, cron or workers. Use `php artisan certwatch:diagnostics` or the
`/operations` page for a real snapshot.

## 12. Upgrades and vulnerability checks

1. Back up the database.
2. Deploy code, run `composer install --no-dev --optimize-autoloader`, `npm ci && npm run build`.
3. Run `php artisan migrate --force`, rebuild caches, `php artisan queue:restart`.
4. Run the checks below.

```bash
composer validate --strict --no-check-publish     # verified: valid
composer audit                                    # verified: no advisories (at build time)
npm audit --omit=dev                              # verified: 0 vulnerabilities (at build time)
vendor/bin/pint --test                            # verified: passed
vendor/bin/phpstan analyse --memory-limit=1G      # verified: 0 errors
php artisan test                                  # verified: 264 passed on PG 16 + Redis
```

Re-run them after every dependency update; advisories change over time.

## 13. Local Docker Compose stack — authored, **not executed**

`compose.yaml` + `docker/Dockerfile` + `docker/entrypoint.sh` +
`docker/postgres/init/01-test-database.sql` define a parity stack with services `app`, `worker`,
`scheduler`, `postgres` (`postgres:16-alpine`, host `127.0.0.1:5433`), `redis` (`redis:7-alpine`, host
`127.0.0.1:6380`) and `mailpit` (host `127.0.0.1:1025` / `8025`). All host ports bind to loopback.
The Dockerfile builds assets in a Node 24 stage, installs PHP 8.5 with `pdo_pgsql`, `intl`, `pcntl`,
`bcmath`, `zip`, `opcache`, runs as `www-data`, and starts through `docker/entrypoint.sh` (waits up to
60 s for PostgreSQL, runs `migrate --force` unless `CERTWATCH_SKIP_MIGRATE=1`).

**Docker was not available on the build machine, so none of the commands below have been executed.
Treat the stack as a reviewed starting point and verify it on a Docker host before relying on it.**

```bash
cp .env.example .env
# APP_KEY must exist before first start (generate on any machine with PHP):
php -r "echo 'base64:'.base64_encode(random_bytes(32)), PHP_EOL;"
# paste into APP_KEY= in .env
# optional: set DB_PASSWORD in .env; compose falls back to the local-only default
#           certwatch-local-only for both postgres and the app containers
docker compose up --build -d
docker compose ps
docker compose logs -f app worker scheduler
```

Notes and caveats:

- `.env.example` targets `127.0.0.1:5433` / `127.0.0.1:6380` / `127.0.0.1:1025`, and compose also
  overrides `DB_HOST=postgres`, `REDIS_HOST=redis`, `MAIL_HOST=mailpit` inside the containers.
- `DB_PASSWORD` defaults to `certwatch-local-only` inside compose when `.env` leaves it empty. This
  is a **local development default only** — never reuse it on an internet-facing deployment.
- The `app` container runs `php artisan serve` on `0.0.0.0:8000` (published to host loopback only).
  For production put nginx + PHP-FPM in front instead.
- Mailpit is local capture only, not production SMTP.

## 14. Deployment checklist

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, strong unique `APP_KEY`, `APP_URL` = public HTTPS URL
- [ ] `LOG_LEVEL=info` (or stricter); logs are written to `storage/logs` and contain no secrets
- [ ] PostgreSQL 16+ reachable with a dedicated role + strong password; `DB_CONNECTION=pgsql`
- [ ] Redis reachable only from app/worker/scheduler; password set if not on loopback/private network
- [ ] Real SMTP relay configured and a test alert e-mail received (remember "Sent to transport" is
      the honest maximum the app can claim)
- [ ] `MAIL_FROM_ADDRESS` uses a domain your relay is allowed to send for
- [ ] `CERTWATCH_CA_BUNDLE` set if you use a custom trust store; `CERTWATCH_VERIFY_PEER=true`
- [ ] `php artisan migrate --force` completed; `config:cache`, `route:cache`, `view:cache` built
- [ ] `npm run build` assets present in `public/build`
- [ ] `php artisan certwatch:diagnostics` exits `0` ("No items currently need attention")
- [ ] Cron `php artisan schedule:run` every minute installed and verified after 2 minutes
      (`certwatch:scheduler:last_tick` appears; `/operations` shows it)
- [ ] Queue worker supervised (`queue:work redis --queue=certwatch-queue --sleep=1 --timeout=60
      --tries=3 --max-time=3600`); a test check completes end to end
- [ ] Reverse proxy / HTTPS configured; `SESSION_SECURE_COOKIE=true`
- [ ] `/up` returns 200 and is monitored; cron/worker liveness is monitored externally
- [ ] Backups of PostgreSQL (and `.env`/`APP_KEY` stored separately) scheduled and a restore drill done
- [ ] Firewall/egress restricted to DNS and `CERTWATCH_ALLOWED_PORTS` to public addresses
- [ ] Retention command tested with `--dry-run`; retention values reviewed
- [ ] `composer audit`, `npm audit --omit=dev`, `pint --test`, `phpstan`, `php artisan test` clean for
      the deployed commit
- [ ] No secrets in git (`git status`, `.env` ignored)

## 15. Troubleshooting

| Symptom | Likely cause | Action |
|---|---|---|
| Boot fails with `InvalidConfigurationException` | Invalid critical config (timezone, DB driver, timeouts, thresholds, TLS) | Read the listed problems, fix `.env`/config, run `php artisan config:clear`, then `php artisan certwatch:diagnostics` |
| `certwatch:diagnostics` exits `1` | Configuration invalid | Fix all errors listed under "Configuration" |
| `certwatch:diagnostics` exits `2` | Valid config but items need attention (stuck runs, overdue endpoints, unresolved unknown deliveries, failed jobs, Redis down) | Follow the listed items and [RUNBOOK.md](RUNBOOK.md) |
| Endpoints stay "Pending first check" | Cron / scheduler not running, or queue worker not running | Check `certwatch:scheduler:last_tick`, `php artisan queue:work ...`, Redis queue depth |
| Checks stay "running" / "Stuck running (past lease)" | Worker crashed or was killed mid-check | Scheduler recovery requeues stale claims up to `CERTWATCH_MAX_CHECK_ATTEMPTS`, then records an internal-failure result; see RUNBOOK |
| Redis errors / cache/queue failures | Redis down or wrong port/password | Fix Redis; `onOneServer` locks, rate limiter and heartbeat need the shared cache |
| Verification/alert e-mails not arriving | SMTP misconfigured or rejected; delivery `failed`/`unknown` | Check `/alerts` delivery history and SMTP server logs; resolve `unknown` manually |
| Status "Check failed" for a reachable site | DNS returned a non-public address, TLS handshake failed/timed out, or observed vs verified fingerprints differed | Inspect the safe error category in check history; review egress/DNS |
| "Stale result" shown | No fresh completed check within `max(2 × interval, 2 h)` | Treat as an operational alert: find why checks are not completing |
| Login redirect loop / session lost | `APP_KEY` changed, `APP_URL` wrong, session cookie `secure` mismatch | Fix `APP_URL`/`SESSION_SECURE_COOKIE`; keep `APP_KEY` stable |
| 419 on forms | Stale session/CSRF token | Reload the page; check session storage table and cookie settings |
| Assets 404 / unstyled UI | `public/build` missing | Run `npm ci && npm run build` |
| `Cannot find a certificate` / CA errors | Missing CA bundle or expired system store | Set `CERTWATCH_CA_BUNDLE` to a readable PEM bundle |
