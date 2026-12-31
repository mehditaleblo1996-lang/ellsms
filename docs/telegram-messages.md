# Telegram messages to the admin: look, and deploy notices

Every message the bot posts to the admin / support chat has one look, and every `./deploy.sh` reports
itself there. This page covers both. *When* an alert is raised is in
[`alerting.md`](alerting.md), [`health-watchdog.md`](health-watchdog.md),
[`gateway-rejection-alerts.md`](gateway-rejection-alerts.md) and [`daily-report.md`](daily-report.md).

## The look

`app/TelegramCards.php` builds and posts all of them (HTML `sendMessage`):

- a bold title with its icon, then a divider;
- «label: value» lines: short values bold, codes / line numbers / usernames tap-to-copy;
- free text (a customer's message, an alert's explanation) as a quote, folded when it is long;
- the time in Tehran as «چهارشنبه ۲ دی ۱۴۰۵ · ۱۴:۳۵»;
- a button to the page where the matter is handled.

| Message | Icon | Button |
|---|---|---|
| Alert (`AlertManager`) | ⚠️ / ⛔ / 🚨 and a severity bar 🟨⬜⬜ هشدار، 🟧🟧⬜ بحرانی، 🟥🟥🟥 اضطراری; a repeat says «هنوز برقرار است», an escalation «شدیدتر شد», with the time since the start and the occurrence count | «🔎 دیدن و تأیید در پنل» |
| Alert fixed | ✅ with «مدت مشکل» | the same |
| Files changed outside a deploy, error-500 summaries | plain report, server name ([file-integrity.md](file-integrity.md), [server-error-alerts.md](server-error-alerts.md)) | — |
| Infrastructure watchdog | the same icons and severity bar, server name | «✋ دیدم، دیگر تکرار نکن» |
| Low delivery rate of a gateway | ⚠️ | «📡 درگاه‌ها» |
| Ticket, reply to a ticket | 🎫 / 💬 | «💬 باز کردن و پاسخ» |
| «تماس با ما» form | 📨 | — |
| P2P send waiting for confirmation | ⏳ / ⚠️ | «📂 باز کردن و تأیید» |
| Billing mismatch of a bulk send | ⚠️ | «🧾 بررسی ارسال» |
| Notification-center events with the Telegram channel on | 🔔 / ✅ / ⚠️ / ⛔ by severity | «🔗 مشاهده در پنل» (events for admins) |
| Daily report | 📊 | «🔔 حادثه‌ها و تنظیم گزارش» |
| Deploy | 🚀 / ✅ / 🟡 / ❌ | «🔍 تغییرها در گیت‌هاب»، «🌐 باز کردن سایت» |

Rules for a new message:

- Write plain text («title», newline, «label: value» lines) and call `telegram_send_message($text,
  ['links' => ['label' => '/page.php']])`, or build `telegram_card()` and call `telegram_send_html_to()`.
  Never build HTML from customer text yourself: these functions escape it.
- A link button needs a public `APP_URL` (http/https and a host name with a dot); otherwise it is left out.
- If Telegram answers 400 because of the formatting or a button, the same message is sent once more as
  plain text with the links written out, so a formatting mistake never loses an alert.
- Plain texts and alert explanations are cut at 3500 characters (Telegram's limit is 4096).

## Deploy notices

`deploy.sh` posts through `cron/deploy-notify.php` (`app/DeployNotice.php`), run inside the app container:

1. **🚀 دیپلوی شروع شد** — silent, once it is known what the deploy will do.
2. The result, as an answer to the first message:
   - **✅ دیپلوی با موفقیت انجام شد**;
   - **🟡 دیپلوی انجام شد، ولی N سرویس مشکل دارد** — a container is restarting, dead, unhealthy or exited
     with an error; each is listed;
   - **❌ دیپلوی ناموفق بود** — with the step that failed (pull, prebuild, premigrate, build, migrations, web, …), its exit code and
     whether the new files are already on the server. A failure before the new code is live (fetching,
     building or migrating ahead of the pull) is reported too, without a start message.

Each message carries: environment and host, branch, previous and new version, duration, files and lines
changed, what was done (image rebuild, migrations by name, worker restart), the commits with author (12
at most, then «و N کامیت دیگر»), the state of the services, who ran it (`user@host`) and when. The comparison is
with the last *successful* deploy (`.git/ellsms-deployed-rev`), so after a failure nothing is left out.
The first deploy ever has no commit list. `--plan` sends nothing.

A message that cannot be sent prints a `!!` line and never stops or fails the deploy. A deploy killed
with `kill -9` or a server that goes down mid-deploy cannot report its end: a 🚀 with no answer means that.
A server's `.git` remote URL can hold a token; only `owner/name` is taken from it.

### Settings (`.env` of that server)

| Variable | Default | Meaning |
|---|---|---|
| `DEPLOY_NOTIFY` | `1` | `0` sends no deploy messages |
| `DEPLOY_TELEGRAM_BOT_TOKEN` | empty | bot for deploy messages; empty = the bot of every other alert |
| `DEPLOY_TELEGRAM_CHAT_ID` | empty | chat for deploy messages; empty = the chat of every other alert |
| `DEPLOY_SETTLE_SECONDS` | `8` | wait after a restart before the services are checked |

Bot and chat of the other alerts are the panel settings, else `TELEGRAM_BOT_TOKEN` / `TELEGRAM_CHAT_ID`.

**Staging reports to the same chat as production, with nothing to set.** `ops/staging/sanitize.sql`
removes production's Telegram settings from the staging copy, but first keeps the bot and chat as
`deploy_telegram_bot_token` / `deploy_telegram_chat_id`, which only `cron/deploy-notify.php` reads. A
staging database restored before this existed gets them from its newest dump: `stage.sh autodeploy` runs
`ops/staging/stage.sh deploy-telegram` once. The messages say «محیط: استیجینگ». Staging's alerts, tickets
and bot commands stay off: they would mix test noise into the real alerts, and two servers cannot read
the «دیدم» presses of one bot. If production keeps the bot in its `.env` instead of the panel settings,
the database copy does not hold it: set the two variables above in staging's `.env`.

See a message without sending it:

```bash
printf 'event=success\nto=abc12345\nmode=quick\nplan=workers\n' | docker compose exec -T app php cron/deploy-notify.php --dry-run
```

No migration, no scheduler job, no API route. Tests: `tests/Unit/TelegramCardsTest.php`,
`tests/Unit/DeployScriptTest.php`.
