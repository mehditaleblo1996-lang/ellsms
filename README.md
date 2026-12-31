<p align="center"><img src="public/assets/img/logo.png" alt="ELLSMS — Smart SMS Panel" width="420"></p>

# ELLSMS — Smart SMS Panel

A self-hosted SMS panel (**PHP 8.5 + Docker Compose**) that shares its **database with a connected backend SMS platform** — no separate user database, no duplicate accounts. It logs in with existing backend accounts, and sends SMS through one of two transports: the **SMS gateway connectors** ELLSMS configures and calls itself (`SMS_GATEWAY_TRANSPORT=1`), or the backend platform's own REST API (the legacy transport, still the default when the switch is off). See [Sending transports](#sending-transports-gateway-vs-legacy-backend-api).

## How this fits together with the backend platform

```
                 ┌──────────────────────────────────┐
                 │        shared MySQL database       │
                 │                                    │
                 │  owned by the backend platform:     │
                 │    user_, outbound_message,         │
                 │    inbound_message, domain, ...     │
                 │                                    │
                 │  added by ELLSMS (ellsms_*):        │
                 │    meta, settings, contacts,        │
                 │    schedule, bulk_jobs/items,       │
                 │    wallet_*, sms_gateways/routes,   │
                 │    message_attempts, audit_log, ... │
                 └─────────────────┬──────────────────┘
                                   │
            ┌──────────────────────┼───────────────────────┐
            │                      │                       │
   Backend REST API         ELLSMS app + workers     SMS provider(s)
   (legacy transport:       (this project)           (gateway transport:
    POST /api/messages/      ── SMS_GATEWAY_           called DIRECTLY by
    send, sends through      TRANSPORT=0 ──►           ELLSMS through the
    ITS OWN provider         backend API               connector configured
    account; also owns       ── SMS_GATEWAY_           for each sender line;
    /mo and /delivery)       TRANSPORT=1 ──►           delivery status is
                             provider gateway          polled by status-worker)
```

**Key point:** *which* transport carries a message is decided by one switch, `SMS_GATEWAY_TRANSPORT`:

- **`0` (default) — legacy backend API.** ELLSMS calls the backend platform's `POST {API_BASE_URL}/api/messages/send`. The backend performs the send through its own provider account and writes the rows into the shared `outbound_message` table; delivery reports and inbound messages arrive through the backend's own `/delivery` and `/mo` endpoints.
- **`1` — gateway transport ("gateway only").** ELLSMS sends directly to the SMS provider through the admin-configured connector for each sender line's route (Platform Admin → درگاه‌های پیامک). These sends never reach `outbound_message`; ELLSMS records them in its own tables (`ellsms_bulk_items`, `ellsms_message_attempts`), and the dashboard and reports read from there. Delivery status is polled from the provider by the `status-worker` service. The legacy backend API is **not** used as a fallback — see [Sending transports](#sending-transports-gateway-vs-legacy-backend-api).

You still need the backend platform's stack running for the shared database, account logins and — while the legacy transport is in use — its REST API and `/mo` / `/delivery` endpoints. ELLSMS attaches to its Docker network to reach the shared database.

## Sending transports (gateway vs. legacy backend API)

| Setting (`.env`) | Effect |
|---|---|
| `SMS_GATEWAY_TRANSPORT=0` (default) | Every send goes through the legacy backend REST API, exactly as before gateways existed. |
| `SMS_GATEWAY_TRANSPORT=1` | Every send resolves *sender line + message type → route → gateway* and calls that provider directly. **Gateway only:** a line whose route has no usable gateway is refused and its messages stay retryable (they go out once a gateway is configured / reachable again) — they are never silently re-sent through the backend API, because that API uses a *different* provider account. Registration codes and notification SMS go through the default line's gateway too. |
| `SMS_LEGACY_BACKEND_ENABLED` | Empty (default) = automatic: the legacy API is used only while `SMS_GATEWAY_TRANSPORT=0`. `1` = keep the legacy API as a temporary fallback during a migration (direct sends, schedules, auto-replies, system SMS). `0` = never use it. |
| `SMS_GATEWAY_MASTER_KEY` | Required with the gateway transport: root key for the encrypted gateway-secret vault (≥ 32 chars, `openssl rand -base64 48`). Keep it out of database backups — see `docs/backup-and-disaster-recovery.md`. |
| `BULK_WORKER_REPLICAS` | Extra `bulk-worker` containers that drain bulk jobs in parallel (default `0`). They are gateway-only in every case: without `SMS_GATEWAY_TRANSPORT=1` **and** a master key they stay idle and log `worker.bulk_only.refused`. |

Bulk items (p2p, smart, gradual, large imports) never fall back to the legacy API once the gateway transport is on and `SMS_GATEWAY_MASTER_KEY` is set — not even with `SMS_LEGACY_BACKEND_ENABLED=1`; that fallback only applies to direct sends, schedules, auto-replies and system SMS.

**Switching on safely:** configure the gateway and assign it to the routes your sender lines use, run `make sms-gateway-simulate TO=... COMPARE=1` until it reports `IDENTICAL`, then set `SMS_GATEWAY_TRANSPORT=1` (plus `SMS_GATEWAY_MASTER_KEY`) and restart the containers. **Rollback** is setting it back to `0` and restarting — no configuration has to be undone. Full design: [`docs/sms-gateway-connectors.md`](docs/sms-gateway-connectors.md); status polling: `docs/sms-gateway-status-batch-closure-report.md`; useful commands: `make sms-gateway-status`, `make sms-gateway-integrity-check`, `make sms-status-worker-status`.

**PishgamRayan delivery codes:** only `10` («رسیده به گوشی») is final/delivered; every other status code (`4` «نرسیده به گوشی», …) is «ارسال‌شده» and keeps being checked for 48 h with a growing interval (status connector field `poll_backoff_max_seconds`); a send error is still «ناموفق». The provider's raw code, with its meaning, is shown to platform admins only (bulk job page column/filter «کد سرویس‌دهنده», message details). Migration `db/migrations/2026_11_16_pishgamrayan_status_sent.sql`, and once `cron/gateway-status-reopen.php --gateway=pishgamrayan --apply --once` to reopen rows the old mapping marked failed — `./deploy.sh` runs both. See [`docs/sms-gateway-connectors.md`](docs/sms-gateway-connectors.md).

**Gateway rejection alerts (هشدار رد پیام توسط درگاه):** as soon as a gateway answers a send and rejects even one recipient (e.g. HTTP 428 `IpNotValid`, «[BackendPermanentFailure] گیت‌وی همه‌ی مقصدها را رد کرد»), a critical alert goes to the admin Telegram chat (and alert e-mail) through the shared alert subsystem — one incident per gateway + error code, repeated every 5 min while it continues, resolved by the gateway's next fully accepted send. Shown on Platform Admin → هشدارها; off with `GATEWAY_REJECTION_ALERTS=0`. See [`docs/gateway-rejection-alerts.md`](docs/gateway-rejection-alerts.md).

## Receiving MO and delivery reports from the provider

ELLSMS has its own push receivers, with the same URLs the backend platform used: `https://<host>/mo?from=…&to=…&content=…` for inbound SMS (Persian and emoji supported) and `https://<host>/delivery?id=…&status=…` for delivery reports. PishgamRayan's JSON webhooks (guide v1.2) work on the same two URLs. Guard them with `SMS_CALLBACK_TOKEN` and/or `SMS_CALLBACK_ALLOWED_IPS`. See [`docs/sms-callbacks.md`](docs/sms-callbacks.md).

## SMPP gateways (درگاه SMPP)

A gateway can use SMPP instead of HTTP. The SMPP sessions live in the `smpp-bridge` container (Java,
`smpp-bridge/`); PHP submits through its internal API and reads delivery receipts and received messages
from `ellsms_smpp_events`. Set up and monitored on **Platform Admin → درگاه‌های پیامک → (SMPP gateway) →
«تنظیمات SMPP و مانیتورینگ»**: host, port, `system_id`, password (encrypted), bind type, TPS, TON/NPI, and
«نگاشت وضعیت رسید تحویل», the map from the receipt's `stat` to a delivery state. By default `UNDELIV`
and `EXPIRED` are `undelivered` (final, **charged**), `REJECTD` is `rejected` (refunded) and `DELIVRD`
is `delivered` (`db/migrations/2026_11_20_smpp_status_mapping.sql`). Prices come from the gateway
price matrix like any gateway. A message the SMSC never received (bridge down, gateway not running yet,
session dropped mid-batch, SMSC throttling, request deadline) goes back to pending and is sent later;
one the SMSC may have taken is never resent. `db/migrations/2026_11_21_smpp_gateway_192_168_111_80.sql`
creates the gateway **`smpp_192_168_111_80`** (SMSC `192.168.111.80:40112`); enter its `system_id`
and password in the panel, then assign it to a route or lines.
`db/migrations/2026_12_22_smpp_armaghan_mtn_rightel.sql` adds **`smpp_armaghan_mtn`** (Irancell, TX
`6663` / RX `15019`, which uses the new «پورت RX» setting, column `rx_port`) and **`smpp_armaghan_rightel`**
(Rightel, TRX `5048`) on `192.168.111.80`. Each becomes its operator's dedicated gateway for the line
`98500040957831` only once its password is stored (`php cron/smpp-set-password.php <code>`, password on stdin). «اتصال آزمایشی» diagnoses a failed bind
(port closed, no network path, wrong credentials, source IP not allowed / SMSC silent, session limit,
TLS, transceiver not supported) and says what to change. No API route or setting changes. See
[`docs/smpp-gateway.md`](docs/smpp-gateway.md).

## Sender number format per gateway (شماره‌ی فرستنده: افزودن / حذف 98)

Each gateway, HTTP or SMPP, has a card «شماره‌ی فرستنده (سورس)» with two checkboxes, both off by default.
«افزودن 98» sends the sender line as `98…`; «حذف 98» sends it without the leading `98`. Only one can be on,
alphanumeric sender names are never changed, and only what goes to the provider changes.

- Column: `ellsms_sms_gateways.source_98`, migration `db/migrations/2026_12_24_gateway_source_98.sql`.
- No API route, setting or periodic job.

See [`docs/sms-gateway-connectors.md`](docs/sms-gateway-connectors.md) §Sender number format.

## Dedicated gateway per operator (درگاه اختصاصی هر اپراتور)

An operator can have its own sending gateway, for every line or for one sending line. Its recipients then
go through that gateway, whatever the line's route or pin, and recipients of other operators (and, for a
one-line choice, other lines) are not affected. A line's choices are also on the numbers page: «ویرایش شماره» →
«درگاه به تفکیک اپراتور». For example, Irancell
and Rightel can go through their own SMPP gateways while Hamrah-e Avval stays on its gateway. It is set on
**Platform Admin → درگاه‌های پیامک → «درگاه اختصاصی هر اپراتور»** and is used only while the gateway
can send (active, sending on, SMPP password stored). Prices come from that gateway's price matrix row.

- Table: `ellsms_sms_operator_gateways`.
- Migrations: `db/migrations/2026_12_21_smpp_rx_port_operator_gateways.sql`, then
  `2026_12_23_operator_gateways_per_line.sql` (adds the line).
- No API route, setting or periodic job.

See [`docs/operator-gateways.md`](docs/operator-gateways.md).

## Dashboard (داشبورد)

The home page (`/index.php`) shows shortcuts, today's cards, a 7-day stacked chart and the latest
messages and bulk sends, read from ELLSMS's own send records (`app/Dashboard.php`). Today's cards are
«کل پیامک‌های امروز» and what became of them — «ارسال‌شده امروز» (accepted by the operator, not reported
delivered), «تحویل‌شده امروز», «ناموفق امروز» (refused at send time) — which add up to the total, plus
«در صف ارسال»; customers without
delivery reports see «کل»، «ارسال‌شده»، «ناموفق» and «در صف ارسال». Bold numbers are SMS parts, the small
line messages, with a comparison against yesterday up to the same time. No API route. See
[`docs/dashboard.md`](docs/dashboard.md).

## Message reports (لیست پیام‌های ارسالی / دریافتی)

«لیست پیام‌های ارسالی» (`/messages/reports`, also `/reports.php`) lists every sent message — direct, API,
scheduled, secretary, p2p/smart/gradual and bulk — one row per recipient, with a detail drawer, status
cards and a background CSV export. «لیست پیام‌های دریافتی» (`/inbox.php`) lists inbound SMS on the viewer's
lines, and «خلاصه‌ی ارسال‌های حجیم» (`/reports-bulk.php`) the bulk sends. All three show **100 rows a page**
by default («تعداد در صفحه» changes it) with a numbered pager — «قبلی ۱ … ۵ [۶] ۷ … ۱۲۰ بعدی», the total,
and a «برو به صفحه» box on long lists. The sent list stays fast at any depth: «بعدی» walks a keyset cursor
and a jump to a page number reads only row keys, from the nearer end. See
[`docs/reporting-scalability.md`](docs/reporting-scalability.md).

**«نوع درخواست» tabs and «پیامک انبوه» — one row per send.** Under the summary cards, tabs pick the request
type: «همه پیام‌ها» holds one-to-many messages with all others; the «پیامک انبوه» tab (`/reports.php?type=onetomany`, `app/Reports/SendRequests.php`) lists one-to-many sends (one text for many numbers — direct sends from
«ارسال پیامک» and the API, scheduled runs, large «ارسال پیامک» sends, «ارسال با کد پستی» sends and gradual sends) one row per send:
text, line, type, format, parts, time, status and «توضیحات ارسال» — recipients / sent / delivered / failed /
queued chips with a bar, and «لغو» while a bulk job is still sending. A row opens the job page, or the per-recipient list filtered to that send
(`?group=`). A large «ارسال پیامک» send is its own bulk type `onetomany` («پیامک انبوه») and is **not**
listed under «ارسال‌های نظیر به نظیر» any more — P2P (manyToMany) means a file of (number, text) rows.
Migration `db/migrations/2026_12_12_onetomany_send_type.sql` (adds the type, moves past composer sends
out of the P2P list) and `2026_12_25_aimed_bulk_onetomany.sql` (moves past «ارسال با کد پستی» sends). No new API route. See [`docs/onetomany-sends.md`](docs/onetomany-sends.md).

**Part count per message.** Every message row in ELLSMS's own tables (`ellsms_bulk_items`,
`ellsms_message_attempts`, `ellsms_inbound_messages`) stores its SMS part count in `parts` — written
with the message (the same `sms_parts()` count the send was priced with), and filled into older rows
by the `message-parts` scheduler job a bounded slice a minute (`make message-parts-status` shows how
far it has come). Migration `db/migrations/2026_11_10_message_parts.sql`. Every report that counts
messages shows a separate «تعداد پارت» column next to each count — the sent and received lists,
«گزارش ارسال حجیم» and each bulk send's page, the delivery history, «گزارش اپراتورها» (all three views)
and «گزارش تعداد پیام‌های ارسالی / دریافتی»; the pre-built report tables keep part totals too
(`db/migrations/2026_11_11_report_parts.sql`). See [`docs/message-parts.md`](docs/message-parts.md).

**What one message cost.** The detail drawer's «هزینه و پیگیری» spells out each message's charge —
«۲ پارت × ۱,۱۲۴ ریال = ۲,۲۴۸ ریال» with «کسر شد» / «برگشت شد» / «کسر نشد» / «رزرو شده» — and the refund
with its time, read from the stored charge (a bulk row's own ledger entry and frozen price, a direct
send's `charged_credits` and price snapshot) and its `ellsms_delivery_refunds` row; never re-priced.
No migration, no API route. See [`docs/message-cost.md`](docs/message-cost.md).

## Voice messages (ZarinCall)

Customers can send voice files (uploaded WAV/MP3 or generated from Persian text) by phone call to a
list of numbers, now or at a chosen time. Sends can be interactive (a key press triggers an SMS), and
one-time codes can be read out by phone. Calls go through ZarinCall. The worst-case cost is reserved
from the Rial wallet when the send is accepted; once ZarinCall reports, only answered calls are
charged and the rest is released. The admin sets the API key (stored encrypted with
`SMS_GATEWAY_MASTER_KEY`) and the prices on **/admin/voice**. Customers use **/messages/voice** and
**/messages/voice/files**, or `POST /api/v1/voice/*` (scopes `voice:send` / `voice:read`). See
[`docs/voice-messages.md`](docs/voice-messages.md).

## LBA — location-based sending (ارسال پیام منطقه‌ای)

Customers can send to the people in an area drawn on a map (or a list of cell towers, a city, a province
or an airport), filtered by age, gender, device and residence, once a line of theirs has an **LBA gateway**.
LBA gateways are their own kind, kept apart from the SMS gateways: the admin defines them on
**/admin/lba-gateways** (token stored encrypted with `SMS_GATEWAY_MASTER_KEY`, optional panel
username/password, a fixed tariff per Persian and English part) and pins one to each number that may send
LBA, on the same page or in the Numbers page's «درگاه LBA» column. The number's ordinary sends are not
affected. The provider is PishgamRayan's smart SMS web service. Customers use **/messages/lba**: audiences
of every kind the provider offers, gray lists, clubs, one-off and periodic sends, and statistics. Every
message sent is charged. Platform admins also get «جزئیات فنی» there: the latest failed provider calls as
sent (without the token) and as answered, ready to copy to PishgamRayan's support (table `ellsms_lba_call_log`,
migration `2026_11_27_lba_call_log.sql`). See [`docs/lba.md`](docs/lba.md).

## Aimed bulk — send by postal code (ارسال با کد پستی)

Customers send one message to subscribers in ELLSMS's own number bank (Vesal's `TBL_MOBILE`, loaded by
`cron/aimed-mobiles-import.php`), picked by postal code (or its first digits), province / city, number
prefix and SIM type, on **/messages/aimed**. «نحوه‌ی انتخاب شماره‌ها» takes the numbers from the start of the
bank, at random from the whole area, or as a range of rows (1–10,000, then 10,001–20,000). The bulk worker stages and prices the request at the normal
tariff plus an admin surcharge; the customer confirms it, and it goes out through ELLSMS's own lines,
gateways and wallet, reported (and cancelled) as one row under «گزارش ارسال» ← «پیامک انبوه». Customers only ever see the numbers masked (`0912***4567`). «شمارش شماره‌ها» runs in
the background: the page queues the count, the `worker` counts it (only up to the per-request limit, on
covering indexes) and the page shows the result when it is ready, so a large area never times the page
out. Migrations `db/migrations/2026_10_17_aimed_bulk.sql` and
`db/migrations/2026_11_22_aimed_bulk_background_count.sql`, `2026_12_25_aimed_bulk_onetomany.sql`. Public API `/api/v1/aimed/*` (provinces and
cities, count, create / read / confirm / cancel a request; scopes `aimed:send` / `aimed:read`); delivery
state through `/api/v1/bulk-jobs/{id}/state`, numbers masked. See [`docs/aimed-bulk.md`](docs/aimed-bulk.md).

## WebEngage (SMS service provider)

ELLSMS can be added in WebEngage as a custom SMS Service Provider, so WebEngage campaigns send their
SMS through the panel. WebEngage calls `POST /api/v1/webengage/sms` with an API key that has
`messages:send` (Bearer, or Basic with the key as the password); the message goes out like any API
send, and its delivery status goes back to WebEngage as a DSN once the gateway's delivery report
arrives. Each organization turns it on and enters WebEngage's DSN token on **/integrations.php**.
See [`docs/webengage.md`](docs/webengage.md).

## Shared OTP (کد تایید اشتراکی)

Customers without a sender line of their own can send one-time codes from the platform's shared lines,
the way Negar's predefined messages worked. The customer registers a template — fixed text with `{name}`
placeholders, e.g. `کد ورود شما به فروشگاه نمونه: {code}` — on **/otp-templates.php**; a platform admin
approves it there, and the customer then calls `POST /api/v1/otp` (scope `otp:send`) with only
`template_id`, `destination` and the values. They never name a sender: the admin picks the shared lines
(same page), and the send goes through `dispatch_message()` like any other, charged to the customer at
the line's OTP tariff. Any edit sends the template back to review; values are short, single-line and
link-free so the variables can't carry an ad. A code's delivery state can be polled with
`GET /api/v1/otp/{id}/state`. See [`docs/shared-otp.md`](docs/shared-otp.md).

## Shared sending service (سرویس ارسال اشتراکی)

A customer gives only a recipient and a text — on **/shared-service.php** or `POST /api/v1/shared/messages`
(scope `shared:send`) — and the platform sends it from a line in its own pool: خدماتی (any hour) or
تبلیغاتی (only inside the allowed hours). Pool lines have priorities and fail over, so a provider is
swapped by enabling and disabling lines, invisible to customers. Prohibited words are refused; a text not
yet approved for that customer, or any message of a customer under supervision, waits for a human
reviewer. Each kind has its own row in the price matrix. See [`docs/shared-service.md`](docs/shared-service.md).

## Bale gateways (درگاه‌های Bale)

A copy of an SMS or a one-time code to the recipient's **Bale** messenger through a provider (first
PishgamRayan), at its own price: «به Bale هم ارسال شود» on the send pages (with «به تلگرام هم ارسال شود» beside
it for customers with a connected Telegram account), `"bale": true` on `POST /messages` and `POST /otp`,
and Bale-only `/api/v1/bale/*` (scopes `bale:send`, `bale:read`). Admins manage gateways on
`/admin/bale-gateways` and prices on `/admin/sms/pricing?tab=bale`; `/messages/bale` is the report, by
customer and provider for admins. Sent by the `bale-worker` container; the token is encrypted with
`SMS_GATEWAY_MASTER_KEY`. See [`docs/bale-gateways.md`](docs/bale-gateways.md).

## Telegram user-account service (ارسال با تلگرام)

Customers connect their **own Telegram accounts** (phone, login code, 2FA password). The panel can then
check which numbers of a list have Telegram, send OTP / notification / promotional messages (text, photo
or file) from those accounts, and report every message as sent, read or failed. «گزارش تلگرام»
(`/telegram/report`) lists every message with filters, totals per day and CSV; the same data is on
`GET /api/v1/telegram/report` and `/telegram/messages` (scope `telegram:read`) and in the `telegram.message.*` webhooks. Talking to Telegram is done by
the `tg-worker` container (Python + Telethon); money, limits and webhooks stay in PHP
(`app/TelegramUser.php`). Admins set the default and per-customer prices on «تعرفه‌ی تلگرام»
(`/admin/telegram/tariffs`; default 10 rial per message or number check, 20 with a file; customers read
theirs on `GET /api/v1/telegram/tariff`), and limits and activation on `/admin/telegram`. The worker needs `TELEGRAM_API_ID` / `TELEGRAM_API_HASH` from
my.telegram.org. See [`docs/telegram-user-service.md`](docs/telegram-user-service.md).

## WhatsApp service (ارسال با واتس‌اپ)

Customers link their **own WhatsApp number** by scanning a QR code (`/whatsapp/accounts`) and send from it on
`/whatsapp/send`, on `/api/v1/whatsapp/*` (scopes `whatsapp:send` / `whatsapp:read`), or **together with an SMS
or OTP**: a tick on the send pages, `"whatsapp": true` in the API. Messages are followed to delivered and read
(page, CSV, `whatsapp.message.*` webhooks). One `wa-worker` container (Node.js + Baileys, no browser) serves
every customer; money, limits and webhooks stay in PHP (`app/WhatsApp.php`). Admins set the tariff, limits and
activation on `/admin/whatsapp`; the service is off until then. This is WhatsApp Web's unofficial connection: a
number can be blocked for bulk sending. See [`docs/whatsapp-service.md`](docs/whatsapp-service.md).

## AI SMS secretary (منشی هوشمند) and AI engines

Inbound SMS on a customer's line can be answered by an AI model, from the business information the
customer writes, and the answer is sent from the same line.

- **AI engines** (Platform Admin → «موتورهای هوش مصنوعی», `/admin/ai/engines`): connect providers
  the way SMS gateways are connected. Supported types are OpenAI-compatible (Hermes, vLLM, LM Studio,
  DeepSeek, OpenAI-compatible Iranian gateways …), GapGPT (Iranian, no proxy), Ollama, OpenAI,
  Anthropic and OpenRouter
  (one key for hundreds of models; real per-call cost and key credit are read from OpenRouter). API keys are kept in their own encrypted
  vault. «تست اتصال» and «تشخیص مدل‌ها» are available, models start disabled, and admins give
  accounts the models they may use (resellers' customers never get more than their reseller). There
  is a playground. See [`docs/ai-engines.md`](docs/ai-engines.md).
- **AI provider credit alerts** (provider → «موجودی و هشدار»): the credit left on each provider
  account (read from OpenRouter's API, or estimated from recorded top-ups minus spend), the days it
  lasts at the last 7 days' spend, and Telegram/email alerts through «هشدارها»: warning at 7 days,
  critical at 2 days or 1 USD, emergency the moment a provider refuses a call for lack of credit.
  Scheduler job `ai-balance`, every 15 minutes. See
  [`docs/ai-engines.md`](docs/ai-engines.md#provider-balance-and-alerts).
- **Secretary** («منشی هوشمند», `/messages/ai-secretary`): one assistant per line, with business or
  general mode, templates, conversation memory, reply length, caps, a fallback text, a test box and
  the conversation log. Order: «۱۱/۱۲» opt-outs, then keyword auto-reply rules, then the AI. Guards
  stop short codes and bot loops, stale backlogs and floods. Answers are sent by the separate
  `ai-worker` container. See [`docs/ai-secretary.md`](docs/ai-secretary.md).
- **AI tariff** («تعرفه‌ی هوش مصنوعی»): a price per answer, the tokens it includes, and a price per
  1,000 extra tokens. It goes through the SMS pricing chain: list price, account price or tariff
  percentage, and reseller named tariffs with a floor and daily reseller profit. The AI part is
  charged as `ai_debit` after the answer's SMS has gone out. «مصرف و سود» shows income against
  purchase cost. See [`docs/ai-billing.md`](docs/ai-billing.md).
- **Data tables, lookup and hand-off** (`/messages/ai-data`): customers keep tables (products, orders,
  appointments, …) built from templates, Excel/CSV or by hand. The assistant looks records up through
  tool calls or an automatic search. A table with a phone column only ever shows a sender its own
  rows. The AI can hand a conversation to a human: it is paused, the owner is notified, and the
  operator replies from the panel and resumes the AI. See [`docs/ai-data.md`](docs/ai-data.md).
- **Phase 5:**
  - «پیام اول»: the AI writes and sends one personalized first message per row of a table, by SMS,
    Bale or Bale-then-SMS ([`docs/ai-outreach.md`](docs/ai-outreach.md)).
  - The secretary also answers messages received on the customer's own Telegram accounts
    ([`docs/ai-secretary.md`](docs/ai-secretary.md) §Telegram).
  - Long documents (txt/docx/pdf) become searchable.
  - AI providers can be reached through a proxy or the relay kit in `ops/ai-relay/`.
  - Anthropic prompt caching.
- **Public showcase**: the home page's AI showcase (`/landing.php#product-ai`, a chat in which the
  secretary answers a customer) and an FAQ entry, both linking to the guide section `/guide.php#guide-ai-secretary`
  ([`docs/landing.md`](docs/landing.md)).

Migrations: `2026_11_03_ai_engines.sql`, `2026_11_04_ai_secretary.sql`, `2026_11_05_ai_pricing.sql`,
`2026_11_06_ai_datasets.sql`, `2026_11_07_ai_phase5.sql`, `2026_11_08_ai_gapgpt.sql`,
`2026_11_09_ai_provider_balance.sql`.

Next phases (6–12: actions and booking, reminders, «بنویس برام», Bale/Telegram bots, insights, public
API, packages and fallback) are specified for implementing agents in
[`docs/ai-roadmap.md`](docs/ai-roadmap.md).
No public API routes.

## Delivery-based billing (ارسال بر اساس تحویل)

An admin can switch it on per user (**Users → user → ارسال بر اساس تحویل**) and set a refund percentage
(1–100, default 100). After that, if one of the user's gateway-transport messages gets a final report
of failed, rejected or expired, that percentage of the message's own charge goes back to the wallet,
exactly once, as a `delivery_refund` ledger entry. Messages with no final report aren't refunded. The
percentage that applies is the one in force when the message was sent. The scheduler job
`delivery-refunds` catches anything the status path missed. See
[`docs/delivery-based-billing.md`](docs/delivery-based-billing.md).

## Delivery states, `undelivered` and free failed messages

A gateway's status mapping (Platform Admin → «درگاه‌های پیامک» → status connector → «نگاشت وضعیت
تحویل») can now map an operator code to **`undelivered`** («تحویل داده‌نشده»). It is a final state
kept apart from `failed`: polling stops, and the message stays charged. A message sent after the
migration whose final state is **`failed` / `rejected` / `expired` is refunded in full for every
customer**, with or without delivery-based billing. On a gateway that has a status mapping, a code
**not in it counts as `failed`**, and the raw code is logged (`gateway.status.unmapped_token`) and kept
for the admin. Messages sent before the migration keep the old rules. Migration
`db/migrations/2026_11_19_undelivered_state.sql`; no API route or setting changes (the API already
reports these as `undelivered`). SMPP gateways have their own receipt mapping (default: `UNDELIV` and
`EXPIRED` → `undelivered`; see the SMPP section above). See [`docs/delivery-states.md`](docs/delivery-states.md).

## Characters per SMS part, per gateway (تعداد کاراکتر هر پارت)

The default part sizes are Persian 70 (one-part message) / 67 (each part of a longer one) and Latin
160 / 153. A platform admin can change the four numbers for each gateway on **Platform Admin →
درگاه‌های پیامک → (gateway) → «تعداد کاراکتر هر پارت»** (empty = default). A send is counted — preview,
live counter on «ارسال پیامک», price, wallet charge, the stored «تعداد پارت» — with the numbers of the
gateway its **sender line** goes out through (the number's pinned gateway, else its route's gateway,
else the default gateway); with no sender line the defaults apply. An SMPP gateway's bridge also splits
the text with them (at most 70/67/160/153 there). API sends and previews follow the same rule; no route
or setting changes. Migration `db/migrations/2026_11_29_gateway_part_limits.sql`. See
[`docs/gateway-part-limits.md`](docs/gateway-part-limits.md).

## Status report (گزارش وضعیت‌ها) and SMS parts

**«گزارش و دریافت» → «گزارش وضعیت‌ها»** (`/messages/reports/status`, `public/status-report.php`) shows, per
Jalali month of a year (or per day of a month / a range up to 62 days), how many messages **and how many
SMS parts (بخش)** were رسیده به گوشی, رسیده به مخابرات, نرسیده به گوشی, لیست سیاه, نرسیده به مخابرات or
شماره فرستنده نامعتبر (plus در صف ارسال when any wait), with the totals, a bar chart per period, a donut
of the range, print and a CSV (Excel) download. Filters: organization (admins), sender lines, user,
language (نوع پیام), operator, year, month, start/end date, part count and send channel (عامل ارسال پیام:
panel, API, scheduled, auto-reply, AI secretary, p2p, smart, gradual, bulk). The platform's own
messages — sign-in codes, low-credit alerts, «۱۱» confirmations — are in the admins' reports only (migration
`2027_01_02_login_code_channel.sql`). Admins see everyone; a customer sees their
organization, without the delivery columns unless they are on delivery-based billing. It reads the
operator report's daily summary (now with channel and part-count dimensions) and records the recipients
the panel drops before sending — customer blacklist, opt-outs (11), a disallowed sender line — in
`ellsms_send_drops`. A gateway's error mapping can name provider codes `BackendInvalidSender` /
`BackendBlacklisted`, and its status mapping can map a token to `blacklisted` (stored as `rejected`).
Every main report also shows the parts («پارت») next to its message counts — including the sent list's
summary cards and the dashboard's today cards ([`docs/message-parts.md`](docs/message-parts.md)). No
public API route. Migration:
`db/migrations/2026_11_11_status_report.sql` (empties the operator summary; `report-summary-worker`
rebuilds it). See [`docs/status-report.md`](docs/status-report.md).

## Operator reports (گزارش اپراتورها)

**«گزارش و دریافت» → «گزارش اپراتورها»** (`/operator-reports.php`) counts the messages per mobile operator
over a Jalali range: each operator's share, Persian/English, and the status table. Two more views:
**«بر اساس شماره»** (`?view=number`, one sender line) and, for admins, **«بر اساس تأمین‌کننده»**
(`?view=route&gateway_id=…`), which lists the SMS gateways («درگاه‌های پیامک») and counts the messages
that left through the chosen one (legacy backend sends and queued messages have no gateway). Reads the
daily summary `ellsms_operator_report_daily` that `report-summary-worker` builds; migration
`db/migrations/2026_11_25_operator_report_gateway.sql` adds its gateway column (the worker then upgrades
old days newest first). No public API route. See [`docs/operator-reports.md`](docs/operator-reports.md).

## Sender report (گزارش شماره‌های فرستنده)

**«گزارش و دریافت» → «گزارش شماره‌های فرستنده»** (`/messages/reports/senders`) shows what each sender line
sent over a Jalali range — messages, parts, per mobile operator, per status and per day. Admins can switch
to **«بر اساس کاربر»** and click a customer to see each of its lines, and also see the outgoing SMS gateways.
Customers see their own lines only. It reads only the daily summary `report-summary-worker` builds and keeps
the answer in a file (`SENDER_REPORT_CACHE_SECONDS`), so clicks run no heavy query. CSV download; no public
API route; no migration of its own. See [`docs/sender-report.md`](docs/sender-report.md).

## VIP customers (مشتری ویژه)

A platform admin ticks **«مشتری ویژه»** on a user (**Users → user**, or on «ساخت حساب تازه»). VIP
customers are highlighted in gold in the customer list, which can also show VIP customers only
(`/users.php?vip=1`), and the admin reports get a **«مشتری ویژه»** filter (همه / فقط مشتریان ویژه /
بدون مشتریان ویژه): «گزارش تعداد پیام‌های ارسالی / دریافتی» (with a VIP subtotal and highlighted rows), «گزارش
وضعیت‌ها», «گزارش اپراتورها» and «لیست پیام‌های ارسالی» (and its CSV export). Customers and resellers
never see it; every change is audited. No public API route. Migration
`db/migrations/2026_11_12_vip_customers.sql`. See [`docs/vip-customers.md`](docs/vip-customers.md).

## User page header (کاربران → کاربر)

The top of a user's admin page (`/users.php?edit=<id>`) is a profile card — status chips (active,
suspended, role, customer type, 2FA), quick actions («ورود به پنل مشتری», «تغییر اعتبار», «رمز عبور») and
facts (credit, sent messages, mobile/email with copy, sender line, last login, account expiry) — followed by
**«تنظیمات و دسترسی‌ها»**: admin role, 2FA, «مشتری ویژه», «ارسال خودکار نظیر به نظیر» and «لغو۱۱» as
switches that save on change. In the accounts list a user disabled with «لغو دسترسی» stays visible as
«غیرفعال» and is enabled again with «فعال‌سازی دوباره»; a suspended one shows «معلق». «ریست محدودیت ورود» lets a user locked out by too many codes or wrong passwords in again with one click. Admin-only; no migration of its own, no API route. See
[`docs/user-admin-header.md`](docs/user-admin-header.md).

## Changing a mobile number or e-mail (تغییر شماره موبایل)

Once an admin switches it on in «تنظیمات» ← «تغییر شماره موبایل» (setting `mobile_change_enabled`, off by
default), every user, admin or not, changes their own number on «حساب کاربری» ← «امنیت» (`/profile.php#security`) with a
code texted to the **current** number. A platform admin edits any account's number and e-mail
in place on `/users.php?edit=<id>` (pencil beside the value) without a code, whatever the setting; «لاگ فعالیت‌ها» shows who
changed what. No migration or API route. See [`docs/change-mobile.md`](docs/change-mobile.md).

## Login model

ELLSMS does **not** have its own user database. It authenticates against the shared `user_` table (same username/password), using the same SHA-256 hashing the backend's own account system currently uses. **That hashing is a known placeholder, not something ELLSMS chose** — it matches it purely for compatibility. `PASSWORD_HASH_MODE=argon2id` replaces it with Argon2id without anyone changing their password, once nothing but ELLSMS signs users in with that column (one way — see below).

**Passwords** (`app/PasswordSecurity.php`, [`docs/password-security.md`](docs/password-security.md)): a new password needs 8–128 characters, a letter and a digit, and must differ from the username; the rules are listed under the field and ticked off while the user types (`public/assets/js/password-policy.js`), on «تغییر رمز عبور» (`/account/profile`), `/register`, and every create/reset form of admins, resellers and parent accounts. Existing passwords keep working. Changing a password signs the account's other sessions out (`ellsms_meta.password_version`, `db/migrations/2026_11_15_password_version.sql`), and proving the current password is limited to `RATE_LIMIT_PASSWORD_CHECK_MAX` attempts per window. `make password-migrate` converts stored passwords to Argon2id in `argon2id` mode.

An account only gets into the ELLSMS panel once an admin **grants access** or **creates it** (Users page). Creating a new account calls the backend's own `POST /api/users/` endpoint (the same one that already existed for this purpose) rather than ELLSMS writing directly into `user_` — that endpoint already knows the exact required columns and applies the backend's own password hashing and uniqueness rules, so ELLSMS doesn't have to guess at any of it. If creation fails with HTTP 404, the server set as «آدرس پایه‌ی API» (Settings, or `API_BASE_URL`) has no such endpoint — see [`docs/service-boundaries.md`](docs/service-boundaries.md) §9. A domain (multi-tenant scope) must already exist on the backend side; ELLSMS lets you pick one but doesn't create domains.

**Self-registration («ثبت‌نام», `/register`)** asks for the same «مشخصات مشتری» as the admin's «ساخت حساب تازه» form — person, «حقیقی / حقوقی», company details for a legal account, and address — plus login details. After SMS verification an admin (or the reseller) reviews it on «درخواست‌های ثبت‌نام», picks the **domain** (admin-only, like the daily limit and every other account setting) and approves; the profile is then saved exactly as the admin form would. Needs `db/migrations/2026_11_03_registration_profile.sql`. See `docs/registration.md`.

## Quick start

Requirements: the backend platform's own stack already running (so its Docker network and database exist).

```bash
git clone <your-repo-url> ellsms
cd ellsms
cp .env.example .env
# Fill in BACKEND_NETWORK, BACKEND_DB_* to match the backend's own
# deployment, and API_BASE_URL to the backend's REST API address.

docker compose up -d --build

# Apply ELLSMS's supplementary tables into the shared database (safe to re-run):
docker compose exec -T app mysql --ssl-verify-server-cert=0 -h"$BACKEND_DB_HOST" -P"${BACKEND_DB_PORT:-3306}" -u"$BACKEND_DB_USER" -p"$BACKEND_DB_PASS" "$BACKEND_DB_NAME" < db/ellsms_extra.sql
```

Open **http://localhost:8080/bootstrap-admin.php** — this is a one-time page: type the username/password of any *existing* account and it becomes the first ELLSMS admin. After that, log in normally at `/login.php`, and grant access to other accounts from **Users**.

## Configuration

| Where | What |
|---|---|
| `.env` | `APP_ENV` (production forcibly disables debug output regardless of `APP_DEBUG`), `APP_DEBUG`, `APP_URL` (canonical base URL, used as a safer fallback than the request's Host header for deriving callback URLs), `APP_VERSION` (build identifier shown in logs, `/health`, and the panel footer — falls back to the baked-in `ELLSMS_VERSION` constant), `WORKER_POLL_INTERVAL_SECONDS` (worker container tick rate, default 8), `WORKER_JOB_LEASE_SECONDS`/`JOB_MAX_ATTEMPTS`/`JOB_RETRY_BASE_SECONDS`/`JOB_RETRY_MAX_SECONDS` (Phase 4 job-queue claim lease and retry policy — see `docs/job-queue-architecture.md`), `BACKEND_NETWORK`, `BACKEND_DB_*` (must match the backend's own DB config), `API_BASE_URL` default (legacy transport), `SMS_GATEWAY_TRANSPORT` / `SMS_LEGACY_BACKEND_ENABLED` / `SMS_GATEWAY_MASTER_KEY` / `BULK_WORKER_REPLICAS` (see [Sending transports](#sending-transports-gateway-vs-legacy-backend-api)), `WHATSAPP_SESSION_KEY` / `WHATSAPP_DEVICE_NAME` / `WHATSAPP_PROXY` (WhatsApp service, all optional — `docs/whatsapp-service.md`), `TELEGRAM_API_ID` / `TELEGRAM_API_HASH` / `TELEGRAM_PROXY` / `TELEGRAM_SESSION_KEY` (Telegram user-account service, see [`docs/telegram-user-service.md`](docs/telegram-user-service.md)), `AI_MASTER_KEY` (vault of AI provider API keys; empty = derived from `SMS_GATEWAY_MASTER_KEY`, see [`docs/ai-engines.md`](docs/ai-engines.md)), `AI_WORKER_PROCESSES` (parallel answerers in the `ai-worker` container, default 2, see [`docs/ai-secretary.md`](docs/ai-secretary.md)), `PASSWORD_HASH_MODE` (`legacy` = the backend's SHA-256 in `user_.password`, the default; `argon2id` = Argon2id verifiers, one way) and `RATE_LIMIT_PASSWORD_CHECK_MAX` / `RATE_LIMIT_PASSWORD_CHECK_WINDOW_SECONDS` (attempts at the current password; see [`docs/password-security.md`](docs/password-security.md)), `FAILED_RESEND_MAX_ITEMS` (most failed rows one «ارسال مجدد ناموفق‌ها» click may queue, default 10000, see [`docs/failed-resend.md`](docs/failed-resend.md)), `DAILY_REPORT_AT` / `DAILY_REPORT_ENABLED` (time of the admin's daily Telegram report, HH:MM Tehran, default 08:00, and its default on/off, see [`docs/daily-report.md`](docs/daily-report.md)), `DEPLOY_NOTIFY` / `DEPLOY_TELEGRAM_BOT_TOKEN` / `DEPLOY_TELEGRAM_CHAT_ID` / `DEPLOY_SETTLE_SECONDS` (Telegram messages of `./deploy.sh`: on/off, their own bot and chat, wait before the service check, see [`docs/telegram-messages.md`](docs/telegram-messages.md)), `GATEWAY_REJECTION_ALERTS` (Telegram alert when a gateway rejects even one message, default `1`, see [`docs/gateway-rejection-alerts.md`](docs/gateway-rejection-alerts.md)), `API_RATE_LIMIT_MODE` (`alert` = a valid API key is never refused for its request rate and pressure on the servers is alerted, the default; `enforce` = 429 above `API_RATE_LIMIT_PER_MINUTE` / `API_RATE_LIMIT_BURST`; see [`docs/api-traffic-and-pressure.md`](docs/api-traffic-and-pressure.md)), `HEALTH_WATCHDOG_*` (the infrastructure watchdog: interval, disk / connection / pressure thresholds, the database server's node-exporter, extra TCP/HTTP targets, alert chat — see [`docs/health-watchdog.md`](docs/health-watchdog.md)), `MOBILE_API_ENABLED` / `MOBILE_TOKEN_TTL_DAYS` / `MOBILE_API_RATE_LIMIT_PER_MINUTE` (the Android app's API: on/off, days a device stays signed in after its last use, requests per minute per IP — see [`docs/mobile-app.md`](docs/mobile-app.md)), `LOW_CREDIT_ALERT_CHECK_SECONDS` / `LOW_CREDIT_ALERT_PERIOD_HOURS` / `LOW_CREDIT_ALERT_MAX_COUNT` (low-credit alerts: how often the worker checks, hours between two alerts, most alerts until a top-up — see [`docs/low-credit-alerts.md`](docs/low-credit-alerts.md)) |
| `.env` — API send queue | `API_ASYNC_SMS` (0; 1 = `POST /messages` goes through the queue), `API_DISPATCH_REPLICAS` (0; 1 starts the worker container, before turning the queue on), `API_DISPATCH_MAX_INFLIGHT` (8; connections of a gateway without its own setting in the panel), `API_DISPATCH_JOBS_PER_SECOND` (1000 requests per organization), `API_DISPATCH_IDLE_MS` (200), `API_DISPATCH_LAG_SECONDS` (300, container health) — `docs/api-async-send.fa.md` |
| `.env` — delivery status polling | `SMS_GATEWAY_STATUS_BATCH` (100; messages per pass), `SMS_GATEWAY_STATUS_MAX_PASSES` (10; passes back to back while messages wait), `SMS_GATEWAY_STATUS_WORKER_INTERVAL_SECONDS` (15; sleep between ticks), `SMS_GATEWAY_STATUS_REQUEST_MAX` (50; ids per request) — `docs/delivery-runtime-reporting-closure.md` |
| `.env` — sender report | `SENDER_REPORT_CACHE_SECONDS` (300; how long an answer is served without looking at the database) — `docs/sender-report.md` |
| `.env` — customer webhooks | `WEBHOOK_WORKER_BATCH_SIZE` (20; deliveries per pass, 200 for high volume) — `docs/webhooks.md` |
| `.env` — SMPP receipts | `SMPP_EVENTS_RETENTION_DAYS` (2; days a processed receipt is kept) — `docs/smpp-gateway.md` |
| `.env` — web containers and deploy | `APP_PORT` (8080), `APP2_PORT` (8081), `DEPLOY_HEALTH_TIMEOUT` (180), `DEPLOY_WEB_PAUSE_SECONDS` (15) — `docs/zero-downtime-deploy.md` |
| `.env` — service status | `HEALTH_WATCHDOG_IGNORED_SERVICES` (empty; services stopped on purpose, no alert) — `docs/system-status.md` |
| `.env` — slow for one customer | `HEALTH_WATCHDOG_CUSTOMER_READ_SLOW_MS` (1000), `HEALTH_WATCHDOG_CUSTOMER_SEND_SLOW_MS` (3000), `HEALTH_WATCHDOG_CUSTOMER_SLOW_PERCENT` (20), `HEALTH_WATCHDOG_CUSTOMER_SLOW_MIN_REQUESTS` (5) — `docs/customer-latency-alerts.md` |
| `.env` — error-500 summaries | `SERVER_ERRORS_SUMMARY_SECONDS` (600; least time between two Telegram summaries) — `docs/server-error-alerts.md` |
| `.env` — queue and clock alerts | `HEALTH_WATCHDOG_API_QUEUE_STALE_SECONDS` (120), `HEALTH_WATCHDOG_NTP_SERVERS`, `HEALTH_WATCHDOG_CLOCK_WARN_SECONDS` (2), `HEALTH_WATCHDOG_CLOCK_CRITICAL_SECONDS` (30) — `docs/health-watchdog.md` |
| Panel → Settings (admin) | API base URL (overrides `.env`, stored in `ellsms_settings`), default sender line |
| Panel → هشدارها (admin) | alert repeat intervals and e-mail; the daily Telegram report's on/off and chat (`daily_report_enabled`, `daily_report_telegram_chat_id`); the Telegram message for every sign-in (`login_alerts_enabled`, default `LOGIN_ALERTS`); the default low-credit limit of customers (`low_credit_default_*`) |
| Panel → حساب پیامک سامانه (admin) | the credit of the system account and its own sender line (`system_sms_originator`; empty = the default sender line) |
| Panel → Users | Grant/revoke panel access, admin flag, per-user sender line, credit (writes to the shared `user_.currentcredit`) |

All sensitive/runtime configuration is read from environment variables (`.env`, wired into each
container via `docker-compose.yml`), with most integrations additionally overridable at runtime
from Panel → Settings (stored in `ellsms_settings`, which wins over `.env` when both are set — see
each integration's own section below for exactly which). No secret ever needs to be committed;
`.env` is gitignored and `.env.example` contains placeholders only.

Credit is **Rial**: the wallet, `user_.currentcredit` (which the backend platform also reads as Rial) and every SMS tariff share that unit, and a send costs its segments × the route's Rial price per segment (1200 Rial by default when no tariff matches). See `docs/rial-currency.md`, including the one-time `make rial-conversion` step for installs that held the old credit unit. Admins send without a credit check.

## Git workflow & server deployment

```bash
git remote add origin git@github.com:YOURNAME/ellsms.git
git push -u origin main
```

On the server (first time, after the backend's own stack is already up):
```bash
git clone git@github.com:YOURNAME/ellsms.git /opt/ellsms
cd /opt/ellsms && cp .env.example .env && nano .env
docker compose up -d --build
docker compose exec -T app mysql --ssl-verify-server-cert=0 -h"$BACKEND_DB_HOST" -P"${BACKEND_DB_PORT:-3306}" -u"$BACKEND_DB_USER" -p"$BACKEND_DB_PASS" "$BACKEND_DB_NAME" < db/ellsms_extra.sql
```

Every later update:
```bash
cd /opt/ellsms && ./deploy.sh
```
`deploy.sh` does only what the files changed since the last deploy need — it does not rebuild and restart the whole stack every time. The image layers and the database are made ready before the new code goes live, and the two web containers (`app`, and `app2` on `APP2_PORT`) are replaced one after the other, so the site stays up once nginx knows both: [`docs/zero-downtime-deploy.md`](docs/zero-downtime-deploy.md).

| Changed since the last deploy | What `deploy.sh` does |
|---|---|
| docs, tests, guides, the PDF, SDK sources, `public/` pages and assets | nothing — the web container reads the checkout through its bind mount and serves the new files within seconds |
| `app/` or `cron/` | restarts the PHP workers (they hold the old code in memory); the web container keeps running |
| `db/migrations/` / `db/ellsms_extra.sql` | applies the migrations / the base schema, inside the running app container, before the new code is live |
| `docker/` (Dockerfile, entrypoint, Apache config) | rebuilds the PHP image and recreates its containers: `app`, then `app2` once `app` is healthy, then the workers |
| `smpp-bridge/`, `tg-worker/`, `wa-worker/`, `mock/` | rebuilds and recreates that one service |
| `ops/api-monitor/` | rebuilds the API monitor's reader and collector, where that overlay is switched on |
| a compose file or `.env` | `docker compose up -d` recreates the containers whose definition changed |

Recreating the `app` container does not sign anyone out: PHP sessions are kept in the named volume `ellsms_sessions` (mounted at `/var/lib/php/sessions`), so only the idle/absolute session timeouts end a login. See [`docs/production-hardening.md`](docs/production-hardening.md) §3.

"Since the last deploy" is the commit recorded in `.git/ellsms-deployed-rev`, so a `git pull` done by hand in between is still deployed. With no record (the first run), a rewritten history or a stack that is down, the deploy is a full one. `./deploy.sh --full` always rebuilds every image, applies the schema and recreates every container (what the script did on every run before); `./deploy.sh --plan` pulls and changes nothing and prints what a deploy of the checked-out code would do. Every deploy reports its start and its result to Telegram ([`docs/telegram-messages.md`](docs/telegram-messages.md)). Covered by `tests/Unit/DeployScriptTest.php`. The schema files are safe to re-apply (every statement of `db/ellsms_extra.sql` is `CREATE TABLE IF NOT EXISTS` / `ON DUPLICATE KEY UPDATE`). The schema step runs the `mysql` CLI from inside the already-running `app` container and connects to `BACKEND_DB_HOST` over the network, so this works the same whether that's a local container on the same Docker network or a separate/managed/remote database host — no special-casing needed either way.

**Staging:** a full second copy on its own server — own MySQL with an `ellsms_stage` copy of production's data, own secrets, mock SMS gateway, auto-deployed from the `staging` branch — is set up with `ops/staging/stage.sh setup`. See [`docs/staging.md`](docs/staging.md).

If `BACKEND_DB_HOST` presents a self-signed or internal-CA TLS certificate (common for an internal-network database), `deploy.sh` and the snippets above already pass `--ssl-verify-server-cert=0` by default — the connection is still encrypted whenever the server offers TLS, just not certificate-chain-validated. Set `BACKEND_DB_SSL_VERIFY=1` in `.env` (and `BACKEND_DB_SSL_CA=<path-inside-the-container>` if the CA isn't in the system trust store) to require a properly verified certificate instead; `app/bootstrap.php`'s own database connection honors the same two variables.

## Language & calendar

The panel is Persian (Farsi) and right-to-left throughout — every menu, label, button, and message. Dates and times are shown in the Jalali (Shamsi) calendar with Persian digits everywhere they're read, while phone numbers, credit amounts, and other raw figures stay in Latin digits and left-to-right so they remain scannable and copyable inside RTL text. Date pickers (scheduling a send, filtering reports/inbox) are plain year/month/day/hour/minute dropdowns using the Jalali calendar — no JavaScript date-picker library or CDN dependency, so it works the same with or without outside network access. The Jalali↔Gregorian conversion is a small pure-PHP implementation in `app/bootstrap.php` (`gregorian_to_jalali()` / `jalali_to_gregorian()`), verified against known Nowruz dates.

## Numbers, bulk categories, KYC profiles, and SMS 2FA

- **Numbers pool** (admin, Numbers page) — create sender lines and assign each to one panel user. A user with assigned numbers gets a dropdown instead of free-text entry when sending or setting up منشی پیامک rules; a user with none falls back to the legacy single `originator` field for backward compatibility.
- **Number shop** («فروش شماره» / «خرید شماره») — admins list unassigned lines for sale on `/admin/numbers/shop` (`number-shop-admin.php`) with a required purchase price, yearly renewal price and description, plus category, features and a «ویژه» badge (live customer-card preview). Customers browse, filter and buy them on `/billing/numbers` (`my-numbers.php`, «مالی ← شماره‌ها»), paying from the wallet or online; an invoice (`purpose = 'number'`) is issued either way. A paid purchase waits for an admin's approval: approval assigns the line for one Jalali year, rejection refunds the wallet. Renewal (one year, no approval) is on the same page. No API route or setting; migration `db/migrations/2026_11_28_number_shop.sql`. See [`docs/number-shop.md`](docs/number-shop.md).
- **Bulk number categories** (admin, Number Categories page) — upload a newline-separated `.txt` file of numbers under a name. Every panel user (not just admins) sees these as a selectable option on Send, alongside their own private Contacts groups.
- **KYC profile layer** (Users page for admins, Profile page for self-service) — father's name, address, and two document photo uploads (ID card + a second document such as a passport) live entirely in ELLSMS's own tables, layered on top of a granted-access account. ELLSMS does not create or edit the backend's own `user_` row for this (the mobile number alone is changed there, see [`docs/change-mobile.md`](docs/change-mobile.md)) — see "Login model" above for why. Photos are stored outside the web root (`storage/kyc/`, gitignored) and served only through `public/kyc-photo.php`, which checks the viewer is either that user or an admin before streaming anything.
- **SMS-based 2FA** — admin can enable it per user (Users → edit) or for everyone at once (Users → "فعال‌سازی ورود دومرحله‌ای برای همه"). When enabled, a correct password redirects to a 6-digit code sent to the account's `user_.mobile` (5-minute expiry, 5 wrong attempts before being sent back to login, 60-second resend cooldown) before a session is actually created.

## Invoice view and log (مشاهده فاکتور، لاگ فاکتور)

On **گزارش مالی** (`/admin/billing/finance`) each invoice names its user and has a «مشاهده فاکتور» button that
opens the full invoice of any customer. Under it, platform admins see «لاگ فاکتور»: who issued, viewed, paid,
enabled, disabled, cancelled or refunded it, when and from which IP. No API route; migration
`2027_01_02_invoice_events.sql`. See [`docs/financial-commerce.md`](docs/financial-commerce.md).

## Financial log (تاریخچه مالی)

**«مالی» → «تاریخچه مالی»** (`/financial-log.php`) lists every increase and decrease of the balance with the balance before and after, from the wallet ledger; admins see every account, and can charge or debit one with **«مدیریت اعتبار»** (opened from the «شارژ اعتبار» icon on each row of مدیریت → کاربران). A **bulk send is one row** («هزینه‌ی ارسال گروهی» — the sum of its per-message charges, with the balance before and after the send); the per-message charges stay in the ledger. Every charged bulk send is checked when it finishes or is cancelled (sent = charged = frozen prices, reservation released); a mismatch is flagged on its row and job page (admins), sent to the admins as a panel notification and to the support Telegram group. No API route. Migration `db/migrations/2026_11_17_bulk_billing_issues.sql`. See [`docs/financial-log.md`](docs/financial-log.md).

## Usage detail (ریز مصرف)

**«مالی» → «ریز مصرف»** (`/billing/usage`, `public/usage.php`): what the credit was spent on in one Jalali
month — SMS, Telegram, WhatsApp, buying and renewing numbers, voice, AI, Bale — with counts, charges, refunds and
a daily chart, starting from zero each month, with the past months beside it. The second tab, «گردش
حساب», lists every increase and decrease of the balance that month. Customers see their own; admins pick
any account. Opens with the «تاریخچه مالی» menu. Migration `2027_01_10_usage_months.sql`; no API route.
See [`docs/usage.md`](docs/usage.md).

## Monthly statement (صورت‌حساب ماهانه)

**«مالی» → «صورت‌حساب ماهانه»** (`/billing/statement`, `public/statement.php`): one Jalali month of an
account — opening and closing balance, what came in and went out by type, SMS charges and refunds, a
«جابه‌جایی رزرو» line for sends still running at the month's ends (so opening + in − out = closing is
exact), messages and parts per operator, and each day's in and out — on the page, as a **PDF**
(wkhtmltopdf, like the price quote) or as a printable page. Customers see their own; admins pick any
account. Opens with the «تاریخچه مالی» menu. Read-only: no migration, no API route. See
[`docs/statement.md`](docs/statement.md).

## Price changes: preview, scheduling, one-click revert

Saving the global «تعرفه‌ی درگاه‌ها» (Platform Admin → تعرفه‌ی پیامک) or an account's «تعرفه‌ی
اختصاصی» (Users → user) first shows a **preview** priced against the last 30 days of real traffic
through the send-time pricing engine: the cells that change, how many customers it touches, the
monthly revenue shift (Rial and %), the most affected customers, and traffic that would lose its
price. The admin then applies it **now or at a chosen Jalali date and time**; scheduled changes are
applied within a minute by the `price-changes` scheduler job. «تاریخچه‌ی تغییرات تعرفه» lists every
change with its estimate; a scheduled one can be cancelled and an applied one **reverted in one click**
(only cells nobody changed since). Migration `db/migrations/2026_11_20_price_changes.sql`; scheduler jobs
`price-changes` (every minute) and `price-usage-profile` (daily); no API route. See
[`docs/price-changes.md`](docs/price-changes.md).

## Low-credit alerts (هشدار اعتبار کم)

A customer whose credit drops below a limit is told by SMS and/or email and in the panel: at most once a
day and three times until it tops up, or — with a step — once for every further amount or percentage the
credit falls (below 20m, every 5m or every 25%). The platform default limit (off until an admin switches it on) is on
**هشدارها** (`/admin/alerts`); a platform admin sets a customer's own limit, or switches it off, in
**کاربران** → the customer → «هشدار اعتبار» (`/users.php?edit=<id>`), and the customer can do the same in
its profile. The SMS is sent and paid for by the system account (next section), so it is free for the
customer, and only admins see it in the reports. The admins' Telegram alert chat is told which customers were alerted. Sent by the `worker` container. No API route; migrations `2026_12_26_low_credit_default.sql` and
`2027_01_02_low_credit_steps.sql`.
See [`docs/low-credit-alerts.md`](docs/low-credit-alerts.md).

## System account (حساب پیامک سامانه)

Sign-in codes and low-credit alerts are sent by one internal account, «حساب سامانه» (username `notification`,
id 0; listed in «کاربران» and in the admin reports' customer filter), with its own
credit and its own line (by default the default sender line), so customers never pay for them. A platform
admin charges it and chooses its line on **حساب پیامک سامانه** (`/admin/system-account`). Without credit,
sign-in codes still go out free, alert SMS do not, and the admins are alerted. All of these messages, old
ones included, are in the admins' tab «پیامک‌های سامانه» of «گزارش ارسال» (`/reports.php?type=system`). No
API route. In reports an admin also sees which user each message was for
(`db/migrations/2027_01_09_system_message_users.sql`). See [`docs/system-account.md`](docs/system-account.md).

## Daily Telegram report (گزارش روزانه‌ی مدیر)

Every day after `DAILY_REPORT_AT` (08:00 Tehran) the scheduler job `daily-report` sends yesterday's
summary to the admin's Telegram: a one-line 🟢/🟡/🔴 headline of what needs attention (failure rate,
messages still queued, the worst gateway, a drop in volume, failing jobs, critical alerts), messages
and parts by state with delivery / failure rates and ▲▼ against the day before, the gateway with the
lowest delivery rate, money charged («مبلغ کسرشده») and
refunded («مبلغ برگشتی») and credit bought, failed messages with their top error codes and failing
scheduler jobs, new customers, and every open alert. Switch it off, pick its chat (default: the «تماس
با ما» chat), preview it or send it now on **هشدارها** (`/admin/alerts`). A failed send is retried at
the next run; each day is sent once. No migration, no API route. See
[`docs/daily-report.md`](docs/daily-report.md).

## Sign-in alerts (اعلان ورود به پنل)

Every sign-in to the panel or the Android app sends a short Telegram message to the admin alert chat with
the username, IP and time, up to about a minute later (scheduler job `login-alerts`). On by default;
switch it off on **هشدارها** (`/admin/alerts`) or with `LOGIN_ALERTS=0`. Behind a proxy, set
`TRUSTED_PROXY_IPS` or the IP shown is the proxy's. No migration, no API route. See
[`docs/login-alerts.md`](docs/login-alerts.md).

## Telegram messages and deploy notices (پیام‌های تلگرام و اعلان دیپلوی)

Every message to the admin chat — alerts, recoveries, tickets, «تماس با ما», the daily report — has one
readable look: a bold title, a severity bar, tap-to-copy codes, Tehran date and a button to the right
panel page (`app/TelegramCards.php`). Every `./deploy.sh` also reports there: 🚀 when it starts, then
✅ / 🟡 (a service did not come up) / ❌ (with the failed step), with versions, commits, migrations,
duration and service state. Settings `DEPLOY_NOTIFY`, `DEPLOY_TELEGRAM_BOT_TOKEN`,
`DEPLOY_TELEGRAM_CHAT_ID`; staging's deploys go to the same chat with nothing to set. No migration,
no API route. See [`docs/telegram-messages.md`](docs/telegram-messages.md).

## System status (وضعیت سرویس‌ها)

`/admin/system-status` shows every background container (workers, API dispatcher, scheduler …), the periodic
work inside them, every scheduled job and every infrastructure check: running or not, last run, duration,
queue, last error. Each service reports itself; the `health-watchdog` container alerts on Telegram when one
stops, gets stuck, keeps restarting or keeps failing, and when it is back. Migration
`2027_01_06_service_status.sql`; no API route. See [`docs/system-status.md`](docs/system-status.md).

## Infrastructure watchdog (پایش زیرساخت)

The `health-watchdog` container (`cron/health-watchdog.php --loop`, `app/HealthWatchdog.php`) checks
every minute that the database answers, is fast, can still **write** (a full disk on the separate
database server shows up as MySQL «table is full» / «No space left» on its write probe), has free
connections and has not logged «disk full»; that this server's disks (and the database server's,
through its node-exporter: `HEALTH_WATCHDOG_NODE_EXPORTERS`) are below 80% / 90%; that the
app, smpp-bridge and any extra host:port answer; that the scheduler and the send queues are
moving (the API send queue within two minutes); that the clocks of this server and the database server
are right; and that the servers are not under pressure (CPU, memory, MySQL's running queries, slow or
failing API answers — the alert names the busiest API customers), and tells when one customer sends more than 600 API
requests in a minute (`HEALTH_WATCHDOG_TRAFFIC_WARN_PER_MINUTE`). With the API monitor on, it also alerts when one customer's
message API calls are slow, as nginx measured them ([`docs/customer-latency-alerts.md`](docs/customer-latency-alerts.md)). A failure (after two passes, an emergency at once) goes to the **same Telegram chat as every
other alert**, repeats at the alert repeat interval while it lasts, and a ✅ message follows when it
is fixed; a «✋ دیدم» button on each alert stops its repeats (until it gets worse or is fixed). It is independent of `AlertManager` and keeps alerting while the database is down; messages
Telegram did not take are retried. The scheduler job `health-watchdog-heartbeat` alerts if the
watchdog itself stops. Migration `db/migrations/2026_12_19_health_watchdog.sql`; `make
health-watchdog-test-alert`, `make health-watchdog-check`. The clock itself is synchronized with world time on each host by
`sudo ./ops/time-sync.sh`. Settings `HEALTH_WATCHDOG_*`. No API
route. See [`docs/health-watchdog.md`](docs/health-watchdog.md).

## Files changed outside a deploy, and error-500 summaries (هشدار تغییر فایل، خلاصه‌ی خطاهای ۵۰۰)

The `health-watchdog` container also sends two reports to the same Telegram chat. **Project files**: `deploy.sh` records git's list of the deployed files (and `.env`); a file changed, deleted or added afterwards is reported within about two minutes, once per change. `make integrity-check` lists the differences, `make integrity-accept` accepts them. See [`docs/file-integrity.md`](docs/file-integrity.md). **500 errors**: grouped by cause into one message, at most one per `SERVER_ERRORS_SUMMARY_SECONDS` (600) and down to one an hour while the same error goes on. See [`docs/server-error-alerts.md`](docs/server-error-alerts.md). No migration, no API route.

## Buying credit — ZarinPal

Any logged-in user can buy credit from `/buy-credit.php` — enter a number of SMS (or pick a suggested one), pay through ZarinPal, and credit lands on `user_.currentcredit` automatically once the payment is confirmed. Built against ZarinPal's real v4 REST API (endpoints and request/response shapes verified against their own sample code and official docs, not reconstructed from memory) — `app/zarinpal.php` handles the request/verify calls, `public/zarinpal-callback.php` is where ZarinPal redirects the user back to.

**The price follows the number of SMS** (`app/CreditPurchase.php`, [`docs/credit-purchase.md`](docs/credit-purchase.md), migration `2026_12_28_invoice_sms_count.sql`): count × the customer's own Hamrah-e Aval tariff is the product and is what the wallet gets; the invoice adds 10% VAT and «درآمد عمومی دولت» (40 Rial per SMS). The Android app's `POST /purchase` and the manual payment methods use the same formula.

**Important — the unit is Rial, not Toman.** ZarinPal's v4 API defaults to Rial unless a request explicitly opts into Toman; this integration never sends that opt-in, so the wallet, `ellsms_payments.amount_rial`, and every amount ELLSMS sends to ZarinPal are all unambiguously Rial. Don't introduce a Toman value anywhere in this path without converting it first.

Admin configures, from **Settings → پرداخت (زرین‌پال)**:
- Minimum purchase (in Rial before VAT; divided by the customer's tariff it gives the minimum number of SMS). A user can have its own minimum number of SMS: «حداقل تعداد خرید» on the user's page (`2026_12_29_user_min_purchase_count.sql`)
- Suggested numbers of SMS (comma-separated, shown as quick-pick buttons)
- Merchant ID, callback URL, and sandbox mode (test payments, no real money) — these three can also come from `.env`:
  ```
  ZARINPAL_MERCHANT_ID=xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx   # from https://next.zarinpal.com
  ZARINPAL_CALLBACK_URL=https://your-domain/zarinpal-callback.php
  ZARINPAL_SANDBOX=0                                            # 1 for test mode
  ```
  Settings (`ellsms_settings`) always wins over `.env` if both are set — same pattern as every other config in this project.

**Double-crediting is explicitly guarded against.** ZarinPal can call the callback URL more than once for the same payment (retries, a user refreshing the result page). The callback handler only credits an account on the specific database update that actually flips a payment row from `pending` to `paid` — a repeat hit finds the row already `paid`, does nothing, and shows "already processed" instead of adding credit twice.

## Buying credit — Saman (پرداخت الکترونیک سامان)

The same purchase pages (`/buy-credit.php`, invoices, subscriptions, reseller packages) can charge
through Saman Electronic Payment instead of ZarinPal. An admin picks the active gateway in
**Settings → پرداخت آنلاین**. The terminal number, callback URL and token lifetime are saved there
too (a saved value wins over `.env`). There is no public sandbox. The full flow — token, the
browser form SEP requires, callback, verify, amount check, and the rule that one bank receipt can
never credit two payments — is `docs/sep-payment.md`.

```
SEP_TERMINAL_ID=
SEP_CALLBACK_URL=https://your-domain/sep-callback.php
PAYMENT_DEFAULT_GATEWAY=sep
```

## پنل جدید ارسال — combined send panel

A single three-column page (`/new-send.php`) matching a reference design: message composer on the right (character/part counter, emoji insert, a Persian→Latin digit converter to save SMS parts, live preview, quick-send shortcut), recipient building in the middle (manual entry with a live valid/invalid split as you type, file upload, clipboard paste — all three funnel into the same textarea), and send-mode settings on the left. It doesn't duplicate logic — every mode routes to something that already existed:

- **ارسال مستقیم** (direct) → the same `dispatch_message()` call the regular Send page uses. A list longer than `import_sync_max_recipients()` goes through the import pipeline as a bulk job of type `onetomany` («پیامک انبوه»), never `p2p` — see [`docs/onetomany-sends.md`](docs/onetomany-sends.md).
- **ارسال دوره‌ای** (recurring) → `ellsms_schedule`, same as Schedules.
- **ارسال تدریجی** (gradual/throttled) → a new pacing mode on the bulk-send engine (`ellsms_bulk_jobs.throttle_count`/`throttle_minutes`): "send N rows every M minutes" instead of the worker's normal as-fast-as-it-can batching. p2p and smart jobs are unaffected — they simply don't set a throttle, so they keep the original behavior.

Two new per-user concepts came with this: a **do-not-contact list** (`/blacklist.php`, `ellsms_blacklist`) that the "فقط ارسال به لیست سفید" toggle filters against before sending, and **saved campaigns** (`ellsms_campaigns`) — a reusable sender+message template reloadable from a dropdown on the new panel.

## Opt-out «۱۱» / «۱۲» and the gateway's own confirmation

A recipient who texts 11 to a line stops receiving from it, 12 re-subscribes («لغو عضویت (۱۱)»,
`/line-optouts.php`). ELLSMS’s own confirmation is independently configurable per receiving gateway
via «سامانه پیامک تأیید ۱۱ / ۱۲ بفرستد» (off by default), with the existing global permission still required.
Migration `db/migrations/2026_12_31_gateway_system_optout_confirm.sql`. When a gateway sends the confirmation SMS itself, a platform admin switches on
«درگاه خودش پیامک تأیید می‌فرستد» for it on «درگاه‌های پیامک» (off by default) and sets its parts (1–3):
ELLSMS then sends none of its own, leaves new `11` blocking to the provider (no new local blacklist entry), charges the line's customer their Persian SMS price for every 11 / 12
(«بابت لغو پیامک (۱۱)» / «بابت دریافت مجدد پیامک (۱۲)» in «تاریخچه مالی»), counts the parts in admin-only SMS reports (financial ledger remains unchanged), and
keeps the amount as a debt until the next top-up when there is no credit. On a shared line the customer
who last messaged that recipient pays. Migration `db/migrations/2026_12_30_gateway_optout_confirm.sql`; no
API route or `.env` variable. Exact 11/12 templates are installed through `db/migrations/2027_01_01_line_optout_confirmation_texts.sql`. See [`docs/line-optouts.md`](docs/line-optouts.md).

## Opt-out footer — «افزودن لغو۱۱ به انتهای پیام»

A platform admin decides per user (**Users → user → «افزودن «لغو۱۱» به انتهای پیام»**, default on)
whether `لغو۱۱` is added on a new line at the end of every message that user sends from the panel —
«ارسال پیامک» (`/new-send.php`), the old send page (`/send.php`), «نظیر به نظیر», «پیامک هوشمند» (each
row), «ارسال با کد پستی», «ارسال منطقه‌ای» and LBA. Customers have no checkbox, only a read-only note.
It is skipped when the text already contains «لغو11»/«لغو ۱۱»/«لغو: ۱۱» (any digit set), so it is never
doubled, and it counts toward parts and cost. The API is not affected. Migrations
`db/migrations/2026_11_24_user_optout_suffix.sql` (per-user switch) and
`db/migrations/2026_11_23_import_job_optout_suffix.sql` (large P2P/smart files). See
[`docs/optout-suffix.md`](docs/optout-suffix.md).

## Bulk personalized sending — نظیر به نظیر and پیامک هوشمند

Two upload-a-spreadsheet features that share one engine (`ellsms_bulk_jobs` / `ellsms_bulk_items`, processed by the worker's `run_bulk_send_pass()`):

- **ارسال نظیر به نظیر** (`/p2p-send.php`) — column A is the mobile number, column B is that row's complete message text, already written out. Every row can say something completely different.
- **پیامک هوشمند** (`/smart-send.php`) — column A is the mobile number, column B is that row's message template written with `{column_name}` placeholders (e.g. `سلام {نام}، مبلغ {مبلغ} تومان`), and every column from C onward is a variable's value, named by its header in row 1. There's no separate template field in the panel — the whole thing lives in the spreadsheet, so different rows could even use different templates if you wanted. An unmatched placeholder is left literal in the message rather than silently going blank, so a typo in a column name is obvious immediately.

Both accept `.xlsx` or `.csv`. XLSX reading is a small hand-written parser in `app/xlsx_reader.php` (ZipArchive + SimpleXML, both PHP built-ins) rather than a Composer package — this project has no `vendor/` directory anywhere else, and the actual need is narrow (plain cell values, no formulas/styles). Requires the PHP `zip` extension, which `docker/Dockerfile` installs.

Uploads don't send synchronously — a large file sending row-by-row inside one HTTP request risks a PHP timeout. Instead the upload is parsed, costed against your credit up front, and queued; the worker (plus any `bulk-worker` replicas) claims rows in leased batches and sends them through the configured gateway, and the job page (`/messages/bulk-jobs?id=…`) shows live counts as clickable cards — with delivery states «تحویل‌شده», «تحویل‌نشده» (the delivery report says it never reached the phone) and «منتظر گزارش تحویل» apart from «ناموفق» (the send itself failed) and «باقی‌مانده» — and a click on any row opens that message's detail drawer, the same one as «لیست پیام‌های ارسالی» (`?_part=detail&m=<ref>`, limited to the job's own rows). **Each row reaches the provider at most once:** a timeout, an HTTP 5xx, an unreadable answer or a worker that lost the row mid-send fails it with an error code (`[BackendTimeout]`, `[SEND_UNCERTAIN]`, …) and raises an alert (`bulk_send_failed` / `bulk_send_uncertain`) instead of sending it again — the provider may already have it; an admin resends deliberately with «ارسال مجدد ناموفق‌ها». Only a request that provably never reached the provider (connection refused, HTTP 429) is retried. «ارسال مجدد ناموفق‌ها» leaves rows with an unknown outcome out unless a platform admin includes them, and each provider request can carry the tag `ellsms:<first>-<last>` (send variable `request_tag`; PishgamRayan `userTag`, migration `db/migrations/2026_11_18_pishgamrayan_user_tag.sql`) to check them in the provider's report. `cron/bulk-reconcile-provider-report.php` settles a job's `[SEND_UNCERTAIN]` rows from the provider's CSV export: the rows it lists become sent and are charged once (see the same doc). See [`docs/job-queue-architecture.md`](docs/job-queue-architecture.md#no-automatic-resend-for-bulk-items-at-most-once). Cancelling a job — from that page, the p2p/smart list, or, for gradual sends, the Schedules page — stops any rows still pending and releases the unspent credit reservation.

A P2P file larger than `SMS_SYNC_MAX_RECIPIENTS` rows waits at «منتظر تأیید» after loading until the user presses «ادامه و تأیید ارسال». When it does, the **support group** (the «تماس با ما» Telegram chat) gets an alert with the user, title, line, row count, cost and a link. A platform admin can tick **«ارسال خودکار نظیر به نظیر»** on a user (**Users → user**): that user's large P2P files then start sending as soon as they are loaded, without the confirmation (if the wallet or quota is short, the file stays «منتظر تأیید» and the support group is alerted with the reason). No public API route. Migration `db/migrations/2026_11_15_p2p_auto_send.sql`. See [`docs/p2p-auto-send.md`](docs/p2p-auto-send.md).

**ارسال مجدد ناموفق‌ها** — once a p2p/smart/gradual/one-to-many job has finished, its page offers a button that queues the failed rows (not cancelled or delivered ones) again as a new p2p job (a new `onetomany` job for a one-to-many send) with the same line and texts, on the original owner's account and credit (also when an admin clicks it), logged in `ellsms_failed_resends` and the audit log. No API scope. Needs `db/migrations/2026_11_15_failed_resends.sql`; cap `FAILED_RESEND_MAX_ITEMS`. See [`docs/failed-resend.md`](docs/failed-resend.md).

## Mobile & general UX polish

The panel now has a real mobile navigation drawer instead of stacking the entire sidebar above page content — as the nav grew past a dozen links, that stacking became genuinely unusable on a phone. Below 900px a hamburger button in the topbar slides the sidebar in from the right with a dismissible backdrop (tap outside, press Escape, or tap any link to close); above that it's the normal fixed sidebar. Other changes: form inputs are 16px to stop iOS Safari's auto-zoom-on-focus, buttons and nav items get larger touch targets on small screens, tables and cards tighten their padding progressively at 900px and 480px breakpoints, and every page (not just login) now has the same subtle brand-color background wash instead of a flat canvas. All of this lives in `public/assets/css/style.css` plus a small vanilla-JS toggle in `app/views/footer.php` — no framework, no build step.

## Public marketing site — landing, درباره ما, تماس با ما, راهنمای استفاده

`/index.php` (the site root) now shows `/landing.php` to anyone not logged in instead of bouncing straight to `/login.php` — the dashboard behavior for logged-in users is unchanged. Login is still reachable from the landing page's own CTA. Everything under this section is public, unauthenticated, and shares one chrome (`app/views/public_header.php` / `public_footer.php`) separate from the logged-in app shell in `app/views/header.php`.

- **Identity and type** — the public pages and the sign-in pages (login, «ثبت‌نام», «تأیید دومرحله‌ای», «خروج») use a white + graphite + turquoise identity (60 / 30 / 10): `#F8FAFA`/white surfaces, graphite `#25292B` type and bands, and the logo's cyan-turquoise `#11B8C5` for primary buttons (graphite text; `#087F8C` with white text on hover), icons and highlights — no blue or green in the UI, status colours unchanged. Type is Estedad (self-hosted, SIL OFL, `public/assets/fonts/estedad/`) with fluid `clamp()` headings; the official logo is shown in its own colours. Scoped to `.lp-body`, `.auth` and `.login-body`, so the logged-in panel keeps its own teal glass theme and Vazirmatn ([`docs/panel-ui-review.md`](docs/panel-ui-review.md#colours-and-glass-theme)). A reseller's host shows its own colour on the sign-in page (`--login-brand`). See [`docs/landing.md`](docs/landing.md#colours-public-site-and-sign-in-pages).
- **Sign-in page** (`/login.php`) — the home page's look (white bar, stone ground, graphite foot): the form (fields with icons, a Caps Lock hint, «ورود» with a spinner once submitted, a note that two-step sign-in asks for a code next) beside a slider of five real photographs that drift like a slow camera, each with a small animated piece of the panel over it; on phones the slider is a short banner above the form. A reseller's host shows its own colour and only the form. The two-step page counts down the code, the next SMS and a reached limit; admins set those limits in «تنظیمات» → «محدودیت‌های ورود دومرحله‌ای». See [`docs/login.md`](docs/login.md).
- **Home page** (`/landing.php`) — opens on the ecosystem scene: five service buildings joined by optical cables to a central DATIS plinth, with light running slowly along the cables, blinking server lights, live monitors, the DATIS mark switching on and off in the centre, five labels linking to the product lines, and the page's `<h1>` «یک اکوسیستم، برای همه نیازهای فناوری شما» with «مشاوره با کارشناسان» / panel login; then the graphite band «هر مشتری، پیام خودش» with a phone showing a sample message; showcases for SMS, cloud and AI; IT and telephony panels; customers; FAQ; and a consultation CTA. The nav is a full-width white bar with submenus for «محصولات» and «درباره ما», shared by all public pages. Motion is CSS, pauses off screen and stands still for reduced motion. Styles in `public/assets/css/home-hero.css` (scene and band) and `home.css` (the rest); pictures in `public/assets/img/home/`. Admin slides from Settings → اسلایدر صفحه‌ی اصلی (`/slides.php`) are not shown on the home page. See [`docs/landing.md`](docs/landing.md).
- **«محصولات و خدمات» on the home page** (nav link «محصولات» → `/landing.php#product-sms`, with a submenu of all five) — the company's five product lines, a section for each (`#product-sms`, `#product-cloud`, `#product-ai`, `#product-it`, `#product-voip`) with its full description and four sub-services: سامانه پیامکی و بازاریابی; خدمات ابری و زیرساختی (VPS، هاست و دامنه، فضای ذخیره‌سازی ابری); هوش مصنوعی و اتوماسیون (تولید محتوا با AI، اتوماسیون فرآیندها); خدمات فناوری اطلاعات (پشتیبانی شبکه، نصب سرور، پشتیبانی نرم‌افزار، مشاوره‌ی امنیت); تلفن و ارتباطات سازمانی (VoIP). Non-SMS lines link to «تماس با ما». Animated scenes in `app/views/landing_product_scenes/` (styles `landing-products.css`); the IT and telephony panels each open with a three-slide animated carousel (network fault-and-fix, VMs booting, threats stopped at the firewall; a call routed and answered, the IVR and queue, branches with call recording) that autoplays while on screen, pauses on hover and can be swiped. No migration. See [`docs/landing.md`](docs/landing.md#products-product-).
- **«مشتریان و همکاران»** — a `#customers` section on the landing page — one rail of monochrome logos that turn to full colour on hover/focus (speeds up with page scroll, glides to a stop on hover, drag/fling, larger tiles in the middle; `public/assets/js/landing-customers.js`, still list for reduced motion) — with a tile for each customer: the banks اقتصاد نوین, سرمایه, کارآفرین, سینا, ملی, پارسیان, گردشگری, the ministries آموزش و پرورش and ارتباطات و فناوری اطلاعات, and تپسی, اسنپ, دیجی‌کالا, دیوار, جابینجا. Logos live in `public/assets/img/customers/<slug>.(svg|webp|png|jpg)`; a customer with no file shows a monogram (grey, coloured on hover). See [`docs/landing.md`](docs/landing.md#مشتریان-و-همکاران-customers).
- **«منشی هوشمند» on the home page** — the AI showcase (`#product-ai`, a chat in which the secretary answers a customer) and an FAQ entry, both linking to `/guide.php#guide-ai-secretary`. Styles in `public/assets/css/landing-ai.css`, loaded only on that page through the public header's `$extraStyles`. See [`docs/landing.md`](docs/landing.md).
- **بسته‌های پیامک / pricing cards** (`/pricing.php` to manage; not shown anywhere at the moment, since the landing page's pricing section was removed) — a separate marketing-only table (`ellsms_pricing_packages`: name, credit amount, price in Rial, feature bullets, a "پیشنهاد ویژه" badge). Deliberately independent from the real purchase in `buy-credit.php` (one Rial paid before VAT = one Rial of credit) — this is just what's advertised.
- **راهنمای استفاده** — a public FAQ/guide page (`/guide.php`, plain `<details>`/`<summary>` accordion, no JS needed) backed by admin-editable articles (`/guide-admin.php`, `ellsms_guide_articles`). Body text is plain, rendered with `nl2br()` — no markdown parser, consistent with this project having no `vendor/` directory anywhere else.
- **درباره ما** (`/about`, `public/about.php`) — the company page: intro with an animated, layered hub of the five service areas around the brand core (radar dial, comets, curved beams with data packets, pointer parallax; the services light up in turn and each tile links to its card), «از پیامک، تا سبد کامل خدمات فناوری», the five service areas (پیامک، خدمات ابری، هوش مصنوعی، فناوری اطلاعات، تلفن و ارتباطات سازمانی), the trust of large organizations, mission and vision, and the core values, each with animated CSS/SVG icons and a sticky section bar. It is in the site nav as «درباره ما» with an icon submenu of those sections, and in both footers. Fixed HTML, no table or setting; styles in `public/assets/css/about.css`. See [`docs/about.md`](docs/about.md).
- **تماس با ما** (`/contact.php`) — shows an address/phone block from Settings → تماس با ما (hidden entirely if never configured) plus a ticket form. Submitting the form doesn't write to a table — `app/telegram.php` relays it as a chat message to a Telegram bot via the official `sendMessage` endpoint, using a Bot Token + Chat ID configured the same `.env`-with-Settings-override pattern as ZarinPal (`TELEGRAM_BOT_TOKEN` / `TELEGRAM_CHAT_ID`). Create the bot with `@BotFather`.

## Error pages (صفحه‌های خطا)

Every error (404 «اینجا هیچی نیست», 403, 500, 503 maintenance and the rest) shows one designed page: a sent message with the status code and an empty reply bubble. Apache's own errors reach it through `ErrorDocument` → `public/error.php`; pages of the app call `error_page($status, $message)`; `ErrorHandler` and maintenance mode render the same page. Scripts and API clients get plain text or JSON instead. No migration or setting; the `app` image has to be rebuilt once for the Apache part. The external nginx needs its own static page for when the panel's server is down (`ops/nginx/`, installed by hand). See [`docs/error-pages.md`](docs/error-pages.md).

## Legacy-style URL send API

`GET`/`POST /sms/url_send.html?username=...&password=...&originator=...&destination=...&content=...` — a single-message send endpoint shaped like the URL API a lot of other Iranian SMS panels already expose, so an integration written against one of those can point at ELLSMS with just a URL change. Authentication is the request's own `username`/`password` against the shared `user_` table (same check as logging into the panel, including requiring `ellsms_meta.panel_access`) — it does **not** use the browser session/cookie, every request stands alone. Sending itself goes through the exact same `dispatch_message()` as the regular Send page, so credit accounting, transport choice (gateway or legacy API) and send records are identical to a normal panel send.

The response is JSON: `{"status":"ok","reference_id":123456789,"error_code":null}` on success, or `{"status":"not ok","reference_id":null,"error_code":-2}` on failure. `error_code` is one of: `-1` missing parameter, `-2` authentication failed, `-3` account has no ELLSMS panel access, `-4` invalid destination, `-5` insufficient credit, `-6` the gateway rejected the send, `-7` originator not permitted, `-8` too many failed sign-ins (HTTP 429). Requests with the right password are not limited by rate (see [`docs/api-traffic-and-pressure.md`](docs/api-traffic-and-pressure.md)).

`reference_id` is a random 9-digit token, deliberately **not** the real `outbound_message.id` — handing back a raw sequential id would let a caller estimate the total number of messages the whole system has ever sent. The actual row id is still recorded in `ellsms_audit_log` alongside the token (action `api.url_send`), so support can trace a reported reference back to the real message if needed.

The `.html` extension is intentional, matching that same convention, not a typo — `public/sms/url_send.html` is real PHP, executed via an `AddHandler application/x-httpd-php .html` override that `docker/Dockerfile` scopes to just the `public/sms/` directory. **Because credentials travel as request parameters, always call this over HTTPS** (put the panel behind a TLS-terminating reverse proxy, per Production notes below) — anything else exposes the account password in transit and in plain server access logs.

## CSV exports

Every CSV the panel writes («صندوق دریافت», «لیست پیام‌های ارسالی», «گزارش مالی», count reports,
Telegram results, «شماره‌ها», reseller «مشتریان») passes each row through `csv_safe_row()`
(`app/bootstrap.php`): a cell starting with `=`, `+`, `-` or `@` gets a leading apostrophe so a
spreadsheet shows it as text instead of running it as a formula — an inbound SMS such as
`=HYPERLINK(…)` cannot run in the customer's Excel. See [`docs/csv-exports.md`](docs/csv-exports.md).

## Public API & webhooks

Phase 12 adds a small, versioned, tenant-scoped REST API (`/api/v1/*`) for customer integrations —
API keys, scopes, idempotent writes, and signed webhook delivery — completely separate from both
the panel's web session and the internal backend-platform HMAC scheme above. **Disabled by default**
(`API_ENABLED=0`) so every existing install is unaffected until an operator opts in. See
`docs/public-api.md` and `docs/webhooks.md` for the full reference, and
`docs/phase-12-final-report.md` for the acceptance-criteria record.
Requests are not limited by rate by default: they are counted per key and minute (migration
`db/migrations/2026_12_27_api_traffic.sql`) and the admin is alerted on Telegram when the servers come
under pressure; a limit on a customer's own plan still applies — [`docs/api-traffic-and-pressure.md`](docs/api-traffic-and-pressure.md).
Delivery status can be received by webhook (`message.delivered` / `message.undelivered`) or, for an
integration without a public HTTPS address, polled: `GET /api/v1/messages/{id}/state` (`messages:read`),
`GET /api/v1/otp/{id}/state` (`otp:send`) and `GET /api/v1/bulk-jobs/{id}/state` (`bulk:read`, paginated
per recipient) — see «Delivery state without webhooks» in `docs/public-api.md`; customers read it as
«وضعیت تحویل پیام (message state)» in the API guide PDF (§6), on `/integrations` and in `/guide.php`.
The three state routes answer `POST` as well as `GET`, and every message has one random 15-digit id shared by the panel
(«شناسه» in the send report) and the API (`recipients[].id`, `public_id` in the delivery webhooks):
`/messages/{id}/state` takes it for any message of the organization, however it was sent. It is not
stored — a keyed permutation of the row number (`message_id_key` in `ellsms_settings`, created by
`db/migrations/2026_11_14_message_id_key.sql`, never to be changed) — so old messages have one too; the old references (`D34`, `B12`) still work. The `id` of `POST /api/v1/messages` is a random
16-digit number (older sends keep their short id), shown in the panel as «شناسه‌ی API» in the send
report and on the message page — `app/ApiMessageIds.php`, `db/migrations/2026_11_13_api_message_public_id.sql`,
«Message ids» in `docs/public-api.md`.

**Send queue (`API_ASYNC_SMS=1`).** `POST /api/v1/messages` stores the request in one shared queue and
answers «ارسال شد» at once; the `api-dispatch-worker` container (`cron/api-dispatch-supervisor.php`)
keeps a pool of workers sending from it in parallel. The speed is set per gateway, on its page, in the card
«سرعت ارسال صف API»: concurrent connections (default `API_DISPATCH_MAX_INFLIGHT`) and messages per second
(default unlimited). A new request is always sent, even
to the same number; only a repeated `Idempotency-Key` / `client_message_id` is not. A refusal by the
gateway is a failed, free message in every report; an outcome the gateway never told is charged, never
resent, and refunded if proven unsent. The queue is the row «ارسال با API» of «مانیتورینگ صف‌ها»; a stopped
queue, unknown outcomes and refusals are alerted on Telegram. Migrations
`2027_01_03_api_dispatch.sql`, `2027_01_04_api_dispatch_parallel.sql` and
`2027_01_05_gateway_send_limits.sql`. See
[`docs/api-async-send.fa.md`](docs/api-async-send.fa.md).

**Live send speed (سرعت ارسال لحظه‌ای).** The top card of «مانیتورینگ صف‌ها» (`/admin/queue/monitor`, admins
only) shows how many messages per second are going out now, and the last minute, hour and today, per gateway
and per kind of send, refreshed every 2 seconds. Each card has a gauge and a ten-minute trend chart. The card under it, «استعلام وضعیت لحظه‌ای», does the same for the
API's message state requests: per route, the busiest customers, errors and the average answer time. Both count into small files in `storage/send-meter`, so
neither counting nor watching queries the message tables. No new API route, no migration, no setting. See
[`docs/send-meter.md`](docs/send-meter.md).

**Per-line MO / delivery-report forwarding.** Separately from webhooks, every line can call the
customer's own `http(s)` URL template — Vesal-compatible `${originator}`/`${content}`/`${status}`/
`${dl_time}` placeholders — for each message received on it and each final delivery report of a
message sent from it. Set by the line's owner or a platform admin on `/number-forwards.php`, delivered
by its own `number-forward-worker` service with retries. See `docs/number-forwarding.md`.

## Android app (اپلیکیشن اندروید)

A native Android app (separate repository **`ellsms-mobile`**) for customers, resellers and platform
admins, fixed to `https://datisrayan.com` (HTTPS only, optional fingerprint / PIN app lock): it signs in with the panel username and password (plus SMS / Google Authenticator when the
account has a second step) and keeps a per-device token. Dashboard, sending (with cost preview and
scheduling), sent / received messages, contacts, balance, notifications, tickets and the admin
overview are native screens, and so is every kind of send — bulk from an Excel/CSV/TXT file, a
contact group or a list (simple, p2p, smart; now or gradual) with the bulk report, «ارسال با کد پستی»,
«ارسال منطقه‌ای» and «ارسال مکان‌محور» with the area drawn on a map (`app/MobileBulk.php`,
`app/MobileRegional.php`), credit purchase (the bank page in the app's web view through
`/mobile/pay`) and the operator report (`app/MobilePurchase.php`). Platform admins also get «مرکز پایش API» with
live charts, «مانیتورینگ صف‌ها», alerts, and each user's profile with its account actions — credit, password,
role, switches, minimum purchase (`app/MobileAdmin.php`, [`docs/mobile-admin.md`](docs/mobile-admin.md)); every other panel page opens inside the app already signed in, through a
one-time `/mobile/sso?code=…` hand-off, with the panel's sidebar and top bar hidden. Background checks
notify the phone of new panel notifications and received SMS. Its API is `/api/mobile/v1/*`
(`public/api/mobile.php`, `app/MobileApi.php`, `app/MobileApp.php`) — separate from the API-key
`/api/v1`. Settings `MOBILE_API_ENABLED` (default on), `MOBILE_TOKEN_TTL_DAYS`,
`MOBILE_API_RATE_LIMIT_PER_MINUTE`; migrations `db/migrations/2026_12_01_mobile_app.sql` and `2026_12_02_mobile_uploads.sql`. The sidebar
menu is now built by `panel_nav()` (`app/PanelNav.php`) so the app shows exactly the same menu. See
[`docs/mobile-app.md`](docs/mobile-app.md).

## Plans, subscriptions & quotas

Phase 13 adds a SaaS control plane — plans, subscriptions, per-organization entitlements and usage
quotas, with a plan-aware public API. It is a third authorization layer that sits beside (never
inside) RBAC and API scopes: an owner cannot bypass a plan limit, a paid plan grants no permission,
and platform administration is never governed by any customer's plan.

**Disabled by default** (`BILLING_ENABLED=0`): every entitlement passes, every limit is unlimited,
and the quota subsystem writes no rows, so an existing install is completely unaffected until an
operator opts in. Enablement requires running `make billing-backfill` first, which grandfathers every
existing organization onto an unlimited `legacy` plan. See `docs/plans-and-entitlements.md`,
`docs/billing-operations.md`, and `docs/phase-13-final-report.md`.

## Resellers, organizational customers & menu access

Modeled on the Negar platform. A platform admin marks an account as a **reseller** (نماینده) or an
**organization** (مشتری سازمانی). The account can then create its own sub-accounts within a quota,
following Negar's rules:

- a level-0 reseller may create sub-resellers;
- an organization creates only sub-organizations, and those cannot have sub-accounts.

From **زیرمجموعه‌ها** (`/subaccounts.php`) the parent:

- gives credit to its sub-accounts and takes it back;
- puts each on one of its **named tariffs** (exact Rial prices, never below its own; the old
  percentage field was removed — see `docs/resellers-and-menu-access.md`);
- sets expiry, suspends them and resets passwords;
- shares its lines with them;
- reads their sending report and can enter their panel.

A reseller is paid the tariff difference on its sub-accounts' sends once a day (`make reseller-profit`;
the worker does it hourly). Every customer sees its own price per segment, per line, operator and
encoding, on **«تعرفه من»** (`/my-tariff.php`, under «مالی»), computed the same way a send is charged.

Separately, an admin — or a parent for its sub-accounts — decides which **menus** a user sees, through
roles plus per-user exceptions. A closed menu leaves the sidebar, its pages answer 403 and the
matching API routes are refused. A sub-account never sees more than its parent.

Apply `db/migrations/2026_10_12_customer_hierarchy.sql`. Until an account is configured, nothing
changes for it. See `docs/resellers-and-menu-access.md`.

### Reseller panel (پنل نمایندگی)

A reseller works in its own panel at **/reseller** (after `db/migrations/2026_10_24_reseller_panel.sql`):
dashboard, customers with search filters and CSV export, **named tariffs** (a price per operator and
Persian/Latin text, never below the reseller's own price; profit follows the exact prices recorded in
each send's price snapshot), **packages** it gives or sells online (credit, tariff, validity, quota),
**gift and discount codes**, finance and profit, its customers' **tickets**, **announcements**, a
**sign-up link** whose requests it approves, **staff accounts** with permissions, and a **white-label
brand on its own host name** (name, logo, colour; only its own tree signs in there). Customers buy
their reseller's packages on **/billing/packages**. See `docs/reseller-panel.md`.

## Developer Commands

A `Makefile` wraps the commands below so a new developer doesn't need to read `app/`/`docker/` to
get going — run `make help` for the full list with descriptions. Composer continues to own the
PHPUnit-related commands (`composer test`); `make test` just delegates to it.

| What | Command | Notes |
|---|---|---|
| Install test dependencies | `composer install` (or `make composer-install`) | Dev-only — see "Composer & dependencies" below |
| Lint (PHP syntax check) | `make lint` | Checks every `.php` file under `app/`, `public/`, `cron/`, `tests/`; exits non-zero on any parse error |
| Run tests | `make test` or `composer test` | Runs the PHPUnit suite from STEP 14 (`tests/Unit/`); both commands are equivalent, use whichever fits your workflow |
| Lint + tests together | `make check` | Runs lint, then tests — stops at the first failure |
| Build the Docker image | `make docker-build` | `docker compose build` |
| Start the app (+ worker) | `make up` | `docker compose up -d` |
| Stop | `make down` | `docker compose down` — stops containers, touches no data (ELLSMS has no DB volume of its own) |
| App logs | `make logs` | Tails the `app` container |
| Worker logs | `make worker-logs` | Tails the `worker` container — this is where scheduled/bulk/auto-reply activity shows up |
| Run one worker pass | `make worker-once` | Runs `php cron/worker.php --once` in a throwaway container. Safe to run even while the persistent worker service (started by `make up`) is also running — Phase 4's atomic per-row claiming (`docs/job-queue-architecture.md`) makes concurrent workers safe by construction; running both is redundant/wasted work, not unsafe. The Docker worker service remains the one authoritative way the worker runs continuously; this is for one-off manual runs. |
| Queue health | `make jobs-status` | Read-only status/lease/retry counts across bulk items, bulk jobs, schedules, auto-reply log — see `docs/job-queue-architecture.md` |
| List stuck/expired-lease rows | `make jobs-recover` | Read-only — every row it lists is already self-healing on the next normal worker tick; this is for visibility |
| Force-recover stuck rows | `make jobs-recover-force` | Clears expired leases immediately so the next tick reclaims them right away, instead of waiting on worker timing. Never touches a row whose lease is still valid |
| Inspect the ELLSMS schema | `make db-schema-show` | Read-only — just prints `db/ellsms_extra.sql`, no DB connection made |
| List ELLSMS tables in the live DB | `make db-tables` | Read-only `SHOW TABLES LIKE 'ellsms\_%'` — needs `.env` and a reachable database |
| Apply the ELLSMS schema | `make db-schema-apply` | **Mutation.** Every statement in `db/ellsms_extra.sql` is `CREATE TABLE IF NOT EXISTS`/guarded `ALTER TABLE`/`ON DUPLICATE KEY UPDATE`, so it's safe to re-run — but it is a real write against the shared database. Never run automatically by any other command, by `make up`, or by container startup (`docker/entrypoint.sh` only ever touches the filesystem). Read `docs/database-audit.md` before adding anything to this file. |
| Inspect Phase 2 migrations | `make db-migrations-show` | Read-only — prints every file under `db/migrations/`, no DB connection made |
| Apply Phase 2 migrations | `make db-migrations-apply` | **Mutation.** Applies every `db/migrations/*.sql` file in order (2FA hardening, rate limiting, password-verifier infrastructure — see `db/migrations/README.md`). Same safety properties and the same "never automatic" rule as `db-schema-apply`. |

### Composer & dependencies

Composer is currently used **only** for development/testing dependencies (PHPUnit) —
`require-dev` in `composer.json`, nothing in `require` beyond a PHP version floor. The production
application itself does not require `vendor/` to exist or run; every page and the worker run on
plain PHP with no autoloader dependency, exactly as before this was introduced. That would only
change in a deliberate future phase, not silently.

Test coverage today is deliberately narrow: pure, side-effect-free business logic that's safe to
test without a database or the backend API — phone-number/originator normalization, SMS part
costing, the Jalali calendar conversion, per-operator detection, auto-reply matching/templating,
and `Logger`'s redaction rule. See `docs/technical-debt.md` for what's still untested and why (most
of it needs either a test database or a mocked backend API, neither of which exists yet).

## Production notes

- Put the panel behind HTTPS (Caddy/nginx reverse proxy in front of ports 8080 and 8081, see `docs/zero-downtime-deploy.md`), **and set
  `TRUSTED_PROXY_IPS`** to that proxy's address/CIDR (`.env`) — without it, HTTPS detection and
  rate-limit IP resolution fall back to trusting only the direct connection (safe, but not what a
  reverse-proxied deployment wants). See `docs/production-hardening.md`.
- Before deploying: `make config-check`, then `make predeploy-check`. After deploying:
  `make smoke-test URL=https://your-domain`. See `docs/production-hardening.md` for the full
  checklist and `docs/phase-10-final-report.md` for the production-readiness decision (backend HMAC
  verification is still PARTIAL — no verifier exists on the backend platform side of this
  integration; do not treat request signing as an active control until one does).
- The SHA-256 password hashing is a known weak point inherited from the backend platform's current placeholder implementation — track any migration to real hashing on that side and update `backend_hash_password()` / `backend_verify_password()` in `app/bootstrap.php` alongside it.
- Backup/restore/disaster-recovery is now built (Phase 11): `make backup`, `make restore
  BACKUP=<id>`, `make restore-test BACKUP=<id>`, `make backup-status`, `make dr-drill`. Restore is
  **CLI-only** — no web/admin restore button exists or should exist. See
  `docs/backup-and-disaster-recovery.md` for the full reference (encryption, retention, RPO/RTO,
  offsite guidance) and `docs/production-runbook.md` for the release deployment sequence and
  migration rollback matrix. No backup schedule is installed automatically — see that doc's
  scheduled-backup section before relying on this in production.

## A note on the shared infrastructure's real names

ELLSMS's own code, UI, and this README deliberately avoid naming the specific backend project it connects to — all of that lives in `.env`, which you fill in with your deployment's real values (network name, database host/name/credentials, API URL). One thing that's outside ELLSMS's control: the shared **database itself** was created and named by the backend platform's own setup, not by ELLSMS — whatever that name is, it shows up in connection strings and `docker exec` commands by necessity, since that's the literal database being connected to. Renaming it would mean coordinating a migration on the backend side too, which is outside this project's scope unless you'd like that done separately.

## Project layout

```
app/                bootstrap (shared-DB connection, backend-compatible auth), backend API client, layout views
public/             web root — pages, assets (logo/css), bootstrap-admin.php
cron/worker.php     scheduler loop (runs in the worker container)
db/ellsms_extra.sql supplementary ELLSMS tables — never touches the backend's own tables
docker/             PHP-Apache image
deploy.sh           git pull + only what the changed files need (workers restart, migrations, image rebuild); --full, --plan
```

## Documentation index

Every feature and service has its own page under `docs/`. **When a service is added or changed, its
doc page, this README (its section and this index), `docs/openapi-v1.yaml` / `docs/public-api.md`
for API routes, `docs/scheduler.md` for periodic jobs, and `.env.example` for new settings are
updated in the same change** — see `CLAUDE.md`.

**Architecture & platform**
[architecture](docs/architecture.md) ·
[service-boundaries](docs/service-boundaries.md) ·
[multi-tenancy-architecture](docs/multi-tenancy-architecture.md) ·
[rbac-architecture](docs/rbac-architecture.md) ·
[job-queue-architecture](docs/job-queue-architecture.md) ·
[scheduler](docs/scheduler.md) ·
[database-audit](docs/database-audit.md) ·
[database-migrations](docs/database-migrations.md) ·
[remote-db](docs/remote-db.md) ·
[font-integration](docs/font-integration.md) ·
[error-pages](docs/error-pages.md) ·
[file-integrity](docs/file-integrity.md) ·
[server-error-alerts](docs/server-error-alerts.md) ·
[panel-ui-review](docs/panel-ui-review.md)

**Sending & gateways**
[sms-gateway-connectors](docs/sms-gateway-connectors.md) ·
[smpp-gateway](docs/smpp-gateway.md) ·
[gateway-part-limits](docs/gateway-part-limits.md) ·
[number-gateway](docs/number-gateway.md) ·
[operator-gateways](docs/operator-gateways.md) ·
[sms-callbacks](docs/sms-callbacks.md) ·
[provider-response-normalization](docs/provider-response-normalization.md) ·
[provider-health-model](docs/provider-health-model.md) ·
[provider-outage-handling](docs/provider-outage-handling.md) ·
[mnp-operator-resolution](docs/mnp-operator-resolution.md) ·
[bulk-provider-batching](docs/bulk-provider-batching.md) ·
[many-to-many-batching](docs/many-to-many-batching.md) ·
[large-import-architecture](docs/large-import-architecture.md) ·
[aimed-bulk](docs/aimed-bulk.md) ·
[regional-bulk](docs/regional-bulk.md) ·
[queue-cancellation](docs/queue-cancellation.md) ·
[failed-resend](docs/failed-resend.md) ·
[onetomany-sends](docs/onetomany-sends.md) ·
[queue-monitor](docs/queue-monitor.md) ·
[send-meter](docs/send-meter.md) ·
[bulk-archive-workflow](docs/bulk-archive-workflow.md) ·
[prohibited-words](docs/prohibited-words.md) ·
[line-optouts](docs/line-optouts.md) ·
[optout-suffix](docs/optout-suffix.md)

**Lines & services**
[numbers](docs/numbers.md) ·
[number-shop](docs/number-shop.md) ·
[shared-numbers](docs/shared-numbers.md) ·
[service-lines](docs/service-lines.md) ·
[number-forwarding](docs/number-forwarding.md) ·
[shared-otp](docs/shared-otp.md) ·
[shared-service](docs/shared-service.md) ·
[lba](docs/lba.md) ·
[voice-messages](docs/voice-messages.md) ·
[bale-gateways](docs/bale-gateways.md) ·
[bale-channel](docs/bale-channel.md) ·
[telegram-user-service](docs/telegram-user-service.md) ·
[whatsapp-service](docs/whatsapp-service.md) ·
[ai-engines](docs/ai-engines.md) ·
[ai-secretary](docs/ai-secretary.md) ·
[ai-data](docs/ai-data.md) ·
[ai-outreach](docs/ai-outreach.md) ·
[ai-roadmap](docs/ai-roadmap.md) ·
[webengage](docs/webengage.md) ·
[telegram-invoice-bot](docs/telegram-invoice-bot.md) ·
[telegram-messages](docs/telegram-messages.md)

**Pricing, wallet & billing**
[sms-pricing](docs/sms-pricing.md) ·
[gateway-price-matrix](docs/gateway-price-matrix.md) ·
[price-changes](docs/price-changes.md) ·
[cost-preview](docs/cost-preview.md) ·
[rial-currency](docs/rial-currency.md) ·
[wallet-architecture](docs/wallet-architecture.md) ·
[financial-log](docs/financial-log.md) ·
[statement](docs/statement.md) ·
[usage](docs/usage.md) ·
[message-cost](docs/message-cost.md) ·
[delivery-based-billing](docs/delivery-based-billing.md) ·
[delivery-states](docs/delivery-states.md) ·
[ai-billing](docs/ai-billing.md) ·
[credit-purchase](docs/credit-purchase.md) ·
[manual-payments](docs/manual-payments.md) ·
[financial-commerce](docs/financial-commerce.md) ·
[sep-payment](docs/sep-payment.md) ·
[plans-and-entitlements](docs/plans-and-entitlements.md) ·
[billing-operations](docs/billing-operations.md)

**Customers, resellers & access**
[user-admin-header](docs/user-admin-header.md) ·
[change-mobile](docs/change-mobile.md) ·
[vip-customers](docs/vip-customers.md) ·
[p2p-auto-send](docs/p2p-auto-send.md) ·
[resellers-and-menu-access](docs/resellers-and-menu-access.md) ·
[reseller-panel](docs/reseller-panel.md) ·
[customer-profile](docs/customer-profile.md) ·
[low-credit-alerts](docs/low-credit-alerts.md) ·
[system-account](docs/system-account.md) ·
[registration](docs/registration.md) ·
[profile-kyc](docs/profile-kyc.md) ·
[admin-impersonation](docs/admin-impersonation.md) ·
[landing](docs/landing.md) ·
[login](docs/login.md) ·
[about](docs/about.md) ·
[guide-hub](docs/guide-hub.md)

**API & integrations**
[public-api](docs/public-api.md) ·
[openapi-v1.yaml](docs/openapi-v1.yaml) ·
[webhooks](docs/webhooks.md) ·
[api-async-send](docs/api-async-send.fa.md) ·
[api-async-send-acceptance](docs/api-async-send-acceptance.fa.md) ·
[api-dispatch-stop-signal](docs/api-dispatch-stop-signal.fa.md) ·
[api-state-compatibility](docs/api-state-compatibility.fa.md) ·
[message-state-tehran](docs/message-state-tehran.fa.md) ·
[api-monitor](docs/api-monitor-fa.md) ·
[api-monitor-production](docs/api-monitor-production-fa.md) ·
[api-ip-allowlist](docs/api-ip-allowlist.md) ·
[integrations-guide](docs/integrations-guide.md) ·
[integrations/GUIDE.fa.md](integrations/GUIDE.fa.md) ·
[mobile-app](docs/mobile-app.md) ·
[mobile-admin](docs/mobile-admin.md)

**Operations, observability & security**
[production-runbook](docs/production-runbook.md) ·
[production-hardening](docs/production-hardening.md) ·
[production-deployment-handoff](docs/production-deployment-handoff.md) ·
[zero-downtime-deploy](docs/zero-downtime-deploy.md) ·
[staging](docs/staging.md) ·
[backup-and-disaster-recovery](docs/backup-and-disaster-recovery.md) ·
[alerting](docs/alerting.md) ·
[system-status](docs/system-status.md) ·
[health-watchdog](docs/health-watchdog.md) ·
[customer-latency-alerts](docs/customer-latency-alerts.md) ·
[api-traffic-and-pressure](docs/api-traffic-and-pressure.md) ·
[gateway-rejection-alerts](docs/gateway-rejection-alerts.md) ·
[daily-report](docs/daily-report.md) ·
[login-alerts](docs/login-alerts.md) ·
[observability-and-performance](docs/observability-and-performance.md) ·
[observability-cardinality](docs/observability-cardinality.md) ·
[observability-dod-checklist](docs/observability-dod-checklist.md) ·
[slo-latency-targets](docs/slo-latency-targets.md) ·
[reporting-scalability](docs/reporting-scalability.md) ·
[message-parts](docs/message-parts.md) ·
[daily-metadata-aggregation](docs/daily-metadata-aggregation.md) ·
[mysql-performance-audit](docs/mysql-performance-audit.md) ·
[sms-load-testing](docs/sms-load-testing.md) ·
[capacity-load-test-2026-08-31](docs/capacity-load-test-2026-08-31.md) ·
[security-review](docs/security-review.md) ·
[password-security](docs/password-security.md) ·
[csv-exports](docs/csv-exports.md) ·
[technical-debt](docs/technical-debt.md)

**Panel reports**
[dashboard](docs/dashboard.md) ·
[status-report](docs/status-report.md) ·
[operator-reports](docs/operator-reports.md) ·
[sender-report](docs/sender-report.md) ·
[reporting-scalability](docs/reporting-scalability.md) ·
[daily-metadata-aggregation](docs/daily-metadata-aggregation.md)

**User flows** — [docs/flows/](docs/flows/) (authentication, send, bulk, scheduled, auto-reply, credit, payment)

**Reports (historical record)**
phase reports [1](docs/phase-1-final-report.md) · [2](docs/phase-2-final-report.md) ·
[3](docs/phase-3-final-report.md) · [4](docs/phase-4-final-report.md) · [5](docs/phase-5-final-report.md) ·
[6](docs/phase-6-final-report.md) · [7](docs/phase-7-final-report.md) · [8](docs/phase-8-final-report.md) ·
[9](docs/phase-9-final-report.md) · [10](docs/phase-10-final-report.md) · [11](docs/phase-11-final-report.md) ·
[12](docs/phase-12-final-report.md) · [13](docs/phase-13-final-report.md) ·
[admin-impersonation](docs/admin-impersonation-final-report.md) ·
[cost-preview](docs/cost-preview-final-report.md) ·
[customer-profile](docs/customer-profile-final-report.md) ·
[financial-commerce](docs/financial-commerce-final-report.md) ·
[scale-continuation](docs/scale-continuation-final-report.md) ·
[sms-gateway-connectors](docs/sms-gateway-connectors-final-report.md) ·
[sms-gateway-connectors closure](docs/sms-gateway-connectors-closure-report.md) ·
[sms-gateway-status-batch closure](docs/sms-gateway-status-batch-closure-report.md) ·
[sms-pricing](docs/sms-pricing-final-report.md) ·
[delivery-runtime-reporting closure](docs/delivery-runtime-reporting-closure.md) ·
[td-070 restore safety](docs/td-070-restore-safety-closure.md)
