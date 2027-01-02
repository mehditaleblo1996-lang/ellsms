# Android app (اپلیکیشن اندروید)

A native Android app (Kotlin + Jetpack Compose, Persian, right-to-left, light and dark theme) for
every user of the panel — customers, resellers and platform admins. Its source lives in its own
repository, **`ellsms-mobile`** (README there: how to build and sign the APK). This page describes the
server side the app talks to, in this repository.

The app talks to **one fixed panel, `https://datisrayan.com`** (`BuildConfig.SERVER` in the app;
there is no address field, and a release build cannot be pointed anywhere else). Sign-in on it
follows the same host rules as a browser at that address (a reseller's own branded host is not used
by the app).

The app signs in with the **panel's own username and password** (and the account's second step,
SMS code or Google Authenticator, when it has one) — no API key, no separate account. Everything the
user can do in the panel is reachable from the app:

- **Layout**: a floating glass bottom bar — «خانه», «پیام‌ها», a raised «ارسال» button, «مالی» (balance,
  the user's finance pages as tiles, latest transactions; for platform admins also the platform's
  finance pages) and «منو» (a searchable tile grid of the user's whole panel menu). «ارسال» is a hub of
  every send type the user's menu has, with the native quick send on top. The app keeps its own
  «light aurora» glass look (the web panel's earlier theme).
- **Native screens** for what people use most: dashboard (balance, today's counts, the 7- or 30-day chart,
  latest messages and bulk sends), sending an SMS (line, numbers / phone contacts / a contact group,
  live part count, cost preview, scheduled and repeating sends), sent messages (filters, status
  counts, detail with the cost), received messages (reply, copy), scheduled sends (cancel), contacts
  (search, groups, add / edit / delete), balance and transactions, notifications, support tickets,
  signed-in devices, settings; for platform admins also the platform overview (pending registrations,
  KYC, open tickets, alerts, manual payments), «مرکز پایش API» with live charts, «مانیتورینگ صف‌ها», the
  user search with each user's profile and account actions, and the alert list ([mobile-admin](mobile-admin.md)).
- **Native sending screens** for every kind of send (details below): bulk from an Excel/CSV/TXT
  file, a contact group or a typed list — «ارسال انبوه», «نظیر به نظیر», «پیامک هوشمند», now or gradually
  — and the bulk-send report; «ارسال با کد پستی»; «ارسال منطقه‌ای»; «ارسال مکان‌محور» with the area
  drawn on a map.
- **Native credit purchase and operator report**: «خرید اعتبار» (number of SMS, packages, VAT, public revenue and total, the
  user's recent payments; the bank page itself runs inside the app, see below) and «گزارش اپراتورها»
  (per-operator share, sent, delivered and parts for a date range and line; every status for platform
  admins).
- **Every other panel page** opens inside the app («همه‌ی بخش‌های پنل» in the «بیشتر» tab lists the
  user's own menu, exactly as the sidebar shows it), already signed in, without the panel's sidebar
  and top bar. Files upload from the phone and exports download to the phone's Downloads.
- **Notifications on the phone**: every ~15 minutes (Android's minimum for background work) the app
  asks the server what is new and shows a notification for new panel notifications
  («اعلان‌ها») and new SMS received on the user's lines. Can be turned off in the app's settings.

## Security on the phone

- **HTTPS only.** The release build's network security config forbids plain HTTP and trusts only the
  phone's system certificate authorities (a user-installed CA — an interception proxy — is not
  trusted); the API client refuses a non-HTTPS address as well.
- **No password on the phone.** Only the device token is kept, in `EncryptedSharedPreferences`
  (Android Keystore); app backups are off (`allowBackup=false`).
- **App lock** («قفل اپلیکیشن», «بیشتر» → «تنظیمات اپلیکیشن», off by default): fingerprint, face or the
  phone's screen-lock PIN when the app opens and when it returns after more than a minute in the
  background. Turning it on or off needs the same check.
- **Web view kept to the panel.** Only the panel's host (and its subdomains) and the payment gateways a
  credit purchase passes through (`*.shaparak.ir`, `*.zarinpal.com`) open inside the app; any other
  link opens in the phone's browser. No file access from web content, no mixed content, downloads
  only from the panel's own host (the session cookie goes with them).
- Release builds are minified and obfuscated (R8) and signed with the publisher's own key.

## Server pieces

| Piece | Where |
|---|---|
| Mobile API front controller, `/api/mobile/v1/*` | `public/api/mobile.php` (rewrite in `docker/apache-clean-urls.conf`) |
| Handlers | `app/MobileApi.php`; bulk sending `app/MobileBulk.php`; targeted sending `app/MobileRegional.php` |
| Device tokens, second sign-in step, web hand-off, menu | `app/MobileApp.php` |
| Web hand-off page, `/mobile/sso?code=…` | `public/mobile-sso.php` |
| Credit purchase and operator report | `app/MobilePurchase.php`; payment hand-off page `/mobile/pay` (`public/mobile-pay.php`, rewrite in `docker/apache-clean-urls.conf`); the online purchase itself is `payment_start_online_credit_purchase()` in `app/Payment/PaymentGateway.php`, shared with `public/buy-credit.php` |
| The panel menu (shared with the sidebar) | `app/PanelNav.php` — `panel_nav()`, used by `app/views/header.php` and the app's `GET /menu` |
| In-app look of panel pages | `app/views/header.php` — a request whose User-Agent contains `EllsmsApp/` gets `body.in-app` (sidebar, top bar, bottom bar and page title hidden; no dark theme or quick search) |
| Schema | `db/migrations/2026_12_01_mobile_app.sql`, `db/migrations/2026_12_02_mobile_uploads.sql` |
| Tests | `tests/Integration/MobileApiHttpTest.php`, `tests/Integration/MobileTargetedSendTest.php` (real HTTP against `php -S` with `tests/fixtures/mobile_router.php`) |

**Migrations:** `db/migrations/2026_12_01_mobile_app.sql` adds `ellsms_mobile_tokens`,
`ellsms_mobile_challenges` and `ellsms_mobile_web_codes`; `db/migrations/2026_12_02_mobile_uploads.sql`
adds `ellsms_mobile_uploads` (files picked on the phone for a bulk send). `./deploy.sh` applies them.
Rerun-safe.

**No periodic job.** Expired second-step challenges and web codes are deleted a few hundred at a
time whenever a new one is created; expired and revoked device tokens stay as a sign-in history
(«دستگاه‌های متصل» shows only live ones). Uploads not used within 24 hours (`MOBILE_UPLOAD_TTL_HOURS`
in `app/MobileBulk.php`) are deleted, file and row, whenever a new file is uploaded; a used upload's
file is deleted as soon as its send is created.

## Settings

| `.env` | Default | Meaning |
|---|---|---|
| `MOBILE_API_ENABLED` | `1` | `0` turns the app API off: every `/api/mobile/v1/*` route answers 503 and `/mobile/sso` goes to the sign-in page. |
| `MOBILE_TOKEN_TTL_DAYS` | `60` | A device stays signed in this many days after its **last** use (sliding). |
| `MOBILE_API_RATE_LIMIT_PER_MINUTE` | `240` | Requests per minute per IP address, for every route. Sign-in also obeys the panel's own `RATE_LIMIT_LOGIN_MAX` / `RATE_LIMIT_LOGIN_WINDOW_SECONDS` (per IP and per username) and the 2FA limits. |

## Sign-in and what ends it

1. `POST /auth/login` `{username, password, device_name, platform, app_version}` — exactly the
   rules of `public/login.php`: wrong password / inactive account (401), no panel access, wrong
   reseller host, blocked sub-account (403, with the panel's own Persian message).
2. Without a second step the answer is `{status: "ok", token, expires_at, user}`. With one it is
   `{status: "mfa_required", challenge, method: "sms"|"totp"|"choose", methods, mobile_hint}`; an SMS
   code is sent straight away when SMS is the only method. `POST /auth/mfa/send {challenge}` sends or
   resends the SMS (60 s apart, the panel's resend limit), `POST /auth/mfa/verify {challenge, method,
   code}` returns the token. A challenge lives 10 minutes, allows 6 tries and signs in once.
3. Every other call sends `Authorization: Bearer ellm_<64 hex>`. Only the SHA-256 of the token is
   stored (`ellsms_mobile_tokens`).

A token stops working (401, the app goes back to its sign-in screen) when the user signs out in the
app (`POST /auth/logout`), removes the device from «دستگاه‌های متصل» (`DELETE /devices/{id}`), leaves
it unused for `MOBILE_TOKEN_TTL_DAYS`, **changes the password** (the token keeps the
`ellsms_meta.password_version` it signed in under — same rule as panel sessions,
`docs/password-security.md`), or when the account loses panel access, is deactivated or blocked.

## Opening panel pages in the app

`POST /web-session {path}` returns `{url: "/mobile/sso?code=…", expires_in: 60}`. The app loads it
in its web view; `public/mobile-sso.php` uses the code **once** (60 seconds, tied to the device
token, which must still be live, and only from the app's web view — a request without the
`EllsmsApp/` User-Agent marker is sent to the sign-in page and the code stays unused, so a link
planted in an ordinary browser cannot sign that browser into someone else's account), starts an ordinary panel session for the user — the same thing a
password sign-in does — and redirects to `path`. Only a local path is accepted (`/…`, no scheme, host,
`//` or backslash, never `/login`, `/logout` or `/mobile/sso` itself); anything else opens
`/dashboard`. When the panel session ends inside the web view the app quietly asks for a new code
once.

## Routes

Base `https://<panel>/api/mobile/v1`. JSON in, JSON out, the public API's envelope
(`{"data": …, "meta": …}` / `{"error": {"code", "message", "request_id"}}`) with **Persian error
messages** ready to show. Each route runs as the signed-in user through the same helpers as the panel
page it mirrors, under the same rules: a menu closed for the user (`app/MenuAccess.php`) answers
403, organization permissions (`app/rbac.php`) are checked as on the page, and data is scoped exactly
as on the page.

| Method & path | Mirrors | Notes |
|---|---|---|
| `GET /info` | — | No token. Panel name, support phone, version, whether sign-up is open. |
| `POST /auth/login`, `/auth/mfa/send`, `/auth/mfa/verify` | `/login`, `/login/verify-2fa` | No token. See above. |
| `POST /auth/logout` | `/logout` | Ends this device's token. |
| `GET /me` | top bar | Profile, balance (Rial), unread notifications, 2FA state, `features` (which native screens the user may open — derived from menus and permissions). |
| `GET /menu` | sidebar | The user's sidebar groups and items (`panel_nav()`), admin groups for admins. |
| `POST /web-session` | — | One-time web hand-off code, see above. |
| `GET /devices`, `DELETE /devices/{id}` | — | The user's signed-in devices; remove one. |
| `GET /dashboard` | `/dashboard` | `app/Dashboard.php`: today, yesterday-so-far, change %, delivery rate, queue, the chart's days (the last 7; `?days=30` for the last 30, any other value means 7), each as messages and as SMS parts (`sent_parts`, `delivered_parts`, `failed_parts`, `pending_parts`, `send_failed_parts` — the app's chart counts parts), latest messages and bulk sends. |
| `GET /poll?notification_id=&inbound_id=` | — | For the background check: latest ids, unread count, up to 5 new unread notifications and 5 new received SMS since the given ids. |
| `GET /lines` | send page | Sender lines (`user_sendable_numbers()`; all numbers for admins), default line, contact groups. |
| `POST /send/estimate` | send page «پیش‌نمایش هزینه» | `estimate_message_cost()`: recipients (valid / invalid / duplicate / blacklisted), parts, cost, balance after. |
| `POST /send` | send page | `{originator, destinations[], content, group?, schedule_at?: "Y-m-d H:i" (Tehran), repeat?}`. Now → `dispatch_message()` (menu `new_send`/`send`, `messages.send`, and the `sms_send` KYC gate the panel's send pages have — `app/Support/KycGateMiddleware.php`; the estimate checks the same); with `schedule_at` → `ellsms_schedule` (`schedules.manage`, plan entitlement and slot limit). At most 1,000 numbers per call; larger sends use the panel's file import. The opt-out suffix rule applies as on the page. |
| `GET /schedules`, `POST /schedules/{id}/cancel` | `/schedules` | |
| `GET /messages/sent?from=&to=&status=&q=&dest=&cursor=` | `/messages/reports` | `app/Reports/SentMessages.php`, dates Gregorian `Y-m-d` (Tehran), 25 a page by keyset cursor (`meta.next_cursor`), status counts on the first page. |
| `GET /messages/sent/{ref}` | detail drawer | Including «هزینه و پیگیری» and, for admins, gateway and route. |
| `GET /messages/received?from=&to=&q=&sender=&page=` | `/inbox.php` | `app/Reports/ReceivedMessages.php`, the viewer's lines only. |
| `GET/POST /contacts`, `PATCH/DELETE /contacts/{id}` | `/contacts.php` | Search by name or number (`0912…` finds `98912…`), group filter, plan contact limit. |
| `GET /wallet?page=` | `/financial-log.php` | Balance and the user's own ledger, 30 a page. |
| `GET /notifications?before_id=`, `POST /notifications/{id}/read`, `POST /notifications/read-all` | `/notifications.php` | |
| `GET/POST /tickets`, `GET /tickets/{id}`, `POST /tickets/{id}/reply`, `POST /tickets/{id}/status` | `/tickets.php` | Status changes: platform admins only. A platform admin's reply has `username` «واحد پشتیبانی», never the admin's own. `updated_at` and each reply's `at` are Jalali, Tehran time. |
| `GET /admin/overview`, `GET /admin/alerts`, `GET /admin/users?q=&page=` | admin pages | Platform admins only (403 otherwise). |
| `GET /admin/api-monitor`, `GET /admin/queues`, `GET /admin/users/{id}`, `POST /admin/users/{id}/credit\|password\|settings\|min-purchase\|revoke`, `POST /admin/alerts/{id}/ack` | «مرکز پایش API», «مانیتورینگ صف‌ها», `/users.php?edit=…`, «هشدارها» | `app/MobileAdmin.php`, platform admins only. See [mobile-admin](mobile-admin.md). |
| `POST /uploads` (multipart `file`) | file pickers of the send pages | Excel / CSV / TXT; answers its id, row count, column headers and first rows. Owner-only, used once. |
| `POST /bulk` | `/new-send.php`, `/p2p-send.php`, `/smart-send.php` | `{kind: simple\|p2p\|smart, originator, content \| template, destinations[], group, upload_id, mode: now\|gradual, throttle_count, throttle_minutes, title, preview}`. Up to `import_sync_max_recipients()` rows: `preview` → `estimate_bulk_cost()`, otherwise `bulk_queue_job()`. More rows → a normalized CSV handed to `import_create_job()`; answers the import id. A `simple` send is queued as type `onetomany` («پیامک انبوه», [onetomany-sends](onetomany-sends.md)), never `p2p`. Same gates as those pages (menu, `messages.send`, the bulk plan entitlement for p2p / smart, KYC, opt-out suffix). |
| `GET /imports/{id}`, `POST /imports/{id}/confirm`, `POST /imports/{id}/cancel` | import confirm step | The import workers' analysis (valid / invalid / duplicate / blacklisted, cost); confirm → `import_confirm_job()`. |
| `GET /bulk-jobs?page=`, `GET /bulk-jobs/{id}`, `POST /bulk-jobs/{id}/cancel` | «گزارش ارسال‌های انبوه» | The user's bulk sends (all for admins), progress and delivery breakdown. |
| `GET /aimed`, `GET /aimed/provinces/{code}/cities`, `POST /aimed/count`, `POST /aimed/requests`, `GET /aimed/requests/{id}`, `POST /aimed/requests/{id}/confirm`, `POST /aimed/requests/{id}/cancel` | «ارسال با کد پستی» | Number-bank send by postal code / province / city / prefix / SIM type, picked in bank order, at random or as a row range. Count polls while the bank counts; a request is staged and priced by the existing workers, then confirmed. Same menu and KYC gates as the page. |
| `GET /regional`, `GET /regional/provinces/{code}/cities`, `POST /regional/count`, `POST /regional/requests`, `POST /regional/requests/{id}/confirm`, `POST /regional/requests/{id}/cancel` | «ارسال منطقه‌ای» | Operator-side regional send (province / city / postal code / prefix, MCI or MTN, SIM type). Only when the regional platform is configured. |
| `GET /lba`, `POST /lba/requests`, `GET /lba/requests/{id}`, `POST /lba/requests/{id}/send`, `DELETE /lba/requests/{id}` | «ارسال مکان‌محور» (simple) | `{originator, title, operators[], start, end (Jalali "1405/09/11 10:00", ≤ 11 h apart), polygons [[[lon, lat], …]], from_age, to_age, gender[], residence_state}` → `lba_request_create()`. `GET` refreshes a pending audience count from the provider (at most every 20 s); `send` sends to one operator's audience (`lba_send_simple()`). Periodic and other LBA kinds stay on the web page. |
| `GET /purchase` | `/buy-credit.php` | Balance, `unit_price` (the user's Hamrah-e Aval tariff, Rial), `min_count` (the user's own minimum when an admin set one), `count_packages`, `public_revenue_per_sms`, the same minimum and packages in Rial before VAT (`min`, `packages`, for installed app versions), VAT percent, gateway name, whether manual methods are offered, the last 20 payments. Menu `buy_credit` and `wallet.view` + `payments.view`. |
| `POST /purchase` | `/buy-credit.php` «پرداخت آنلاین» | `{count, preview?}` ([credit-purchase](credit-purchase.md)). `preview` → `{count, unit_price, credits, tax, public_revenue, total}`, nothing created. Installed app versions send `{credits}` (Rial before VAT) instead: it buys the fewest SMS whose price reaches that amount, on the same formula. Otherwise the payment, its invoice and the gateway request, exactly as the page does; answers `{payment_id, invoice_id, total, pay_path}`. Manual methods stay on the web page. |
| `GET /purchase/{id}` | callback result | One of the user's own payments (status, reference, invoice) and the balance after it. |
| `GET /reports/operators?from=&to=&sender=` | `/operator-reports.php` | `app/Reports/OperatorReport.php`, Gregorian dates (default the last 30 days): per operator sent, parts and — with delivery-based billing — received; for platform admins also every status. |

Sends from the app are recorded with the panel's send channel («پنل کاربری») and audited like panel
actions (`sms.send … (mobile)`, `mobile.login`, `mobile.sso`, …).

## Credit purchase in the app

The purchase form and invoice total are native. From version 2.0.0 the app asks for a number of SMS, like the
panel; older installed versions keep asking for a Rial amount (see `POST /purchase`). «پرداخت آنلاین» calls `POST /purchase`, which
creates the payment and invoice and asks the gateway for an authority (as `/buy-credit.php` does), then
the app opens `pay_path` (`/mobile/pay?payment_id=…`) in its web view through the one-time
`/mobile/sso` hand-off. That page accepts only the signed-in user's own payment that is still
`pending` with an authority, and redirects to the gateway (Shaparak / ZarinPal — the only outside hosts
the web view opens). The gateway returns to the panel's usual callback page, which verifies and credits
the wallet in the signed-in web view; the app sees the callback page, closes the web view and shows the
result from `GET /purchase/{id}`. Back never steps into the bank's pages. A payment the gateway could
not confirm is retried by the existing verification job, as for the web.

## Building the APK

In the `ellsms-mobile` repository: `./gradlew assembleRelease` (Android SDK 35, JDK 17+). Without a
`keystore.properties` the release APK is signed with the debug key — fine for testing, but publish
only an APK signed with your own key (see that repository's README).
