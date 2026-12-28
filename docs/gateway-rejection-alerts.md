# Gateway rejection alerts (هشدار رد پیام توسط درگاه)

When a gateway answers a send and turns down **even one** recipient, the platform admin gets a
Telegram message right away — for example a provider refusing every request with HTTP 428
`{"message":"IpNotValid"}` (shown in the message detail as «[BackendPermanentFailure] گیت‌وی همه‌ی
مقصدها را رد کرد»). Before this, such a failure was only visible in the send report.

Code: `app/Sms/GatewayRejectionAlert.php`, called from `dispatch_gateway_result()` (`app/backend.php`),
the one place every gateway send ends — direct sends, schedules, API sends, auto-reply, system SMS
that go through `dispatch_message_raw()`, and every bulk item (p2p, smart, gradual, large imports).
The API queue's workers send through their own path and call it from `api_dispatch_work()`
(`app/ApiDispatchWorker.php`), so a refusal there raises the same alert.

## What counts as a rejection

A recipient that is not in the gateway's `sent` list after the provider was reached:

- a per-recipient refusal (the provider's code in `rejected[recipient]`), or
- the whole request refused with a non-retryable status (4xx such as 428, an error body…), keyed by
  the provider's error code or, when it gave none, the classified error (`BackendPermanentFailure`,
  `BackendRejected`, `BackendUnauthorized`, …).

Not counted: requests that never reached the provider (connection refused, timeout before an answer,
HTTP 429, `not_sent` / `not_sent_destinations` such as an SMPP session dropping). Those are covered by
provider health (`docs/provider-health-model.md`) and the bulk send alerts (`docs/alerting.md`).

## How it is sent

Through the shared incident subsystem (`app/Alerting/AlertManager.php`, `docs/alerting.md`), so it
goes to the admin Telegram chat (`TELEGRAM_BOT_TOKEN` / `TELEGRAM_CHAT_ID`, or their settings
override) and to the alert e-mail when one is set, and appears in **Platform Admin → هشدارها**.

- **Key:** `gateway_rejected:<gateway_id>:<code>` — one incident per gateway and error code. The code
  is reduced to `[A-Za-z0-9_.-]`, at most 40 characters (`rejected` when empty).
- **Severity:** `critical`. The first rejection pages immediately; while rejections continue the
  incident repeats every `ALERT_REPEAT_SECONDS_CRITICAL` (default 5 minutes) with the latest details,
  instead of one message per rejected recipient — a 30,000-row bulk job hitting a blocked IP sends a
  handful of messages, not 30,000. A worker process refreshes the same incident at most once per 30
  seconds.
- **Acknowledge** on the alerts page stops the repeats while you work on it.
- **Recovery:** the next send that the same gateway accepts in full (it accepted recipients and
  rejected none) resolves its open rejection incidents and sends a ✅ recovery message, so the next
  rejection pages again. Open incident keys are cached per process for 60 seconds, so a successful
  send costs no extra query.

Message text (Persian): gateway name/code/id, how many of the send's recipients were rejected, error
code, the provider's error detail (e.g. `IpNotValid`), HTTP status, the sending user and sender line,
and a pointer to «گزارش وضعیت‌ها» → message detail for the full provider response.

## Settings

| Setting | Default | Effect |
|---|---|---|
| `GATEWAY_REJECTION_ALERTS` (`.env`, or `ellsms_settings` row of the same key, which wins) | `1` | `0` switches these alerts off. |
| `ALERT_REPEAT_SECONDS_CRITICAL` | `300` | Repeat interval while rejections continue (shared with every critical alert). |

No migration: it uses the existing `ellsms_alert_incidents` / `ellsms_alert_dispatch_log` tables
(`docs/alerting.md`). No cron job or worker — it runs inline with the send. Metric:
`gateway.rejection_alert` (one per incident refresh). Never throws: a failure to alert is logged
(`gateway.rejection_alert_failed`) and the send continues.

Tests: `tests/Unit/GatewayRejectionAlertTest.php`.
