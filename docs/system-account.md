# System account («حساب پیامک سامانه»)

The platform's own SMS — sign-in codes and low-credit alerts — are sent and paid for by one internal
account, **«حساب سامانه» (id 0)**, not by the customer they go to. It has its own credit, its own line and
its own tab in the sent-messages report.

Code: `app/SystemAccount.php`, page `public/system-account.php`. Migration:
`db/migrations/2027_01_09_system_message_users.sql` (who each message was for). No API route, no cron job.

## What it is

Id 0 is virtual: it has no `user_` row and nobody can sign in as it. The panel shows it with the username
**`notification`** and the name **«حساب سامانه»**; no account can be created with that username. It has

| Part | Where |
|---|---|
| Credit | its wallet: `ellsms_wallet_accounts.user_id = 0`, with the ordinary ledger (`ellsms_wallet_transactions`) |
| Line | setting `system_sms_originator`; while it is empty, «خط ارسال‌کننده‌ی پیش‌فرض» (`default_originator`) |
| Price | the general tariff, like a customer without a tariff of its own |

| Message | Sent by | Channel | Ledger reference |
|---|---|---|---|
| Sign-in code (two-step sign-in) | `send_2fa_code()` | `login` | `login_code` |
| Mobile-change code ([change-mobile.md](change-mobile.md)) | `mobile_change_start()` | `login` | `mobile_change` |
| Low-credit alert | `low_credit_alert_send_sms()` ([low-credit-alerts.md](low-credit-alerts.md)) | `alert` | `low_credit_alert` |

Both go through `system_account_send()`. The customer pays nothing and nothing counts in its plan quota.
Registration codes, ticket notices and «۱۱» / «۱۲» confirmations are not part of this account and work as
before.

## The page: «قیمت‌گذاری و مالی» → «حساب پیامک سامانه»

`/admin/system-account`, platform admins only:

- **شارژ حساب** — «افزایش» / «کاهش» in Rial with an optional description. Same path as «مدیریت اعتبار»
  (`wallet_manual_adjustment()`): a `manual_credit` / `manual_debit` ledger row, `system_account.credit` in the
  audit log, and a repeated submit applies once.
- **خط ارسال** — its own line; empty = the default line. Audited as `system_account.line`. The line needs an
  active gateway, like any other. Workers follow a change without a restart.
- Credit, the line in use, this Jalali month's messages and cost per kind, and the last 15 ledger rows, with
  links to the report tab and to the full «تاریخچه مالی» (user `notification`).

A warning is shown while there is no line, no price for it, or not enough credit for one message.

## When it cannot pay

Credit below the price of the message, or no price configured for the line:

- a **sign-in or mobile-change code is still sent**, free of charge — an empty wallet must never lock everyone out;
- a **low-credit alert is not sent by SMS**; the customer still gets the panel notice and the email (if on);
- the admins get one alert (`system_account:credit`, [alerting.md](alerting.md)). It closes by itself after
  the next message that is paid for.

**After installing this, charge the account once**: it starts at zero, so no alert SMS goes out until then.

## The line belongs to nobody else

A line set here cannot be assigned, shared or bulk-added to a customer («شماره‌ها»), set as a user's line
(«کاربران»), or put on sale («فروش شماره»). The other way round, a line that a customer or organization
has, that is shared, or that is for sale is refused here. `is_system_line()` treats it like the default line:
it is never a customer's sender.

## In the users list

«مدیریت» → «کاربران» shows it as the first row, with its line and credit. It cannot be edited, disabled or
signed in to there; its icons open «حساب پیامک سامانه» and its sent messages.

## In the reports

An admin picks it as «notification — حساب سامانه» in the customer filter of «گزارش ارسال» (its CSV download
too), «گزارش اپراتورها» and «گزارش وضعیت‌ها». In a URL that is `user_id=notification`; `user_id=0` means every
customer (`report_user_filter()`). «گزارش تعداد پیام‌های ارسالی» has a row for it, counted in the totals, so they
agree with the operator report.

**«گزارش ارسال» → tab «پیامک‌های سامانه»** (`/reports.php?type=system`), platform admins only: every sign-in
code and low-credit alert and nothing else; they are no longer in «عادی / API» or «منشی پیامک». It holds

- messages of this account (user `notification`);
- codes and alerts **sent before it existed**, which are recorded under the customer's own account
  (`send_channel` `login` / `alert`);
- old sign-in codes in the legacy `outbound_message` table, known by their fixed text
  (`LOGIN_CODE_TEXT_PREFIX`).

**Who it was for.** The sender stays `notification`; under it an admin sees «برای <username>» — in «گزارش ارسال»,
its message detail («برای کاربر», a link to the user's page), the CSV download, «آخرین پیامک‌ها» on the dashboard
and the Android app. For a low-credit alert that is the organization's owner. `system_account_send()` stores it
in `ellsms_system_message_users` (attempt id → user id). A message sent before that table existed is matched by
the recipient's mobile instead; when several accounts have that mobile, all of them are named («ali / reza»).

With «نام مشتری» chosen, the messages of account 0 are matched the same way. The CSV download holds the same
messages as the tab.

Customers never see these messages ([status-report.md](status-report.md), «Messages only admins see»).

The account is left out of the money section of the daily report and of the price-change usage profile: its
charge and spending are not customers' money.

## What the gateway sees

Some gateways, and the old backend API (`SMS_GATEWAY_TRANSPORT=0`), take a `sender_user_id` and may refuse an
id they have no user for. The request therefore carries the id of the user the message is about (the one
signing in, or the organization's owner), as it did before this account existed (`provider_sender_id`).
Everything ELLSMS records — message, ledger, report — is under id 0. On the old backend its own
`outbound_message` row is under that user; the tab finds sign-in codes there by their text.

## Tests

`tests/Integration/SharedOtpTest.php` (sending, charging, no credit, the sender id a gateway sees, who it
was for),
`SystemAccountHttpTest.php` (the page, the line rule), `PlatformMessagesHttpTest.php` (the tab, the export, the
customer filter, the counts, the users list).
