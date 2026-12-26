# Low-credit alerts (هشدار اعتبار کم)

A customer whose credit drops below a limit is told by SMS and/or email, and with a panel notification
(`credit.low`). The platform has one default limit; a platform admin can give any customer its own
limit or switch the alert off for it.

## Which limit applies

Each organization is in one mode (`low_credit_mode()`, `app/LowCreditAlerts.php`):

| Mode | UI name | Limit and channels |
|---|---|---|
| `default` | «پیش‌فرض سامانه» | the platform default; also every organization that never saved a setting |
| `custom` | «آستانه‌ی اختصاصی» | its own, in Rial (more than zero) |
| `off` | «خاموش» | no alert |

The default and each custom limit can also have a **step** («تکرار هشدار», below).

The default **is off until an admin saves it switched on**; its prefilled limit is 500,000 Rial, by SMS.
It reaches only customers in use: an active organization whose owner has panel access and is not a
platform admin, with a wallet transaction in the last 30 days (`LOW_CREDIT_DEFAULT_ACTIVE_DAYS`).
Without that rule, switching it on would send an SMS to every abandoned zero-balance account. A custom
limit has no such condition.

## Where it is set

- **Default:** «هشدارها» (`/admin/alerts`), card «هشدار اعتبار کم مشتری‌ها» — on/off, limit, step, SMS, email.
  The card shows how many customers are in each mode and how many the default covers that are below the
  saved limit now, i.e. who is alerted when it is switched on.
- **One customer (admin):** «کاربران» → the customer → tab «هشدار اعتبار» (`/users.php?edit=<id>`).
- **The customer itself:** «پروفایل» → tab «هشدار اعتبار» (`/profile.php`), with `settings.manage`.

Both customer forms are `app/views/low_credit_form.php`, saved by `profile_notifications_save()`; the step
fields, which list the amounts that will alert while you type, are `app/views/low_credit_step_fields.php`. The
alert mobile and email apply in the default mode too; empty means the owner's.

The limit in force also colours the credit box in the panel's top bar and the mobile app
(`profile_credit_level_for()`).

## When it is sent

Balance = the `available_balance` of the organization's wallet accounts. The `worker` container checks
every `LOW_CREDIT_ALERT_CHECK_SECONDS`; `make low-credit-alerts` and `make low-credit-alerts-dry-run` run
the same pass by hand.

- **Without a step** («بدون پله»): at most one alert per `LOW_CREDIT_ALERT_PERIOD_HOURS`, and
  `LOW_CREDIT_ALERT_MAX_COUNT` in all while the balance stays low.
- **With a step:** one alert each time the balance falls below another level, and no reminder in between
  (next section).
- A balance back at or above the limit re-arms the alert. So does changing the customer's mode, its own
  limit or its step; saving the form unchanged does not.
- Each alert is claimed with one conditional `UPDATE` before it is sent, so concurrent runs never
  double-send.

### Steps («تکرار هشدار»)

| Choice | Field | Example: limit 20,000,000 |
|---|---|---|
| «بدون پله» (`none`) | — | below 20m, then the timed reminders |
| «با هر مبلغ ثابت کاهش» (`amount`) | Rial | 5,000,000 → alerts below 20m, 15m, 10m and 5m |
| «با هر درصد کاهش از حد هشدار» (`percent`) | 5–99, of the **limit** | 25 → the same four levels |

- The first level is always the limit, the last is the lowest one above zero. A step must be smaller than
  the limit and may give at most 20 levels (`LOW_CREDIT_MAX_LEVELS`), because each alert is a paid SMS.
- A balance that crosses several levels between two checks gets one alert, for the lowest.
- `low_credit_alert_level` holds the lowest level already alerted. A top-up of a full step or more above it
  re-arms the levels in between; a smaller one does not, so a balance moving around one level alerts once.
- `{threshold}` in the SMS text and the limit in the Telegram notice are the level crossed.
- Changing the platform default does not re-arm customers already alerted. Giving it its first step sends
  one alert to every covered customer that is below the limit then.

## The SMS is the customer's own send

`low_credit_alert_send_sms()` sends it through `dispatch_message()` in the name of the organization's
owner, from the system line (`default_originator`, «تنظیمات» → «خط ارسال‌کننده‌ی پیش‌فرض»), which is granted
for that one call only. So it is:

- charged to the owner's credit at the customer's own price, and refunded by delivery-based billing like
  any other message — «هشدار اعتبار کم» in the financial log (`reference_type = low_credit_alert`);
- recorded as a sent message (`send_channel = alert`, «هشدار اعتبار کم») that **only platform admins see**
  in the message reports, counts and CSV (`docs/status-report.md`, «Messages only admins see»). The customer
  sees its cost in «تاریخچه مالی» and the monthly statement;
- counted in the plan's message quota.

**When it cannot be paid for** — credit below the price of the SMS, no price configured, quota used up —
no SMS goes out; the panel notice and the email (if on) still do, and the attempt counts as one of the
alerts. Keep the limit well above the price of one SMS. A platform admin's own organization is not
charged. The worker reads the line fresh, so changing it needs no restart. The line needs an active gateway.

## Telegram notice to the admins

After each pass that alerted someone, one message goes to the same Telegram chat as the system alerts
(`telegram_chat_id`): each customer's name and username, credit, limit, and whether the SMS went out, with
a link to the customer when there is only one. At most 25 customers are named, the rest are counted. It
follows the customer's alert, so it obeys the same period and cap. Nothing is sent while the bot is not
configured; a failed Telegram message is logged (`low_credit_alert.telegram_failed`) and not retried.

## Settings

| Where | Name | Default |
|---|---|---|
| `ellsms_settings` | `low_credit_default_enabled` | off |
| | `low_credit_default_threshold` (Rial) | 500000 |
| | `low_credit_default_sms` / `low_credit_default_email` | on / off |
| | `low_credit_default_step_type` (`none` / `amount` / `percent`) and `low_credit_default_step_value` | `none` / 0 |
| | `low_credit_alert_template` — `{name}`, `{credit}`, `{threshold}` | «اعتبار شما {credit} ریال میباشد و رو به اتمام است.» and «داتیس رایان» on the next line |
| | `low_credit_alert_notify_admins` = `1` also tells the platform admins | off |
| `.env` | `LOW_CREDIT_ALERT_CHECK_SECONDS` (0 = the worker never checks) | 300 |
| | `LOW_CREDIT_ALERT_PERIOD_HOURS` (without a step) | 24 |
| | `LOW_CREDIT_ALERT_MAX_COUNT` (without a step) | 3 |

## Data

`ellsms_organization_notification_preferences`: `low_credit_use_default`, `low_credit_alert_enabled`,
`low_credit_threshold`, `low_credit_step_type` / `low_credit_step_value`, the channels and recipients, and
the sender's `last_low_credit_alert_at` / `low_credit_alert_count` / `low_credit_alert_level`. Migrations: `2026_08_12_customer_profile.sql` (table),
`2026_09_29_low_credit_alerts.sql` (bookkeeping), `2026_12_26_low_credit_default.sql`
(`low_credit_use_default`). The last one keeps every saved choice, including «off»; only rows switched on
with a zero limit, which could never alert, move to the default. `2027_01_02_low_credit_steps.sql` adds the
step columns; every existing limit starts without a step. **Run it before the new code**: the check and the
forms read these columns.

No API route. Tests: `tests/Integration/LowCreditAlertsTest.php`, `CustomerProfileHttpTest.php`.
