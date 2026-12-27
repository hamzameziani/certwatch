# Browser journey evidence (one-off manual verification)

This folder holds the artefacts of a real headless-Chromium journey that was run against a
locally served CertWatch instance on 2026-12-22. It is **evidence**, not part of the automated
CI suite: the script needs Playwright + Chromium and a live stack, and it checks one real
public hostname (`example.com:443`) for the TLS step.

> **Note (2026-12-27):** these screenshots and results were captured before the dark-first
> "Precision Observatory" UI redesign and the removal of the logo mark. They are kept as historical
> evidence and were not regenerated; see [docs/PROJECT_PROGRESS.md](../../PROJECT_PROGRESS.md) for
> later one-off browser checks.

## What was verified

| Area | Result |
|---|---|
| Register → verification e-mail captured in Mailpit → click link → dashboard | pass |
| Empty dashboard state with "Add your first endpoint" | pass |
| Create endpoint (`example.com:443`) through the Livewire form | pass |
| Check now → queued feedback → real Redis worker → `Healthy` + history row | pass |
| Alert preferences (thresholds `90, 60, 30`), saved and persisted | pass |
| Second check → `Expiring soon`, threshold alert e-mail captured in Mailpit | pass |
| Delivery history shows the delivery as "Sent to transport" | pass |
| Operations page renders for the owner (config valid, owner-scoped) | pass |
| Dashboard with data, edit page with immutable target explanation | pass |
| Responsive overflow check on dashboard, endpoints, endpoint detail, alerts, operations at 320 / 375 / 768 / 1280 px | no horizontal overflow |
| Mobile drawer navigation at 375 px (open, `aria-expanded`, navigate, close) | pass |
| Second user: empty dashboard, no data leak, owner's endpoint / edit page return HTTP 404 | pass |
| Delete endpoint with native confirmation dialog → flash message → endpoint URL returns 404 | pass |
| Keyboard Tab order on login page: visible focus rings on every interactive control | pass |

Raw results: [`results.json`](results.json). Screenshots: 25 PNG files in this folder
(`01-…` to `11-…`, `responsive-*`, `mobile-*`).

## Known scope of this evidence

- The browser used was Playwright's bundled Chromium (build 1260) in headless mode, installed in
  a temporary directory — it is **not** a project dependency and is **not** wired into CI.
- The TLS check used one public hostname (`example.com:443`). Automated tests never use the
  public internet; they inject a fake resolver/handshaker and locally generated certificates.
- The run used PostgreSQL 16.16 + Memurai 4.1.2 (Redis 7.2 API) + Mailpit 1.35.1 running as local
  loopback services on the build machine (no Docker), with `php artisan serve`, a Redis queue
  worker and `php artisan schedule:work` as separate processes.
- The "second check" relies on the certificate remaining inside the 90-day threshold. Re-running
  the script on another date can legitimately produce a different status/alert (or none).
- Keyboard verification covered the login page tab order and computed focus styles; it did not
  include a screen-reader audit, automated axe scan, or manual inspection of every screen.

## Reproducing

1. Start PostgreSQL, Redis, Mailpit and the app (`php artisan serve --host=127.0.0.1 --port=8000`),
   plus `php artisan queue:work redis --queue=certwatch-queue --sleep=1 --timeout=60 --tries=3`
   and `php artisan schedule:work`.
2. `cd` to a throw-away directory and install Playwright: `npm init -y && npm i playwright && npx playwright install chromium`.
3. Run `node journey.cjs <output-directory>` (the script accepts the output directory as its only argument).
4. It exits non-zero and writes `error-state.png` if any step fails.
