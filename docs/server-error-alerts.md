# Error-500 summaries on Telegram (خلاصه‌ی خطاهای ۵۰۰)

When a page or an API request ends in a 500, the admin's alert chat gets a **summary**, never one message
per error.

- Code: `app/ServerErrors.php`; sent by the `health-watchdog` container.
- No migration, no API route, no customer page.
- Setting: `SERVER_ERRORS_SUMMARY_SECONDS` (600). Off switch: `errors` in `HEALTH_WATCHDOG_DISABLED_CHECKS`.

## How it works

1. A request that ends in a 500, or whose page broke off on an uncaught error, adds one line to
   `storage/server-errors/spool.jsonl`: time, address without its query string, the last logged error, its
   place in the code and the request id («کد پیگیری», also shown on the error page). A file and not a table,
   because a database outage is the most common cause of many 500s.
2. The watchdog empties the file every minute and groups the errors by the place in the code.
3. One message goes out with the total, the five most important kinds (🆕 new, 🔁 already reported), how
   often each happened, where, on which page, and the request id of the last one.

## How often

- The first error is told within a minute.
- After that at most one message per `SERVER_ERRORS_SUMMARY_SECONDS`, with everything since the last one.
- While only already reported errors go on, the wait doubles each time, up to an hour. A kind not seen for a
  day counts as new and brings it back to `SERVER_ERRORS_SUMMARY_SECONDS`.

Numbers of five or more digits (phone numbers, codes), passwords and tokens are masked before the line is
written. The full error is in `storage/logs`, found by the request id. The file stops growing at 2 MB until
the watchdog has read it, so in an extreme flood the count is a lower bound. Errors of background workers
are not included; they have their own alerts ([system-status.md](system-status.md)), and so does the share of
failing API answers (`load:*`, [api-traffic-and-pressure.md](api-traffic-and-pressure.md)).

Tests: `tests/Unit/ServerErrorsTest.php`.
