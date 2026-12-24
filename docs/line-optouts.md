# Per-line opt-out — "11" / "12" (#38)

A recipient who texts **11** to a line stops receiving messages from **that line**; **12** re-subscribes.
Other lines are unaffected. This is the operator convention for promotional SMS in Iran, and it is how
Vesal's `MOPreparationJob` (`check11And12MOMessage`) and its internal blacklist behave.

A line an admin marks «عبور از لیست سیاه داخلی» on /numbers.php (`ellsms_numbers.bypass_optouts`, Vesal's
`internalBlackList`) skips this list entirely — `line_optout_filter()` returns nothing for it. See docs/numbers.md.

## How it works

| Piece | Where |
|---|---|
| Keyword handling for every new inbound message (both inbound stores — backend `inbound_message` and gateway `ellsms_inbound_messages`) | `line_optout_process_inbound()`, called from `run_autoreply_pass()` |
| Who opted out of which line | `ellsms_line_optouts` (UNIQUE `originator, mobile`) |
| Idempotency + history (one row per keyword message) | `ellsms_line_optout_events` (PK `inbound_message_id`) |
| Send-time filter — direct, scheduled, auto-reply, legacy URL API | `dispatch_message_raw()` |
| Send-time filter — every bulk / import / gradual job | `bulk_send_group()`; the row fails with a clear reason |
| Page | `/contacts/optouts` (`public/line-optouts.php`) |

A locally opted-out recipient never reaches the provider and is never charged: callers settle only the
recipients the provider accepted, and a skipped bulk row is failed before any request. A keyword
message is applied once even if seen twice. ELLSMS's own confirmation SMS is **off by default for
all gateways**. Enabling it sends the confirmation from the same line through `system_sms_send()`
(a platform notice, not a paid customer message), provided the global permission is on and the
provider is not configured to send the confirmation itself.

Keywords are matched after normalization: Persian/Arabic digits → Latin, whitespace and ZWNJ removed,
lower-cased — so "۱۱", " 11 " and "١١" all count, while "111" or "سلام 11" do not.

## ELLSMS's own confirmation per receiving gateway

Platform Admin → «درگاه‌های پیامک» → gateway → card «تأیید لغو / دریافت مجدد (۱۱ / ۱۲)» →
«سامانه پیامک تأیید ۱۱ / ۱۲ بفرستد» → «ذخیره تنظیم سامانه» (`do=optout_system_confirm_save`).
The setting is `ellsms_sms_gateways.optout_confirm_by_ellsms`, default **0** for existing and new
HTTP/SMPP gateways. The receiving gateway is identified exactly as for provider confirmations below:
the recorded inbound gateway, otherwise the sender-line gateway. Unknown gateway, missing migration,
or an unreadable setting means no ELLSMS confirmation. The decision is read fresh per keyword;
normal SMS routing is unchanged. The global `line_optout_confirm` setting remains a master permission.

| ELLSMS switch | Provider confirms itself | ELLSMS sends | Existing provider-billing path |
|---|---|---|---|
| off | off | no | no |
| on | off | yes, only if global permission is on | no |
| either | on | no | unchanged (provider's confirmation) |

Non-keywords, local opt-out/opt-in on non-delegated gateways, duplicate claims, OTP exemptions, other auto-replies, billing, limits and both confirmation switches are unchanged. Provider-managed opt-outs and report visibility are described below. This doesn't disable automatic
messages a provider sends outside ELLSMS. No new API or environment variable. Migration:
`db/migrations/2026_12_31_gateway_system_optout_confirm.sql` (additive, rerun-safe).

## Gateways that send the confirmation themselves («تأیید لغو / دریافت مجدد»)

Some gateways answer an incoming 11 or 12 with a confirmation SMS of their own and bill it. For those,
the line's customer pays for that SMS and it is counted in administrator SMS reports only.

**Switching it on** — Platform Admin → «درگاه‌های پیامک» → (gateway) → card «تأیید لغو / دریافت مجدد (۱۱ / ۱۲)»
(`do=optout_confirm_save`):

| Field | Column on `ellsms_sms_gateways` | Default |
|---|---|---|
| «درگاه خودش پیامک تأیید می‌فرستد» | `optout_confirm_by_gateway` | **off** |
| «تعداد پارت پیامک تأیید» | `optout_confirm_parts` (1, 2 or 3) | 1 |

The gateway that counts is the one the message was received through
(`ellsms_inbound_messages.gateway_id`), else the one the line sends through
(`sms_gateway_id_for_sender()`). A change reaches the worker within `SMS_GATEWAY_VERSION_CHECK_SECONDS`.
Messages handled while the option was off are never charged later. `line_optout_enabled` must be on: with
it off, keyword messages are not looked at at all.

While it is on, for every 11 / 12 (`line_optout_charge_record()`, `app/LineOptoutCharges.php`):

- ELLSMS sends **no** confirmation of its own for that message, whatever `line_optout_confirm` says, and delegates new `11` blocks to the provider: no new row in `ellsms_line_optouts`. Enable this only where the provider actually enforces opt-outs. A `12` still clears an existing local entry for the same line/recipient so prior opt-outs do not block an explicit resubscription. Existing local entries are not mass-deleted.
- **Price** = the payer's own Persian SMS price for that line and recipient (the same
  `sms_pricing_price_messages()` a send uses, reseller chain included) × the configured parts.
- **Repeats are charged**: the gateway answers each one. One inbound message is charged once
  (PK `inbound_message_id`, ledger key `line_optout:<inbound id>`).
- **Ledger**: an `sms_debit` with `reference_type = line_optout`, shown in «تاریخچه مالی» as «بابت لغو پیامک
  (۱۱)» or «بابت دریافت مجدد پیامک (۱۲)». Being an `sms_debit`, it is part of every SMS cost total and of
  the reseller profit.
- **Reports**: one `ellsms_message_attempts` row (`reference_type = line_optout`, `send_channel = optout`,
  `parts` as configured, no provider id, so it is never polled for delivery and stays «ارسال‌شده»).
  «گزارش ارسال» lists it under the tab «تأیید لغو / دریافت مجدد» for platform administrators only; admin dashboard, status, operator, analytics, daily/monthly reports and CSV count its message and parts. Customers cannot retrieve the per-message record through direct links, API, mobile, exports or SMS summaries. Its new text is the expected provider template below, not a received payload or proof of delivery. Previous generated CSVs need regeneration for non-admin download; files are not deleted by the change. Financial ledger and actual debits remain visible as before; no plan quota change.

**No credit.** Provider-managed 11/12 is independent of credit and the local confirmation switch. The charge stays `pending` («بدهی معوق»), the
balance never goes negative, and `line_optout_charges_collect()` takes it as soon as the account has
enough credit again, whatever raised it; the `worker` container looks every 15 seconds or so. The
amount is the price at the time the message arrived. The customer sees the debt/charges in financial history; the per-message table on «لغو عضویت (۱۱)» is admin only.

### Who pays

| Line | Payer |
|---|---|
| used by its owner only | the owner (`assigned_user_id`, else the only account whose own line it is) |
| used by several customers: shared (`ellsms_number_shares`), a shared-service / shared-OTP pool line, an organization's line, or one with no owner | the customer who **last messaged that recipient** from the line within `line_optout_shared_days` (default 7, max 90), else the owner |
| the same, for a **12** | whoever paid that recipient's last 11, else as above |
| nobody found | the platform: a `no_payer` row, no charge and no report row |

`line_optout_shared_days` is on the page's admin settings; `0` means always the owner. The last sender is
remembered per (line, recipient) in `ellsms_line_last_senders` by `line_optout_remember_sender()` on every
accepted send (direct, API, scheduled, bulk) from such a line, only while some gateway has the option on;
so right after switching it on, recipients messaged before that fall to the owner. A message sent through
the shared sending service is priced from that service's own price row. A platform admin's account is
never charged (`free`), and an account with no price for the recipient is not charged either (`unpriced`,
logged as `line_optout.charge_unpriced`).

The provider enforces the opt-out for the whole line, whoever paid. Local opt-out remains active for gateways not configured to manage it. The per-message charge table («هزینه‌ی پیامک تأیید لغو / دریافت مجدد») is visible only to platform administrators.

Migration: `db/migrations/2026_12_30_gateway_optout_confirm.sql` (the two columns,
`ellsms_line_optout_charges`, `ellsms_line_last_senders`). Until it runs the option is off. No API route
and no `.env` variable.

## Settings (admin, on the page)

| Setting | Default |
|---|---|
| `line_optout_enabled` | `1` |
| `line_optout_stop_keywords` / `line_optout_start_keywords` | `11` / `12` (comma lists) |
| `line_optout_confirm` | `1` — global permission; per-gateway ELLSMS confirmation still defaults off |
| `line_optout_stop_text` / `line_optout_start_text` | Persian defaults below; `{line}` is the actual sending line, with its original digits |
| `line_optout_shared_days` | `7` — who pays for a gateway's confirmation on a shared line (above); `0` = always the owner |
| `line_optout_exempt_types` | `otp` — message types always sent, even to an opted-out number |

### Confirmation templates

Migration `db/migrations/2027_01_01_line_optout_confirmation_texts.sql` installs exactly these two admin-requested templates; the 12 token is substituted from the actual line. Historical attempts and charges are not rewritten.

**11**
```
مشترک گرامی
عضویت شما لغو گردید.
فعالسازی مجدد ارسال عدد 12
```

**12**
```
مشترک گرامی
شماره شما به لیست باشگاه مشتریان {line} اضافه شد
```

ELLSMS uses the saved templates (blank falls back to default); for provider-managed confirmations this is the expected text in the admin report, not a claim that ELLSMS has received the gateway's actual message content.

## Who can do what

A customer sees the opt-outs of the lines they may send from, read-only: re-opening a number that
asked to stop is for the recipient ("12") or a platform admin. A platform admin sees every line, can add
or remove an opt-out by hand (audited as `line_optout.admin_add` / `line_optout.admin_remove`), and
edits the settings.

Tests: `tests/Integration/LineOptoutsTest.php`, `tests/Integration/LineOptoutChargesTest.php`, `tests/Integration/LineOptoutsHttpTest.php`, `tests/Integration/GatewayAdminHttpTest.php`, `tests/Unit/LineOptoutSystemConfirmTest.php`.

Related: the panel adds «لغو۱۱» to the end of messages (per user, set by the admin, default on) so recipients know how to
opt out — `docs/optout-suffix.md`.
