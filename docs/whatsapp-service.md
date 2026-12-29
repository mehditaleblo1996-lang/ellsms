# WhatsApp service («ارسال با واتس‌اپ»)

Customers link **their own WhatsApp number** by scanning a QR code and send from it:

- on a page of its own (`/whatsapp/send`): text and/or one picture or file, to a list of numbers;
- **together with an SMS or an OTP**, by ticking «به واتس‌اپ گیرندگان هم بفرست»;
- through the public API (`/api/v1/whatsapp/*`, or `"whatsapp": true` on `/messages` and `/otp`).

Every message is followed to sent → delivered → read, or failed with a reason.

This is the **unofficial** connection (WhatsApp Web's protocol, through the
[Baileys](https://baileys.wiki) library). It breaks WhatsApp's terms of service and a number can be blocked
for it, so the pages say so and the limits below exist. The official Cloud API is the planned next stage;
it is not part of this service.

## Pages

| Page | Who | What |
|---|---|---|
| `/whatsapp/accounts` «شماره‌های واتس‌اپ» | customer | link (QR), status, disconnect |
| `/whatsapp/send` «ارسال با واتس‌اپ» | customer | send, list, one send's report, CSV, pause / resume / cancel |
| `/admin/whatsapp` «سرویس واتس‌اپ» | platform admin | switch, tariff, default limits, per-customer activation / limits / prices, worker health, all numbers |

## Architecture

```
 panel (PHP, app/WhatsApp.php)                  wa-worker (Node.js + Baileys, wa-worker/)
 ─────────────────────────────                  ─────────────────────────────────────────
 link request row ─────────────────────────────▶  QR codes, pairing, encrypted session
 campaigns + messages (worst case reserved) ───▶  look the number up, send, pace, limits
 settle pass in `worker` (cron/worker.php): ◀───  sent / delivered / read / failed
   charge, release, webhooks, notices
                     └──────── shared MySQL: ellsms_wa_* tables ────────┘
```

**One container serves every customer.** It is deliberately not one container per customer: the panel would
need control of Docker (root on the host), and each number costs only a few MB in a shared process. There is
no browser. Only one instance works at a time, held by the MySQL lock `ellsms-wa-worker`; WhatsApp closes a
session opened twice.

Linked numbers stay connected while the service is on, because an OTP cannot wait for a connection. After a
restart they reconnect a few at a time.

Schema: `db/migrations/2027_01_10_whatsapp_service.sql`.

## Setup

1. Deploy. `./deploy.sh` applies the migration, then builds and starts `wa-worker`. No API credentials are
   needed. The server must be able to reach WhatsApp (`web.whatsapp.com`, `*.whatsapp.net`).
2. Open **/admin/whatsapp**. The worker should be online and the encryption key set (it is derived from
   `SMS_GATEWAY_MASTER_KEY` unless `WHATSAPP_SESSION_KEY` is given).
3. Set the tariff, then switch the service on. It is **off** by default.
4. Enable it for each customer under «فعال‌سازی برای کاربر», optionally with their own limits and prices.
5. The customer links a number on «شماره‌های واتس‌اپ»: *WhatsApp › Linked devices › Link a device*.

Settings in `.env`, all optional:

| Variable | Meaning |
|---|---|
| `WHATSAPP_SESSION_KEY` | 64 hex characters sealing the sessions. Changing the key disconnects every number. |
| `WHATSAPP_DEVICE_NAME` | Name shown under «دستگاه‌های متصل» (default `ELLSMS Panel`) |
| `WHATSAPP_PROXY` | HTTP proxy for the worker, `http://[user:pass@]host:port` |

## Tariff and money

Three prices, in rial: OTP (`wa_price_otp`, default 10), text (`wa_price_text`, 10) and picture / file
(`wa_price_media`, 20). A customer's own price replaces the default. The defaults are placeholders: set your
real tariff before switching the service on.

`price × recipients` is reserved when a send is created (wallet reference `whatsapp_campaign`). Each message
WhatsApp accepted is charged; the rest is released. Failed, cancelled and interrupted messages cost nothing.
Platform admins send for free.

## Together with an SMS or OTP

The SMS is sent as always; the WhatsApp copy is queued **after the SMS was accepted** and never affects it. If
the copy cannot be queued (no number linked, no credit), the SMS has still gone out and the page or API says why.

| Where | How |
|---|---|
| «ارسال پیامک» (`/new-send.php`, `/send.php`): direct, gradual | the tick |
| The same pages: scheduled / recurring | the tick; a copy is queued each time the schedule runs (`ellsms_wa_schedules`), once per run |
| «کد تایید اشتراکی» box | the tick; the copy is an OTP |
| `POST /api/v1/messages`, `POST /api/v1/otp` | `"whatsapp": true` |

- The option appears only for a customer who may use the service and has a number linked.
- The copy has the text as typed, without «لغو۱۱».
- Numbers that unsubscribed from the SMS line get no copy (OTPs are exempt, like their SMS).
- More than 30 recipients (`wa_promo_warn_threshold`) need the risk acknowledgement, checked before
  anything is sent.
- A direct or gradual send above `SMS_SYNC_MAX_RECIPIENTS` (100) becomes a file import that is confirmed
  later, so it cannot carry a copy; the form says to use «ارسال با واتس‌اپ».
- Not offered for file, peer-to-peer, smart and bulk-API sends, nor in the mobile app.

## Limits against blocking

| Guard | Default |
|---|---|
| Messages per number per day | 50 |
| Gap between two messages (+ up to 30 %) | 15 s |
| Linked numbers per customer | 1 |
| Promotional, or more than 30 recipients | explicit acknowledgement |
| WhatsApp refuses new chats (error 463) | number paused until WhatsApp's own end time, or 15 minutes if it gives none |
| Too many requests (429) | number paused for 1 hour |

- An OTP goes first and waits only 3 s after the previous message. One nobody could send within 5 minutes
  fails with `no_account`.
- A message whose outcome is unknown fails with `interrupted` and is never sent again, since that could
  deliver it twice.
- Queued messages of a customer without any linked number for a day fail with `no_account`.

No limit makes unwanted messages safe: blocks follow reports by recipients.

## Sessions and privacy

- The session (credentials and Signal keys) is stored encrypted, AES-256-GCM, and only the worker reads it.
  Treat a database dump **plus** the key as access to the customers' WhatsApp.
- «قطع اتصال» removes the device from the customer's WhatsApp and wipes the session. The customer can also
  remove it on the phone.
- When WhatsApp or the phone ends a session, the customer gets a panel notification (`whatsapp.disconnected`).
  WhatsApp also ends it when the phone has not opened WhatsApp for about two weeks.
- Received messages are never stored or shown. A sent message's content is kept encrypted for 72 hours, for
  recipients whose device asks for it again.
- «خوانده شد» never arrives from recipients who switched read receipts off.

## Public API (`whatsapp:send` / `whatsapp:read`)

| Method | Path | Notes |
|---|---|---|
| GET | `/api/v1/whatsapp/accounts` | linked numbers (masked), today's usage; prices in `meta` |
| POST | `/api/v1/whatsapp/messages` | `{"to", "text", "kind"?: "otp"\|"notify"\|"promo", "account_id"?, "client_message_id"?, "acknowledge_block_risk"?}` → **202**, `queued`. `kind` defaults to `otp` |
| GET | `/api/v1/whatsapp/messages/{id}` | `queued`, `sending`, `sent`, `delivered`, `read`, `failed`, `cancelled` |

On `POST /messages` (`whatsapp`, `whatsapp_kind`: `notify` by default or `otp`, `acknowledge_block_risk`) and
`POST /otp` (`whatsapp`) the key needs `whatsapp:send` **as well**, otherwise 403 and nothing is sent. The
answer gains `whatsapp`: `{"status": "queued", "campaign_id", "message_ids", "max_cost"}` or
`{"status": "not_queued", "reason", "message"}`. `message_ids` is empty above 100 recipients.

Webhooks: `whatsapp.message.sent` / `.delivered` / `.read` / `.failed`, once each and in that order.

Error codes: `not_on_whatsapp`, `account_limited`, `rate_limited`, `rejected`, `no_account`, `media_missing`,
`interrupted`, `error`.

## Troubleshooting

| What you see | Cause and fix |
|---|---|
| Worker «خاموش» | `docker compose up -d wa-worker`, then `docker compose logs wa-worker` |
| No QR appears | The server cannot reach WhatsApp (try `WHATSAPP_PROXY`), or the library is outdated (below) |
| Key «تنظیم نشده» | Neither `WHATSAPP_SESSION_KEY` nor `SMS_GATEWAY_MASTER_KEY` reaches the container |
| Many `account_limited` | WhatsApp restricted the number: send less, and only to people who know it |
| Log: «another instance is running» | A second worker is up; it takes over when the first stops |

**Updating Baileys.** WhatsApp changes its protocol, so an old version stops working or misses security fixes.
Follow <https://github.com/WhiskeySockets/Baileys/security/advisories>, raise the pinned version in
`wa-worker/package.json`, run the tests, and try linking and sending with a test number before deploying.

## Tests

- `tests/Integration/WhatsAppServiceTest.php`, `tests/Integration/WhatsAppApiTest.php` — the panel and API.
- `cd wa-worker && npm ci && WA_TEST_DB_HOST=127.0.0.1 npm test` — the worker, against a real database with
  the ELLSMS schema and a fake WhatsApp client.
