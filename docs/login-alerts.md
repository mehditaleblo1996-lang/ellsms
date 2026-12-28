# Sign-in alerts (اعلان ورود به پنل)

Every successful sign-in sends one short Telegram message to the admin alert chat: username (and
name), IP and Tehran time.

```
🔑 ورود به پنل
ali (علی رضایی) — 203.0.113.7 — ۱۴:۳۵
```

Covered: password, SMS code and Google Authenticator sign-ins to the panel, of customers, resellers and
admins alike, and sign-ins to the Android app (marked «اپ موبایل»). Not covered: failed attempts, the app
opening a panel page while already signed in, and an admin or reseller entering a customer's panel (that
is in the audit log).

## How it works

Sign-ins are already written to `ellsms_audit_log` with their IP. The scheduler job `login-alerts`
(`cron/login-alerts.php`, every minute) reads the new ones past a cursor and sends them
(`app/LoginAlerts.php`). Signing in therefore never waits for Telegram, and the message arrives up to
about a minute later.

- Sign-ins of the same minute share one message, 20 at most; up to 5 messages a run, the rest at the
  next run.
- When Telegram does not take a message, the same sign-ins are sent at the next run. It is not a failed
  scheduler job, only a log line (`login_alerts.telegram_failed`).
- The first run, and any time the alert is off or Telegram is not set up, only moves the cursor: switching
  it on never sends old sign-ins.

## Settings

| Setting | Default | Effect |
|---|---|---|
| «ارسال اعلان ورود» on `/admin/alerts` (`login_alerts_enabled`) | on | wins over the `.env` value |
| `LOGIN_ALERTS` (`.env`) | `1` | `0` switches it off until an admin switches it on in the panel |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` | — | the bot and chat of every admin alert |

**The IP.** Behind a reverse proxy the visitor's address is known only when `TRUSTED_PROXY_IPS` names the
proxy (`docs/production-hardening.md`); otherwise every message shows the proxy's own address.

No migration and no API route. Tests: `tests/Integration/LoginAlertsTest.php`.
