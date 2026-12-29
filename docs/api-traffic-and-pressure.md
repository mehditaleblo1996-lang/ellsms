# API traffic and server pressure (ترافیک API و هشدار فشار سرور)

Customers may send public-API requests as fast as they like; when that (or anything else) puts the
servers under pressure, the admin gets a Telegram alert that names the busiest customers. A fixed
request rate is no longer what stops a customer.

- Code: `app/Api/RateLimit.php` (counting, the two modes), `app/HealthWatchdog.php` («pressure» section).
- Migration: `db/migrations/2026_12_27_api_traffic.sql` (`ellsms_api_traffic`). Until it is applied,
  requests pass uncounted (`api.traffic_count_failed` in the log) and plan request limits are not checked.
- Containers: `app` (counts) and `health-watchdog` (alerts, prunes). No new container, no Redis.
- No new page or API route.

## `API_RATE_LIMIT_MODE`

| | `alert` (default) | `enforce` |
|---|---|---|
| Valid key, no limit on its plan | never refused for its rate | 429 above `API_RATE_LIMIT_PER_MINUTE` or `API_RATE_LIMIT_BURST` per 10 s |
| Valid key, plan with «درخواست API در دقیقه» | 429 above the plan's number per key, or 5x it for the whole organization, per clock minute | the smaller of the plan's and the system's number |
| No / invalid key | 429 above 10 x `API_RATE_LIMIT_PER_MINUTE` per minute and IP address | the same |
| Valid key: per-IP ceiling | none | 10 x `API_RATE_LIMIT_PER_MINUTE` |
| Database work per request for the limit | one statement (two with a plan limit) | twelve |

In `alert` mode `API_RATE_LIMIT_PER_MINUTE` / `API_RATE_LIMIT_BURST` do nothing for a valid key, so
they need not be raised. To go back, set `API_RATE_LIMIT_MODE=enforce` and recreate `app`.

What can still refuse a send, in either mode: the plan's message quota (429 `quota_exceeded`), a
per-user send limit set on `/admin/users/send-policies`, the per-number repeat guards of OTP and voice
(429), and credit.

### `/sms/url_send.html`

The same setting applies to the legacy URL API. In `alert` mode a request with the right username and
password is not limited; only **failed sign-ins** count, `RATE_LIMIT_API_SEND_MAX` (30) per
`RATE_LIMIT_API_SEND_WINDOW_SECONDS` (300) per IP and per username, because every request carries a
password that could be guessed. Above that, that IP or username gets 429 (`error_code` -8) until the
window has passed — also with the right password. In `enforce` mode every request counts, as before.

Behind a reverse proxy set `TRUSTED_PROXY_IPS`; otherwise all customers share the proxy's address, and
one customer's wrong password can block the others here.

## The count

The delivery state routes write their counts every 5 seconds, not per request (`docs/public-api.md` «Speed»).

`ellsms_api_traffic` has one row per key and minute (`user_id` 0), and one per user and minute for
`/sms/url_send.html` (`api_key_id` 0), incremented by each authenticated request. Kept 7
days (the watchdog prunes it, so does `make db-cleanup-apply`), not included in backups. Who sent how
much, by minute:

```sql
SELECT t.minute_at, u.username, t.api_key_id, IFNULL(k.name, 'url_send') AS name, t.requests
FROM ellsms_api_traffic t
LEFT JOIN ellsms_api_keys k ON k.id = t.api_key_id
LEFT JOIN user_ u ON u.id = IF(t.api_key_id = 0, t.user_id, k.created_by_user_id)
WHERE t.minute_at >= NOW() - INTERVAL 1 HOUR
ORDER BY t.requests DESC LIMIT 50;
```

Measured on a 4-core test VM with the database on the same machine (`GET /api/v1/balance`, 32
concurrent clients, PHP's built-in server): 190–310 requests/s in `enforce` mode, falling as its window
rows pile up, against about 1,250–1,300 in `alert` mode. These compare the two modes; they are not the
capacity of a production server, and `POST /messages` also waits for the SMS gateway's answer.

## The alerts

Checks of the `load` group of the watchdog, every pass (60 s), announced after two failing passes, with
repeats, the «دیدم» button and the ✅ recovery like every other check (`docs/health-watchdog.md`):

| Key | What | Warning / critical | Setting `HEALTH_WATCHDOG_…` |
|---|---|---|---|
| `load:cpu:server` | 1-minute load average as a share of the CPU cores (100% = all busy) | 90% / 200% | `LOAD_WARN_PERCENT`, `LOAD_CRITICAL_PERCENT` |
| `load:memory:server` | memory in use | 90% / 95% | `MEMORY_WARN_PERCENT`, `MEMORY_CRITICAL_PERCENT` |
| `load:cpu:<name>`, `load:memory:<name>` | the same on every server in `HEALTH_WATCHDOG_NODE_EXPORTERS`, e.g. the database server. Needs the `disk` group on (it fetches the metrics) | the same | the same |
| `load:db` | queries MySQL is running at that moment (`Threads_running`) | 40 / 100 | `DB_RUNNING_WARN`, `DB_RUNNING_CRITICAL` |
| `load:app` | answer time of the app's `/health`: slow when every web server process is busy | 2 s / 6 s | `APP_SLOW_MS` (critical at 3x) |
| `load:api_latency` | average answer time of API requests since the last pass (at least 20). Sends include the SMS gateway's answer time | 3 s / 9 s | `API_SLOW_MS` (critical at 3x) |
| `load:api_errors` | share of those requests that ended in 5xx | 5% / 20% | `API_ERROR_WARN_PERCENT`, `API_ERROR_CRITICAL_PERCENT` |
| `traffic:key:<id>`, `traffic:user:<id>` | one customer sent more requests than this in the last full minute (API key, or `url_send`). Information only: nothing is refused | 600 / — | `TRAFFIC_WARN_PER_MINUTE` (0 = never) |

Each pressure alert ends with the API traffic of the last full minute and the five busiest keys:

```
⚠️ فشار روی دیتابیس
52 کوئری هم‌زمان در حال اجراست (هشدار از 40، بحرانی از 100).
ترافیک API در دقیقه‌ی گذشته: 3,410 درخواست. پرمصرف‌ترین‌ها:
• customer1 (کلید 11، mainKey): 2,980
• customer2 (کلید 2، shop): 310
سرور: ellsms-prod
```

Then either add capacity, or slow that customer down: a request limit on its plan, a send limit on
`/admin/users/send-policies`, or revoking the key. Nothing is throttled automatically.

The next ceiling after the rate limit is the number of web server processes: Apache serves the panel
and the API from one pool (`MaxRequestWorkers`, 150 in the image's default configuration), and a
`POST /messages` holds a process until the gateway answers. `load:app` is the alert for it.

Tests: `tests/Integration/ApiRateLimitHttpTest.php`, `tests/Integration/HealthWatchdogLoadTest.php`,
`tests/Unit/HealthWatchdogTest.php`.
