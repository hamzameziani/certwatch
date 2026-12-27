# CertWatch Runbook

How to operate, monitor and recover a CertWatch instance. All times are UTC. Commands assume the
application directory (`/var/www/certwatch` in examples) and the same PHP user as the web server /
worker (`www-data` on Debian-like systems; adjust as needed).

## 1. Daily / routine checks

1. **Diagnostics snapshot** — exit code tells you the state at a glance:

   ```bash
   php artisan certwatch:diagnostics          # human-readable
   php artisan certwatch:diagnostics --json   # machine-readable for monitoring scrapes
   ```

   | Exit code | Meaning |
   |---|---|
   | `0` | Configuration valid and the snapshot lists no items needing attention |
   | `1` | Configuration invalid (details under "Configuration") |
   | `2` | Configuration valid, but the snapshot lists items needing attention |

2. **Operations page** (`/operations`, signed-in verified user): shows the same snapshot as the CLI
   plus per-account counts for the signed-in user only (own endpoints, own deliveries, own runs).
   Global sections (Redis, failed jobs, queue depth, scheduler heartbeat, runtime/config) contain no
   other user's endpoint or delivery details.

3. **Process liveness** — the app cannot prove cron or the worker are running. Monitor:
   - web `/up` returning HTTP 200 (process boot only, no DB/Redis check),
   - the scheduler heartbeat: `certwatch:scheduler:last_tick` in the shared cache, shown as "Last
     scheduler tick seen in shared cache" on `/operations` and in diagnostics. It should be at most a
     few minutes old. Missing or old ⇒ cron / `schedule:run` is not running or the cache is failing,
   - the queue worker via your supervisor (systemd `Restart=always`, `supervisorctl status`, container
     restart policy) and optionally the queue depth + failed-jobs counters in diagnostics.

## 2. What the diagnostics counters mean

| Section | Counter | Healthy | Investigate when |
|---|---|---|---|
| Checks | Queued runs | Drains within a minute or two | Grows / stays non-zero: worker down or queue stuck |
| Checks | Running runs | Short-lived only | Present past `CERTWATCH_CHECK_LEASE_SECONDS` (120 s) |
| Checks | Stuck running (past lease) | `0` | `> 0`: worker crashed mid-check; `certwatch:schedule` recovers it |
| Checks | Queued beyond dispatch grace | `0` | `> 0`: run queued > 120 s without a job; scheduler re-dispatches |
| Checks | Abandoned/failed runs (24h) | Occasional | A spike means endpoints were deleted mid-check or jobs kept failing |
| Endpoints | Stale results | `0` | `> 0`: no fresh completed check within `max(2 × interval, 2 h)` — check scheduler/worker/DNS egress |
| Endpoints | Overdue for a check | `0` | `> 0`: `next_check_at` is in the past and no run is active — scheduler not keeping up; increase `CERTWATCH_SCHEDULER_BATCH` or add workers |
| Endpoints | Currently in a problem state | `0` or expected | Expired / not yet valid / invalid / check failed endpoints; see incidents |
| Deliveries | Queued / Sending | Short-lived | Sending older than `alerts.stale_sending_seconds` (300 s) is swept to `unknown` |
| Deliveries | Unknown, unresolved | `0` | Needs a human decision (section 5) |
| Deliveries | Stale sending | `0` | Will be marked `unknown` by the next scheduler tick |
| Queue | Redis | `OK — Redis responded to PING.` | `PROBLEM` ⇒ fix Redis before anything else |
| Queue | Failed jobs | `0` | Inspect with `php artisan queue:failed`, then retry or forget (section 6) |
| Scheduler | Last tick seen in shared cache | Recent (≤ 1–2 min) | Stale or `none recorded`: cron or `schedule:run` is not running, or worker/scheduler sees a different cache |

## 3. Scheduler and queue worker failures

**Symptom:** endpoints remain "Pending first check" or the scheduler heartbeat stops updating.

1. Confirm the cron entry exists and runs as the correct user with the correct working directory:
   `* * * * * cd /var/www/certwatch && php artisan schedule:run >> /dev/null 2>&1`
2. Run the scheduled work manually once and read the summary table:
   `php artisan certwatch:schedule` — it prints `reserved`, `runs_requeued`, `runs_failed`,
   `runs_redispatched`, `alerts_marked_unknown`, `alerts_redispatched`.
3. Check `storage/logs/laravel-*.log` for structured entries:
   - `scheduler.tick` (info, every minute) — counts of the tick,
   - `scheduler.tick_failed` (error, with a `correlation_id`) — the tick threw; fix the reported cause
     (usually Redis or PostgreSQL unreachable) and rerun.
4. Confirm the queue worker is running and listening on the right queue:
   `php artisan queue:work redis --queue=certwatch-queue --sleep=1 --timeout=60 --tries=3`.
   The queue name comes from `REDIS_QUEUE` (default `certwatch-queue`). A worker without the matching
   `--queue` will never process CertWatch jobs.
5. Check config invariants: `CERTWATCH_JOB_TIMEOUT` (45 s) must be smaller than
   `CERTWATCH_CHECK_LEASE_SECONDS` (120 s) and smaller than `REDIS_QUEUE_RETRY_AFTER` (120 s).
   `certwatch:diagnostics` reports this as a configuration error.

**If the worker dies mid-check:** the run stays `running` until the lease expires. The next
`certwatch:schedule` tick requeues it (up to `CERTWATCH_MAX_CHECK_ATTEMPTS`, default 3). When attempts
are exhausted and the endpoint still exists, the run is finalized as **completed with one internal
failure `check_result`**, so the endpoint becomes *Check failed* (not silently stuck). If the
endpoint was deleted in the meantime, the run is marked abandoned (`failed`) with no result.

**If Redis is unavailable:** checks and alerts cannot be queued, rate limiting and the scheduler
heartbeat fail. Diagnostics reports Redis as `PROBLEM` and exits `2`. Restore Redis (process, port,
password, memory), then verify with `php artisan certwatch:diagnostics`; the next `certwatch:schedule`
tick re-dispatches queued runs that lost their job and pending alert deliveries older than the grace
period.

## 4. Check failures and incidents

- A TLS failure, DNS failure, timeout, non-public address, or internal error is **not** an exception
  in the UI: it is recorded as a completed run with one immutable `check_result` and surfaces as
  *Check failed* (or *Expired* / *Not yet valid* / *Invalid* when that is the real cause).
- Incidents open on `expired`, `not_yet_valid`, `invalid` or `check_failed` and close only after a
  **later verified** `healthy` or `expiring` result. A renewed certificate is verified first; the
  unverified observation handshake can never close an incident.
- Delivery history on `/alerts` shows every attempt with its honest state: `queued`, `sending`,
  `sent` ("Sent to transport" — SMTP acceptance, not inbox delivery), `failed`, `unknown`.
- To escalate a real certificate problem: contact the site owner with the subject, issuer, validity
  window and remaining days from the endpoint detail page. CertWatch does not do anything beyond
  e-mail alerts; there is no paging integration.

## 5. Resolving `unknown` alert deliveries

An `unknown` delivery means CertWatch handed (or may have handed) a message to the SMTP server but
did not receive a clean pre-send rejection — for example the connection dropped after `DATA`, the SMTP
server timed out, or a worker crashed while `sending`. **CertWatch never retries `unknown` deliveries
automatically**, because that could send a duplicate alert.

On `/alerts` (scoped to the signed-in owner), unresolved `unknown` deliveries show two actions. Both
record `resolved_at`, the resolving user (`resolved_by`) and a `resolution_note` for audit:

| Action | Use when | Effect |
|---|---|---|
| **Resolve as handled** | You checked the mail server / mailbox and the message arrived, or you accept it may have been lost and do not want a resend | Marks the delivery resolved; **no e-mail is sent** |
| **Retry (may duplicate)** | You checked and the message did not arrive | Queues one new send attempt; shows an explicit duplicate warning |

The confirmation warning appears before the retry is executed. Only the owner can resolve their own
deliveries; another user's delivery ID returns 404.

To investigate, open your SMTP relay/mail server logs around the delivery's `created_at` /
`sent_at`/last attempt time and search for the recipient address and subject.

## 6. Failed queue jobs

Check jobs (`RunCheckJob`) are designed to finalize internal failures as a recorded `check_failed`
result, and alert jobs (`DeliverAlertJob`) are retried only for definite pre-send failures. A row in
`failed_jobs` therefore indicates something unexpected (for example the database was down while
finalizing).

```bash
php artisan queue:failed                 # list
php artisan queue:retry <id>             # retry one
php artisan queue:flush                  # clear (after recording what happened)
```

Before retrying, consider the state: check runs already terminal are refused by the claim logic
(no duplicate results); a delivery already terminal is refused by the atomic claim. Retrying is
therefore safe for idempotency, but a redelivery should not be forced blindly for `unknown` deliveries
— use the alerts page resolution flow instead. If you process a failed `DeliverAlertJob` for an
unknown delivery, the claim guard skips it.

## 7. Retention and cleanup

```bash
php artisan certwatch:prune --dry-run    # report what would be deleted, change nothing
php artisan certwatch:prune              # delete in bounded chunks of 500
```

Defaults: check runs/results older than **90 days**, terminal alert deliveries older than **180 days**
are deleted. Never deleted: every endpoint's latest result, active (`queued`/`running`) runs, incident
state, `pending`/`sending`/unresolved-`unknown` deliveries, and `threshold_state` rows for the
endpoint's current certificate fingerprint (threshold rows for old fingerprints are pruned because a
renewed certificate resets threshold evaluation).

**Data-loss implications:** pruning check history is permanent; there is no archive. Back up the
database before changing retention values or running `prune` manually against a large history, and
run `--dry-run` first. Pruning deliveries does not affect `threshold_state` or incident state, so it
cannot cause repeat or missed alerts.

## 8. Backup and restore drill

```bash
# Backup
pg_dump --format=custom --no-owner -h <host> -p <port> -U <role> <db> > certwatch-$(date -u +%Y%m%dT%H%M%SZ).dump

# Restore into an empty database
createdb -h <host> -p <port> -U <role> certwatch_restore
pg_restore --no-owner -h <host> -p <port> -U <role> -d certwatch_restore certwatch-backup.dump
```

Then point a test instance at the restored database, run `php artisan migrate --force` (no-op if the
dump matches the code version) and `php artisan certwatch:diagnostics`, and check `/endpoints` and
`/alerts`. Redis does not need restoring: queue jobs are recreated by the scheduler sweep and cache
is expendable. Keep `.env` and `APP_KEY` in a separate secret store; losing `APP_KEY` invalidates
sessions and encrypted cookies only.

## 9. Configuration changes

1. Edit `.env` (or `config/certwatch.php` only if you know what you are doing).
2. `php artisan config:clear` (and rebuild caches with `php artisan config:cache` if you use them).
3. `php artisan certwatch:diagnostics` — must exit `0` before you walk away.
4. Invalid critical configuration fails every request/command clearly with
   `InvalidConfigurationException`; the previous process must be restarted if it runs with cached
   config (`config:cache` loads the cached array until cleared).

## 10. Escalation matrix

| Severity | Trigger | First response | Escalate to |
|---|---|---|---|
| Critical | Diagnostics exit `1` (config invalid), app cannot boot, PostgreSQL down | Fix config/DB; restore from backup if data is lost | Platform owner / DBA |
| High | Scheduler heartbeat stale > 15 min, Redis down, queue depth growing, stuck runs | Restart cron/worker/Redis, run `certwatch:schedule` manually, inspect `scheduler.tick_failed` logs | Platform owner |
| High | Unresolved `unknown` deliveries, failed jobs accumulating | Investigate SMTP logs, resolve manually with audit note | Mail relay owner |
| Medium | Endpoints stale/overdue, users reporting no alerts | Check worker/cron health, rate limits, endpoint DNS/egress | Platform owner |
| Low | User asks about a "Check failed" endpoint | Inspect the check result's safe error category and validity data | Endpoint owner |

## 11. Log and redaction notes

CertWatch writes structured context (event name, counts, correlation IDs, safe error categories) to
`storage/logs`. It does not log alert message bodies, full certificate PEM contents, SMTP
credentials, session cookies or user passwords. The alert log entry `alert.sent_to_transport` (used by
the integration test with `MAIL_MAILER=log`) contains the recipient, subject and the literal
`sent_to_transport` marker; that channel is for debugging only — never configure `MAIL_MAILER=log`
for production alerts.

## 12. Health endpoint

`GET /up` returns 200 while the Laravel application boots. It reveals nothing sensitive and does not
touch PostgreSQL, Redis, cron or the worker. Use it with an uptime monitor, and pair it with the
diagnostics command (for example a cron/systemd timer running `php artisan certwatch:diagnostics`
and alerting on non-zero exit) so database/queue/scheduler problems are noticed too.
