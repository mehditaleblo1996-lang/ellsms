# System status (وضعیت سرویس‌ها)

`/admin/system-status` (`public/system-status.php`, Admin → نظارت و گزارش → «وضعیت سرویس‌ها») shows whether
everything that runs in the background works. Admin only, read-only, refreshed every 15 seconds while the
tab is open. Every problem on it also raises a Telegram alert.

| Section | Shows | Source |
|---|---|---|
| سرویس‌ها | each worker container: state, copies running / expected, last report, uptime, code revision, memory, its queue, errors since it started and the last one | `ellsms_service_status` |
| کارهای تکراری داخل سرویس‌ها | every periodic pass inside the workers (low-credit check, scheduled sends, delivery reports …): last run, duration, result | same rows, `passes` |
| جاب‌های زمان‌بندی‌شده | every scheduler job: when it runs, last start, duration, last success, output | `ellsms_scheduler_runs` (`docs/scheduler.md`) |
| زیرساخت | the last result of every watchdog check: database, disks, network, clock, queues, pressure | `ellsms_health_checks` (`docs/health-watchdog.md`) |

Queues in detail stay on «مانیتورینگ صف‌ها» (`docs/queue-monitor.md`).

## How a service reports

`app/Support/ServiceReporter.php`: a worker calls `start()` once and `beat()` at the top of its loop; at
most every 15 seconds that updates its row in `ellsms_service_status` (one per service and container).
`Metrics::time()` adds each pass, `Logger::error()` / `critical()` the last error. Reporting is best effort
and never happens inside the worker's own transaction. The API dispatcher's supervisor has no database
connection, so its short-lived children report for it. `tg-worker` (Python) and `wa-worker` (Node.js) keep their own heartbeats
(`service_status_heartbeat()`).

**A new worker** needs `ServiceReporter::start()` / `beat()` and an entry in `service_status_catalog()`
(`app/ServiceStatus.php`); a unit test fails when a container that runs `cron/*.php` is missing there.

## States and alerts

`service_status_evaluate()` is used by both the page and the `health-watchdog` container, which checks every
minute (`service:<name>`) and alerts after two failing passes, repeats, and reports the recovery.

| State | When |
|---|---|
| سالم | reported within 3 minutes (or 3 of its own intervals) |
| مشغول | silent for longer, but its database connection is still open: one long pass |
| متوقف | silent and its connection is gone, stopped, or one pass took longer than the service's limit (`busy` in the catalog) |
| مشکل دارد | fewer copies than configured; 3 restarts without a clean stop within 10 minutes of each other; the same pass failed 5 times in a row; `bulk-worker` without gateway settings |
| خاموش | not meant to run: no replicas configured, or listed in `HEALTH_WATCHDOG_IGNORED_SERVICES` |

A stopped container is therefore announced about 3 to 5 minutes later. Severity is critical for the services
that send or receive (`worker`, `api-dispatch-worker`, `bulk-worker`, `scheduler`, `import-worker`,
`status-worker`) and a warning for the rest. After the first deploy each service has 10 minutes to report
before a missing one is an alert. Failed scheduler jobs are alerted by the scheduler itself; the page also
marks a job «عقب افتاده» when it is long overdue. If the watchdog itself stops, the page says so in red and the
scheduler alerts.

## Settings

| `.env` | Default | |
|---|---|---|
| `API_DISPATCH_REPLICAS`, `BULK_WORKER_REPLICAS` | 0 | how many copies are expected (the same variables that start them) |
| `HEALTH_WATCHDOG_IGNORED_SERVICES` | — | services stopped on purpose, comma-separated, e.g. `ai-worker,remote-db-worker` |

Apply a change with `docker compose up -d`. `HEALTH_WATCHDOG_DISABLED_CHECKS=workers` switches these alerts off
together with the queue checks.

Migration: `db/migrations/2027_01_06_service_status.sql`. No API route. Tests: `tests/Unit/ServiceStatusTest.php`,
`tests/Integration/ServiceStatusTest.php`.
