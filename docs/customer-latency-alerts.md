# Slow for one customer (هشدار کندی API برای مشتری)

A Telegram alert when a customer's message API calls are slow, **as nginx measured them**: the time the
customer itself waited, not the time PHP thinks it took. The alert says who, how slow, which route, and
whether the time was spent in our app or outside it (the customer's line, or nginx).

- Code: `health_watchdog_check_slow_customers()` in `app/HealthWatchdog.php`, `POST /slow-customers` of
  `ops/api-monitor/reader.py`, `api_monitor_slow_customers()` in `app/Observability/ApiMonitor.php`.
- Containers: `health-watchdog` asks `api-monitor-reader` every pass (60 s). No new container, no migration,
  no scheduler job, no public API route. Admins only, so nothing in `public/guide.php`.
- **Needs the API monitor** (`docker-compose.api-monitor.yml`): nginx's dedicated log, the collector and the
  reader ([production](api-monitor-production-fa.md), [staging](api-monitor-fa.md)). Without that overlay
  the check does not run. `API_MONITOR_ALERTS_ENABLED` is a different, older switch (429 / 5xx share,
  `cron/api-monitor-alerts.php`) and is not needed.

## What is measured

| Kind | Routes | Slow from |
|---|---|---|
| `read` (استعلام وضعیت) | `/api/v1/messages/{id}`, `/bulk-jobs/{id}`, `/otp/{id}` and their `/state`, `/shared/messages/{id}` | 1,000 ms |
| `send` (ارسال) | `POST /api/v1/messages`, `/bulk-jobs`, `/otp`, `/shared/messages`, and `/sms/url_send.html` | 3,000 ms (a send can include the SMS gateway's answer time) |

A customer is an API key, or the user of `/sms/url_send.html`. It is slow when, in the last 5 minutes, at
least 20% of its calls of that kind **and** at least 5 of them took that long. Refused requests (4xx) are
left out, because their quick answers would hide slow ones; 499 (the customer gave up waiting) counts.

## The alerts

They follow the watchdog's rules ([health-watchdog](health-watchdog.md)): sent after two passes, repeated
while it lasts, the «دیدم» button, and a ✅ message when it is over. They stop when the customer is fast
again or sends no more such requests.

| Key | Meaning | Severity |
|---|---|---|
| `slow:read:key:<id>`, `slow:send:key:<id>`, `slow:…:user:<id>` | that customer waits | warning; critical when 20% take 3 times the limit |
| `slow:…:unknown` | slow requests nginx tied to no customer: the bridge header of the setup guide is missing, or (for `url_send`) `ops/api-monitor/identity-migration.sql` was not applied | the same |
| `slow:many` | more than 5 customers at once: one message with the ten worst instead of one each | the same |
| `slow:monitor` | the times cannot be read from nginx (reader or collector down, or the reader is older than the code: `outdated`), so this alert is blind | warning |

```
⚠️ استعلام وضعیت پیام کند است: webone (کلید 11، mainKey)
40 از 100 درخواست ۵ دقیقه‌ی گذشته بیشتر از 1,000 میلی‌ثانیه طول کشید.
زمان معمول: 300 ms · کندترین ۵٪: از 1,800 ms
کندترین مسیر: /api/v1/messages/{id}/state
بیشتر این زمان در سرور ما گذشته است.
```

«در سرور ما» means that in at least half of the slow requests, half of the time or more was spent waiting for
the app (`$upstream_response_time`).

## Settings (`.env`, then recreate `health-watchdog`)

| Variable | Default | |
|---|---|---|
| `HEALTH_WATCHDOG_CUSTOMER_READ_SLOW_MS` | 1000 | limit of `read`; 0 = off |
| `HEALTH_WATCHDOG_CUSTOMER_SEND_SLOW_MS` | 3000 | limit of `send`; 0 = off |
| `HEALTH_WATCHDOG_CUSTOMER_SLOW_PERCENT` | 20 | share of the customer's calls |
| `HEALTH_WATCHDOG_CUSTOMER_SLOW_MIN_REQUESTS` | 5 | slow calls needed at least |

`HEALTH_WATCHDOG_DISABLED_CHECKS=customers` turns the whole check off.

## Check it

`docker compose exec health-watchdog php cron/health-watchdog.php --dry-run` prints every result and sends
nothing. `ok slow:monitor` means the times arrive from nginx; no `slow:monitor` line means the API monitor
overlay is not switched on.

`./deploy.sh` rebuilds the reader when `ops/api-monitor/` changed. By hand:
`docker compose up -d --build api-monitor-reader health-watchdog`.

Tests: `ops/api-monitor/test_monitor.py` (the query on an embedded ClickHouse; needs `pip install chdb`,
skipped without it), `tests/Unit/HealthWatchdogTest.php`, `tests/Integration/HealthWatchdogLoadTest.php`.
