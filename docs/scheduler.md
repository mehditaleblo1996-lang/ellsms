# Scheduler — periodic jobs

The `scheduler` container (`cron/scheduler.php`, `app/Scheduler.php`) runs every maintenance job
that used to run only when someone typed its `make` target. Each job runs as its own
`php cron/<script>.php` process, so a job that fails cannot take the scheduler down, and each
script keeps its own locks: running the same job by hand alongside the scheduler is as safe as
before.

Every job's last run, result and output is on «وضعیت سرویس‌ها» (`/admin/system-status`,
[`system-status.md`](system-status.md)); on the server, `make scheduler-status`.

| Job | When | What |
|---|---|---|
| `payments-reconcile` | every 10 min | re-verifies payments whose callback never arrived or whose verify failed, and credits the ones the gateway completed. Saman can be verified only after the callback stored a RefNum; a buyer who never returns is reversed by Saman after 30 minutes (`docs/sep-payment.md`) |
| `invoices-expire` | every 15 min | marks issued invoices past their `due_at` expired (an invoice without one never expires; a late payment still marks it paid) |
| `delivery-refunds` | every 5 min | refunds what the status path itself missed: failed / rejected / expired messages of every customer sent after the `delivery_failed_free_since` cutoff (100%, `docs/delivery-states.md`), and of delivery-based-billing users sent before it (`docs/delivery-based-billing.md`) |
| `subscription-lifecycle` | every 15 min | trial and grace expiry, period rollover, stale usage reservations (skips itself while `BILLING_ENABLED=0`) |
| `bulk-archive` | every minute | advances approved bulk-archive runs one bounded pass |
| `message-parts` | every minute | fills the SMS part count (`parts`) into message rows written before it was stored — a bounded slice per run (at most 50 s); once caught up, only the rows added since the last run (`docs/message-parts.md`) |
| `voice-worker` | every minute | sends due scheduled voice messages, polls ZarinCall for answered / not answered calls and settles their cost (`docs/voice-messages.md`) |
| `lba-worker` | every minute | polls LBA audiences the provider is still building, follows one-off LBA sends and charges / settles periodic ones (`docs/lba.md`) |
| `shared-service` | every minute | sends approved and promotional-window messages of the shared sending service and expires held messages nobody reviewed (`docs/shared-service.md`) |
| `login-alerts` | every minute | sends the new panel and app sign-ins, with their IP, to the admin alert chat on Telegram (`docs/login-alerts.md`) |
| `daily-report` | every 10 min | sends yesterday's admin report to Telegram once `DAILY_REPORT_AT` (08:00 Tehran) has passed — a 🟢/🟡/🔴 headline, sends and parts with ▲▼ against the day before, the worst gateway's delivery rate, messages still queued, money charged and refunded, errors, new customers, open alerts; a failed send is retried at the next run (`docs/daily-report.md`) |
| `gateway-delivery-monitor` | every 4 hours | sends a Telegram alert to the admin report chat for each gateway below 60% delivered among final delivery reports recorded in the previous four hours. Pending messages and gateways with zero final reports are excluded. Collection starts after the migration. Run `php cron/gateway-delivery-monitor.php --dry-run` to see alerts without sending. |
| `health-watchdog-heartbeat` | every 5 min | fails (and so raises the usual job-failed alert) when the infrastructure watchdog has not written its heartbeat for `HEALTH_WATCHDOG_HEARTBEAT_STALE_MINUTES` (10) — the `health-watchdog` container is stopped or stuck (`docs/health-watchdog.md`); passes while `2026_12_19_health_watchdog.sql` is not applied |
| `price-changes` | every minute | applies scheduled price-matrix changes whose time has come, each exactly once; one that no longer validates is marked failed (`docs/price-changes.md`); a no-op until `2026_11_20_price_changes.sql` is applied |
| `ai-balance` | every 15 min | reads each AI provider's credit (OpenRouter's API, or the estimate from recorded top-ups minus spend), the days it lasts at the last 7 days' spend, and raises / resolves the `ai_balance:<code>` alert (`docs/ai-engines.md` §Provider balance and alerts); a no-op until `2026_11_09_ai_provider_balance.sql` is applied |
| `backup` | daily `BACKUP_DAILY_AT` (03:30) | backup without message rows → retention prune → off-server copy (`docs/backup-and-disaster-recovery.md` §1, §17) |
| `usage-reconcile` | daily 04:10 | rebuilds usage counters' `reserved` from the live reservations |
| `idempotency-prune` | daily 04:20 | deletes completed Idempotency-Key records past their TTL |
| `webhook-prune` | daily 04:30 | deletes finished webhook deliveries/events past retention (never dead letters) |
| `smpp-events-prune` | hourly | deletes SMPP receipts processed more than `SMPP_EVENTS_RETENTION_DAYS` (2) days ago (`docs/smpp-gateway.md`) |
| `db-cleanup` | daily 04:40 | deletes expired 2FA codes and stale rate-limit rows |
| `price-usage-profile` | daily 04:50 | rebuilds the last 30 days of sends the price-change preview prices (`docs/price-changes.md`) |
| `wallet-audit` | daily 05:00 | fails if `user_.currentcredit` no longer matches a wallet — i.e. something besides ELLSMS changed a balance |

Times are server local time (Asia/Tehran in the image). The last start of every job is kept in
`ellsms_scheduler_runs`: a restart neither runs everything again nor skips a daily job whose time
passed while the scheduler was down (it runs as soon as the scheduler is back). On the very first
start every job runs once.

**Failures.** A job fails when it exits non-zero or runs past its timeout (it is then killed). The
failure is logged (`scheduler.job.failed`, with the end of its output), counted
(`scheduler.job.runs{result="failed"}`) and raised as a warning alert (Telegram/email, see the
alerting settings); the job's next success resolves the alert. `every` jobs simply retry at their
next turn; a failed daily job waits for its next day, or `make scheduler-run JOB=<name>`.

**Not scheduler jobs, but periodic too:** the `worker` container runs `tg_settle_pass()` on every loop
(charges, finishes and releases Telegram campaigns/lookups, emits `telegram.message.*` webhooks, fails
stuck or undeliverable Telegram messages), and the separate `tg-worker` container polls its queue every
second (`docs/telegram-user-service.md`). `wa_settle_pass()` and the `wa-worker` container do the same for
WhatsApp (`docs/whatsapp-service.md`). The `ai-worker` container answers AI secretary jobs every
`AI_WORKER_POLL_INTERVAL_SECONDS` (default 2) and prunes finished jobs past their retention about once
an hour (`docs/ai-secretary.md`); the `worker` container's auto-reply pass enqueues the SMS jobs. Each
`ai-worker` pass also turns Telegram messages the `tg-worker` stored into jobs, sends «پیام اول»
campaigns (`docs/ai-outreach.md`) and marks finished campaigns done.

The `health-watchdog` container (`cron/health-watchdog.php --loop`) checks the database, disks, network, the scheduler itself and the send queues every `HEALTH_WATCHDOG_INTERVAL_SECONDS` (60) and alerts Telegram directly, also while the database is down (`docs/health-watchdog.md`).

The `worker` container processes 11/12 and delegates new stop blocks to an explicitly configured managing provider; it sends its own confirmation only for gateways
that explicitly opt in and while the global permission is on (`docs/line-optouts.md`).

The `worker` container's auto-reply pass also takes the unpaid «۱۱» / «۱۲» confirmation charges of accounts
that have credit again, about every 15 seconds (`line_optout_charges_collect()`, `docs/line-optouts.md`).

The `bale-worker` container (`cron/bale-worker.php`) sends the queue of the Bale gateways, polling every
second while idle (`docs/bale-gateways.md`).

The `worker` container also sends the due low-credit alerts every `LOW_CREDIT_ALERT_CHECK_SECONDS`
(`docs/low-credit-alerts.md`).

The `worker` container also runs the aimed-bulk passes on every loop (`docs/aimed-bulk.md`):
`aimed_bulk_count_pass()` counts the «شمارش شماره‌ها» requests the `/messages/aimed` page queued (up
to five per loop, each at most 60 s, up to the per-request limit), and `aimed_bulk_stage_pass()`
checks each new request's size, then stages and prices it a few batches at a time. Both are one
indexed `SELECT` when idle.

The `report-summary-worker` container (`cron/report-summary-worker.php`) also builds, every pass, the
daily summary behind the operator report, the status report and the sender report (`docs/sender-report.md`) (`ellsms_operator_report_daily`,
`operator_report_worker_pass()`): today and yesterday every `OPERATOR_REPORT_FRESH_SECONDS` (300), the
last week hourly, the last five weeks daily, never-built days back to `OPERATOR_REPORT_BACKFILL_DAYS`
(400) newest first, `OPERATOR_REPORT_PASS_SECONDS` (40) per pass. Each day now carries the send channel
and the per-message part count; days built before `2026_11_11_status_report.sql` are rebuilt
(`docs/status-report.md`). Since `2026_11_25_operator_report_gateway.sql` each day also carries the SMS
gateway, and days built before it are upgraded newest first after today and yesterday — an upgrade never
shrinks a day whose messages were archived (`docs/operator-reports.md`).

**Maintenance mode** pauses the scheduler entirely, like the workers.

**Only one scheduler runs jobs** (MySQL named lock `ellsms_scheduler`); never scale the service.

```
make scheduler-status            # every job: cadence, last run, result, output of a failure
make scheduler-run JOB=backup    # run one job now, due or not
make scheduler-logs
```

`SCHEDULER_DISABLED_JOBS` (comma-separated job names) switches jobs off; `SCHEDULER_TICK_SECONDS`
(default 30) is how often it looks for due jobs.

## Not a scheduler job: the API send queue

`POST /api/v1/messages` with `API_ASYNC_SMS=1` is sent by its own always-on container,
`api-dispatch-worker` (`cron/api-dispatch-supervisor.php` keeping a pool of
`cron/api-dispatch.php --drain` workers running, sized by the gateways' «سرعت ارسال صف API»), not by the scheduler: see
[api-async-send](api-async-send.fa.md).
