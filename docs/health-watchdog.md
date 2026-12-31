# Infrastructure watchdog (پایش زیرساخت) — `health-watchdog`

A separate, always-on container that watches the infrastructure everything else depends on — the
database, disk space, the network, the scheduler, the send queues and the pressure on the servers — and sends a Telegram alert
to the **same chat as every other alert** (`telegram_chat_id`, set on «هشدارها» `/admin/alerts` or
`TELEGRAM_CHAT_ID`) when something breaks, then a ✅ message with how long it lasted when it is
fixed.

It exists because of a real incident: the database server's disk filled up and nothing said so. The
other alerts (`docs/alerting.md`) all go through `AlertManager`, which stores its incidents in MySQL
and reads the bot token from `ellsms_settings` — so they go silent exactly when the database is the
problem.

- Code: `app/HealthWatchdog.php` (checks + the pure state machine), `cron/health-watchdog.php` (CLI / loop).
- Container: `health-watchdog` in `docker-compose.yml`, `php cron/health-watchdog.php --loop`.
- Migration: `db/migrations/2026_12_19_health_watchdog.sql` (`ellsms_health_heartbeat`). Without it the
  watchdog still runs, but the write probe and its own heartbeat are skipped.
- Scheduler job: `health-watchdog-heartbeat` (every 5 min) — see [Who watches the watchdog](#who-watches-the-watchdog).
- No API route, no customer-facing page (admin/operations only, so nothing in `public/guide.php`).

## Independent of what it checks

- **Own database connection** with a short timeout (`HEALTH_WATCHDOG_DB_TIMEOUT_SECONDS`, 5 s) and
  a 10 s statement limit, opened fresh every pass — never `db()`, which has neither.
- **Own incident state** in memory, mirrored to `storage/health-watchdog/state.json` (mode 0600, it
  holds the bot token) so a restart neither re-sends nor forgets open incidents. If this server's own
  disk is full the file write fails silently and the in-memory state carries on.
- **Own Telegram sender.** The bot token and chat are read from `ellsms_settings`
  (`telegram_bot_token`, `telegram_chat_id` — what `/admin/alerts` edits) whenever the database
  answers; while it does not, the last values read are used, then `TELEGRAM_BOT_TOKEN` /
  `TELEGRAM_CHAT_ID`. `HEALTH_WATCHDOG_TELEGRAM_CHAT_ID` sends these alerts to another chat.
- **Outbox.** A message Telegram did not take (no network, Telegram blocked) is kept — up to 30,
  oldest dropped first — and retried every pass, in order, so alerts raised while Telegram was unreachable arrive once it is
  reachable again. Telegram being unreachable is not itself an alert (such timeouts are common and
  pass by themselves); it is only logged (`health_watchdog.telegram_failed`).
- Repeat intervals are the alert system's: `ALERT_REPEAT_SECONDS_WARNING` / `_CRITICAL` /
  `_EMERGENCY` (1800 / 300 / 120 s), with the values saved on `/admin/alerts` winning.

Its alerts are not `ellsms_alert_incidents` rows: they do not appear in the «هشدارها» incident list. The last
result of every check is saved in `ellsms_health_checks` and shown on «وضعیت سرویس‌ها» (`/admin/system-status`).
They are acknowledged in Telegram instead — see [The «دیدم» button](#the-دیدم-button).

## What it checks (every `HEALTH_WATCHDOG_INTERVAL_SECONDS`, 60 s)

| Key | Group | Fails when | Severity |
|---|---|---|---|
| `db_connect` | database | no connection. The message says why (refused, timeout, DNS, access denied, too many connections, disk full) and whether the DB server's port answers TCP — i.e. network/server down vs MySQL down | critical (emergency if the error is «disk full») |
| `db_latency` | database | `SELECT 1` takes longer than `HEALTH_WATCHDOG_DB_SLOW_MS` (2000) | warning |
| `db_write` | database | the heartbeat write fails. **This is what catches a full disk on a database server we cannot log in to**: MySQL 1114 «table is full», 1021 «disk full», errno 28 «No space left on device», or a read-only server (1290) | emergency (disk full / read-only), otherwise critical |
| `db_connections` | database | `Threads_connected` ≥ 80% / ≥ 95% of `max_connections` | warning / critical |
| `db_error_log` | database | MySQL ≥ 8.0.22 logged «No space left» / «Disk is full» / «is full» in `performance_schema.error_log` in the last 10 minutes. Skipped silently when the server or the DB user cannot read it | emergency |
| `disk:<name>` | disk | a path visible in the container is ≥ 80% / ≥ 90% full: `app=/var/www/html` (where `storage/`, backups and exports live) and `server=/hostfs` (this server's root, mounted read-only) | warning / critical |
| `node_exporter:<name>` | disk | a configured node-exporter (another server) does not answer — the server or the network to it is down, and its disk is no longer watched | critical |
| `disk:<name>:<mount>` | disk | a real filesystem on that server is ≥ 80% / ≥ 90% full (tmpfs, overlay, `/run`, Docker layers skipped) | warning / critical |
| `net:<name>` | network | a `HEALTH_WATCHDOG_TCP_TARGETS` host:port does not accept a TCP connection | critical |
| `http:<name>` | network | a `HEALTH_WATCHDOG_HTTP_TARGETS` URL does not answer 2xx. Default: the `/health` of app, app2 (the second web container) and smpp-bridge. A 503 from `/health` that only reports the database counts as the app being up (the database has its own alert) | critical; `http:app2` warning |
| `scheduler` | workers | no scheduler job has started for `HEALTH_WATCHDOG_SCHEDULER_STALE_MINUTES` (10) — the scheduler container is stopped or stuck, so backups and reconciliation are not running | critical |
| `service:<name>` | workers | a background container stopped, is stuck, keeps restarting, keeps failing or runs fewer copies than configured: [`docs/system-status.md`](system-status.md) | critical / warning |
| `queue:bulk`, `queue:schedule` | workers | an item the worker would claim right now has waited more than `HEALTH_WATCHDOG_QUEUE_STALE_MINUTES` (15) — the send worker is stopped or stuck. Bulk: only items of jobs that are waiting to start or running (`pending` / `processing`); leftover `pending` rows of a `done` / `cancelled` job are ignored (the worker never sends them), and a gradual job's items count from when its next batch window opened. Scheduled sends: `active` rows past their due time | critical |
| `queue:api` | workers | a `POST /messages` request (or the settlement of one) has been due for more than `HEALTH_WATCHDOG_API_QUEUE_STALE_SECONDS` (120). Shorter than the other queues: the customer already got «ارسال شد». The title says whether the workers are stopped («جلو نمی‌رود») or only too slow («عقب افتاده است») | critical |
| `api_unknown` | workers | in the last 24 hours the gateway gave no clear answer (timeout, 5xx) for some API requests; they are charged and never resent, see [api-async-send](api-async-send.fa.md) | warning |
| `clock:server` | clock | this server's clock is `HEALTH_WATCHDOG_CLOCK_WARN_SECONDS` (2) / `HEALTH_WATCHDOG_CLOCK_CRITICAL_SECONDS` (30) or more away from a public time server (`HEALTH_WATCHDOG_NTP_SERVERS`, the first that answers; SNTP over UDP 123) | warning / critical |
| `clock:database` | clock | the database server's clock is that far from this server's | warning / critical |
| `load:*` | load | pressure: CPU load, memory, MySQL's running queries, slow app or API answers, 5xx share. Limits, settings and the «busiest customers» lines: [`docs/api-traffic-and-pressure.md`](api-traffic-and-pressure.md) | warning / critical |
| `traffic:*` | load | one customer sends more than `HEALTH_WATCHDOG_TRAFFIC_WARN_PER_MINUTE` (600) API requests in a minute; nothing is refused | warning |
| `slow:*` | customers | one customer's message API calls are slow at nginx: [`docs/customer-latency-alerts.md`](customer-latency-alerts.md). Only with the API monitor | warning / critical |
| `files:project` | files | a project file differs from the last deploy: [`docs/file-integrity.md`](file-integrity.md). Told once per change, without the «دیدم» button | critical |
| — | errors | requests ended in a 500: one summary, [`docs/server-error-alerts.md`](server-error-alerts.md) | — |

The `workers` checks need the database and are skipped while it is down; a skipped check keeps its
state (it neither recovers nor re-alerts). SMS gateways themselves are watched by
`provider-health-checker` (`docs/provider-health-model.md`), failing scheduler jobs by the scheduler
(`docs/scheduler.md`), so neither is repeated here.

Turn a whole group off with `HEALTH_WATCHDOG_DISABLED_CHECKS` (comma-separated: `database`, `disk`,
`network`, `workers`, `clock`, `load`, `customers`, `files`, `errors`).

## Server clock

Send times, scheduled sends, leases and report days all come from the clock of the server and of the
database server. Containers have no clock of their own, so it is synchronized **on each host** (this
server, and the database server if it is separate) with chrony:

```bash
sudo ./ops/time-sync.sh
```

It installs chrony if needed, adds `pool.ntp.org` and Cloudflare time servers to its configuration
(the original is kept as `*.before-ellsms`), corrects the clock at once and keeps it right after
reboots. `./ops/time-sync.sh --check` only shows the state. If outbound UDP 123 is closed, open it or
name reachable servers: `sudo NTP_SERVERS="ntp1.example.net" ./ops/time-sync.sh`.

The watchdog's `clock` checks then confirm it. When no time server answers, `clock:server` is skipped
(no alert, `health_watchdog.ntp_unreachable` in the log); `clock:database` needs no internet.

## Alert rules

- A failure is announced after `HEALTH_WATCHDOG_CONFIRM_FAILURES` (2) consecutive failing passes,
  so a single blip is not an incident; **emergencies are announced on the first pass**.
- While it lasts it repeats every repeat interval of its severity («هنوز برقرار است», with how long).
- If it gets worse (warning → critical) it is re-announced at once; it is never downgraded.
- The first passing check after an announced failure sends one ✅ «برطرف شد» with the duration. A
  failure that was never announced recovers silently.

## The «دیدم» button

Every alert message carries a button «✋ دیدم، دیگر تکرار نکن». Pressing it:

- stops the repeats of that incident; it stays open, and its ✅ recovery is still sent;
- replaces the button with «✅ دیده شد: <name>» and posts «✋ <name> هشدار «…» را دید» to the chat, so
  everyone in a group sees who took it;
- is lifted when the problem gets worse (warning → critical, critical → emergency): that is announced
  again, with a new button. A new incident of the same check after a recovery starts unacknowledged.

Only presses made in the alert chat count. How a press reaches the watchdog depends on the bot:

- **The bot has a webhook** (the invoice bot, `docs/telegram-invoice-bot.md`): Telegram posts the
  press to `public/telegram-webhook.php`. That page handles it **before reading the database** — it
  checks the `X-Telegram-Bot-Api-Secret-Token` header and the chat against
  `storage/health-watchdog/webhook.json`, which the watchdog rewrites every pass from
  `telegram_webhook_secret` / the alert chat / the bot token — answers it and leaves a file in
  `storage/health-watchdog/acks/`. The button therefore works during a database outage, as long as
  the app answers. If the webhook was registered with an `allowed_updates` list, it must include
  `callback_query`.
- **No webhook:** the watchdog fetches presses itself every pass with `getUpdates`
  (`allowed_updates=["callback_query"]`). This confirms (drops) any other pending update of the bot,
  which nothing else reads without a webhook. Set `HEALTH_WATCHDOG_TELEGRAM_POLL=0` if another
  program polls this bot.

Either way the acknowledgement takes effect at the next pass (within `HEALTH_WATCHDOG_INTERVAL_SECONDS`).
Acknowledgements live in the watchdog's state (`state.json`), like the incidents.

Example:

```
🚨 دیتابیس نمی‌تواند بنویسد
دیسک سرور دیتابیس پر است و MySQL نمی‌تواند بنویسد.
ارسال پیامک، پرداخت و ثبت گزارش‌ها کار نمی‌کند.
خطا: SQLSTATE[HY000]: General error: 1114 The table 'ellsms_health_heartbeat' is full

🌡 شدت: 🟥🟥🟥 اضطراری
🖥 سرور: ellsms-prod
🕒 شنبه ۲۸ آذر ۱۴۰۵ · ۱۴:۰۲
```

## The database server's disk (separate server)

The database runs on its own server, so its disk cannot be read from here. Two layers cover it:

1. **Always on, nothing to install:** `db_write` and `db_error_log` see the moment MySQL can no
   longer write — which is when the disk is already full.
2. **Early warning (recommended):** run Prometheus' standard `node-exporter` on the database server
   and point the watchdog at it; it then warns at 80% and 90%, long before MySQL fails:

   ```bash
   docker run -d --name node-exporter --restart unless-stopped --net host --pid host \
     -v /:/host:ro,rslave prom/node-exporter:v1.8.2 --path.rootfs=/host
   ```

   Open port 9100 on the database server to the ELLSMS server only (firewall), then in ELLSMS's `.env`:

   ```
   HEALTH_WATCHDOG_NODE_EXPORTERS=db=http://<db-server-ip>:9100/metrics
   ```

   Several servers: `db=http://…/metrics,backup=http://…/metrics`. This also gives a «server
   unreachable» alert when the database server or the network to it goes down.

## Who watches the watchdog

The watchdog writes `ellsms_health_heartbeat` (`name = 'health-watchdog'`) every pass. The scheduler
job `health-watchdog-heartbeat` runs `php cron/health-watchdog.php --check-heartbeat` every 5 minutes
and fails when the heartbeat is older than `HEALTH_WATCHDOG_HEARTBEAT_STALE_MINUTES` (10); a failing
scheduler job raises the usual `scheduler_job_failed:health-watchdog-heartbeat` alert. In the other
direction, the watchdog alerts when the scheduler stops (`scheduler` check).

## Operating it

```bash
docker compose up -d health-watchdog
make health-watchdog-test-alert   # a 🧪 test message to the alert chat
make health-watchdog-check        # one pass, every result printed, nothing sent (the heartbeat is still written)
make health-watchdog-logs
```

Log lines: `health_watchdog.started`, `health_watchdog.acknowledged`, `health_watchdog.check_failed` (per failing check and pass),
`health_watchdog.telegram_failed`, `health_watchdog.pass_failed`,
`health_watchdog.heartbeat_table_missing`.

## Settings (`.env`)

| Variable | Default | |
|---|---|---|
| `HEALTH_WATCHDOG_INTERVAL_SECONDS` | 60 | time between passes (min 10) |
| `HEALTH_WATCHDOG_CONFIRM_FAILURES` | 2 | failing passes before a non-emergency is announced |
| `HEALTH_WATCHDOG_DISABLED_CHECKS` | — | `database`, `disk`, `network`, `workers`, `clock`, `load`, `customers`, `files`, `errors` |
| `HEALTH_WATCHDOG_SERVER_NAME` | container hostname | the «سرور:» line of every message |
| `HEALTH_WATCHDOG_TELEGRAM_CHAT_ID` | — | another chat for these alerts (default: the alert chat) |
| `HEALTH_WATCHDOG_TELEGRAM_POLL` | 1 | fetch «دیدم» presses with `getUpdates` when the bot has no webhook; 0 = never |
| `HEALTH_WATCHDOG_DB_TIMEOUT_SECONDS` | 5 | connect timeout |
| `HEALTH_WATCHDOG_DB_SLOW_MS` | 2000 | `db_latency` limit |
| `HEALTH_WATCHDOG_DB_CONNECTIONS_WARN_PERCENT` / `_CRITICAL_PERCENT` | 80 / 95 | of `max_connections` |
| `HEALTH_WATCHDOG_DISK_WARN_PERCENT` / `_CRITICAL_PERCENT` | 80 / 90 | disk used |
| `HEALTH_WATCHDOG_DISK_PATHS` | `app=/var/www/html,server=/hostfs` | `name=path` inside the container |
| `HEALTH_WATCHDOG_NODE_EXPORTERS` | — | `name=http://host:9100/metrics` of other servers |
| `HEALTH_WATCHDOG_TCP_TARGETS` | — | `name=host:port`, e.g. a gateway's SMPP port or an internal service |
| `HEALTH_WATCHDOG_HTTP_TARGETS` | app, app2 and smpp-bridge `/health` | `name=url`, 2xx expected |
| `HEALTH_WATCHDOG_NETWORK_TIMEOUT_SECONDS` | 5 | TCP / HTTP timeout |
| `HEALTH_WATCHDOG_SCHEDULER_STALE_MINUTES` | 10 | `scheduler` check |
| `HEALTH_WATCHDOG_QUEUE_STALE_MINUTES` | 15 | `queue:*` checks |
| `HEALTH_WATCHDOG_LOAD_*`, `_MEMORY_*`, `_DB_RUNNING_*`, `_APP_SLOW_MS`, `_API_*` | | `load:*` checks, see `docs/api-traffic-and-pressure.md` |
| `HEALTH_WATCHDOG_CUSTOMER_*` | | `slow:*` checks, see `docs/customer-latency-alerts.md` |
| `HEALTH_WATCHDOG_HEARTBEAT_STALE_MINUTES` | 10 | the scheduler's `health-watchdog-heartbeat` job |
| `HEALTH_WATCHDOG_STATE_DIR` | `storage/health-watchdog` | state file location |

Tests: `tests/Unit/HealthWatchdogTest.php` (state machine, acknowledgement, button presses through the
webhook and its secret, MySQL error classification, node-exporter parsing, disk thresholds, outbox retry, CPU / memory pressure), `tests/Integration/HealthWatchdogLoadTest.php` (API pressure).
