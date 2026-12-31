# Usage detail (ریز مصرف)

**«مالی» → «ریز مصرف»** (`/billing/usage`, `public/usage.php`; also linked from the summary on «خرید
اعتبار»): what an account's credit was spent on in one Jalali month, and every movement of its balance
that month. A customer sees only its own account; a platform admin enters a username or id. The page
opens with the «تاریخچه مالی» menu (a role that closes that menu closes this page too).

Code: `app/UsageReport.php`, `public/usage.php`, `public/assets/css/usage.css`. Migration:
`db/migrations/2027_01_10_usage_months.sql` (the page works, slower, before it is applied). No API route,
no cron job, no setting.

## The month

The page opens on the current Jalali month (Tehran time), which starts from zero by itself on the 1st:
a month is the ledger between its first and last day, nothing is reset or deleted. Earlier months are
opened with «ماه قبل», the month and year boxes, or the «ماه‌های قبل» table.

## Tab «ریز مصرف»

Everything is read from the wallet ledger (`ellsms_wallet_transactions`), so it agrees with
[«تاریخچه مالی»](financial-log.md) and [«صورت‌حساب ماهانه»](statement.md). Net = charged − refunded.

| Service | Ledger rows |
|---|---|
| پیامک | `sms_debit` of every SMS send type, less `delivery_refund` and the `refund` of an API send found not sent |
| تلگرام | `telegram_campaign` (messages) and `telegram_lookup` (numbers checked; charged, but not counted as messages) |
| خرید و تمدید شماره | `number_purchase`, `number_renewal`, less `number_refund` |
| پیام صوتی | `voice_message` (answered calls), `voice_tts` |
| هوش مصنوعی | `ai_debit`; the SMS that carries the answer is under پیامک |
| پیام‌رسان بله | Bale gateway sends (`bale_send`, less their `refund`) and sends whose ledger metadata has `channel = bale`. An API send that went partly through Bale is one charge and stays under پیامک |
| واتس‌اپ | `whatsapp_campaign` (one row per message). Hidden where the WhatsApp service is not installed or not enabled for the account |

- Each service opens to its sources (group sends, direct, API, scheduled, auto-reply, …) with count,
  charged, refunded and net. SMS and numbers are always listed, Telegram and WhatsApp also for accounts that
  have the service, the rest once used.
- Counts are of messages that were **charged**, not of SMS parts; free messages have no ledger row. LBA
  sends show «—»: the ledger does not say how many messages a charge covered.
- A refund counts in the month it was paid back, so an old message can lower a later month.
- Credit bought, transfers, admin adjustments and reseller income are not usage; they are in the other tab.
- «مصرف روزانه» is each day's charges (before refunds), stacked by service, with the same figures as a table.
- «ماه‌های قبل» lists the last 12 months per service, no older than the account's first ledger entry. It loads
  separately (`?_part=history`, `app/LazyParts.php`). A closed month's summary is stored in
  `ellsms_usage_months` the first time it is needed, from a day after the month's end; the ledger is
  append-only, so it never goes stale. Deleting rows from that table is safe: they are computed again.
- Months before the switch to Rial ([rial-currency.md](rial-currency.md)) are in the unit of their time.

**Adding a service:** a line in `usage_services()`, its reference types in `usage_sources()`, and, if its
ledger rows are per message, `USAGE_GROUPED_SENDS`. If past months already hold such charges, empty
`ellsms_usage_months`.

## Tab «گردش حساب»

Opening balance, added, taken, and the closing (or current) balance, then every movement, newest first,
filtered by «همه / اضافه‌شده‌ها / کم‌شده‌ها», with a link to the month's statement and PDF.

- A group send, Telegram or WhatsApp campaign is one row, with only this month's part of a send that ran over
  midnight of the 1st, so the rows add up to the month's totals.
- Returned reservations are not listed: a send first holds its worst-case cost and the unspent part
  comes back, which is not income. The row's «موجودی پس از آن» is the balance after that return. Money
  held by sends still running at either end of the month is shown as «رزرو ارسال‌های در جریان».

## Speed

Every query is bounded by account and month through the `(user_id, created_at)` index. On an account with
one million ledger rows in 100 days, on a developer machine: about 1 s per tab, about 8 s for the first
opening of the archive, half a second after that.

Tests: `tests/Integration/UsageReportTest.php`, `tests/Integration/UsageReportHttpTest.php`.
