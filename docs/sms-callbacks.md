# Provider push callbacks: `/mo` and `/delivery`

ELLSMS can receive inbound SMS (MO) and delivery reports (DLR) that the SMS provider **pushes** to it, with the same URL shapes the backend platform used. A provider panel only needs the new host. Code: `app/Sms/GatewayCallbacks.php`, entrypoints `public/mo.php` and `public/delivery.php`.

## Inbound SMS (MO)

```
GET|POST https://<host>/mo?from=989197684063&to=5000435800&content=test
```

| Parameter | Accepted names |
|---|---|
| sender | `from`, `originator`, `sender`, `src`, `source`, `source_addr`, `mobile`, `msisdn` |
| line | `to`, `destination`, `receiver`, `dst`, `dest`, `destination_addr`, `line`, `number`, `privateNumber` |
| text | `content`, `text`, `message`, `body`, `msg`, `sms`, `short_message` |
| optional | `id` (provider message id, used for de-duplication), `time` / `dateTime` (receive time; no zone = Tehran), `coding` (`8`/`ucs2` = UCS-2 hex text), `gateway` (gateway code or id) |

Parameters can arrive as a query string, a form body or a JSON body. The message is stored in `ellsms_inbound_messages`, so the inbox, auto-reply, webhooks and number forwarding handle it exactly like a polled one. Gateway: `?gateway=` if given, else the gateway of the line's route, else the default gateway.

**Duplicates and test calls:** a sender must be a complete mobile number (a fragment like `98912` gets `400`). The same text from the same sender to the same line within 10 seconds is stored once (`"duplicate":true`) when the provider sends no message id. Browser address-bar prefetch/prerender requests (`Sec-Purpose: prefetch`) are ignored, so typing a test URL in Chrome no longer stores half-typed versions.

**Persian and emoji:** the table and the connection are utf8mb4. Text arrives as normal percent-encoded UTF-8 (`%D8%B3...`, emoji `%F0%9F%98%80`); `%uXXXX` escapes, UCS-2 hex (with `coding=8`) and Windows-1256 are converted too.

## Delivery reports (DLR)

```
GET|POST https://<host>/delivery?id=<provider message id>&status=DELIVRD&dl_time=2026-10-18 12:00:00
```

`/dlr` is an alias. Id names: `id`, `msgid`, `message_id`, `smsid`, `refid`, … · status names: `status`, `state`, `stat`, `dlr` · time: `dl_time`, `done_date`, `delivered_at`, `time`, `dateTime` (no zone = Tehran). Names are case-insensitive.

The report is matched by provider message id against messages ELLSMS sent itself through a gateway (`ellsms_bulk_items`, `ellsms_message_attempts`; `db/migrations/2027_01_08_delivery_status_indexes.sql` adds the index that keeps this fast without `gateway=`). Messages sent through the legacy backend API live in the backend's `outbound_message` and still get their reports from the backend. The status token is mapped with the gateway's own status mapping first (where numeric codes belong), then with built-in defaults (`DELIVRD`, `UNDELIV`, `REJECTD`, `EXPIRED`, `ENROUTE`, `delivered`, `failed`, …). `blacklisted` / `blacklist` / `black_list` mean the operator's blacklist: stored as `rejected`, shown as «لیست سیاه» in the status report (`docs/status-report.md`). A token neither the gateway's mapping nor the defaults know becomes `failed` (final, refunded) when the gateway has a status mapping, and `unknown` when it has none — never `delivered` ([`docs/delivery-states.md`](delivery-states.md)). States never go backwards: a late `sent` cannot overwrite `delivered`.

Responses: `200` stored/applied · `400` missing parameters · `403` refused by the guard · `404` unknown message id · `409` the id exists on two gateways (pass `gateway=`).

## PishgamRayan webhooks (guide v1.2, 1405/09/11)

PishgamRayan POSTs JSON to a separate URL per event. In its panel («آدرس‌های وب‌هوک», or the settings of
one line) register:

| Event | URL |
|---|---|
| دریافت پیامک | `https://<host>/mo?gateway=pishgamrayan` |
| وضعیت تحویل پیامک | `https://<host>/delivery?gateway=pishgamrayan` |

`gateway=` is the gateway's code in «درگاه‌های پیامک»; it is optional but keeps an id from being confused
with another provider's. If `SMS_CALLBACK_TOKEN` is set, enter the custom header `X-Callback-Token` with
that value in the same panel settings (or add `&token=…` to the URL).

```json
{"sender":"989121234567","privateNumber":"5000435800","message":"پیام نمونه","encoding":16,"dateTime":"2026-11-29T14:23:39"}
{"messageId":12345678,"status":10,"dateTime":"2026-11-29T14:23:39"}
```

- `encoding` (7 = GSM-7, 16 = UTF-16) is ignored: `message` is always readable text.
- An inbound message has no id, so a retry is recognised by sender, line, text and `dateTime`.
- `status` goes through the gateway's status mapping: only `10` is `delivered`, every other code is
  `sent` and can still become `delivered` (`docs/sms-gateway-connectors.md` §PishgamRayan status codes).
  `dateTime` of a `10` becomes the delivery time.
- An accepted event answers `200`; PishgamRayan allows 10 seconds. A report whose `messageId` ELLSMS did
  not send answers `404`. Status polling keeps running next to the webhook, so a missed report is still
  picked up.

## Security

| `.env` | Effect |
|---|---|
| `SMS_CALLBACK_TOKEN` | Required as `?token=…` or an `X-Callback-Token` header |
| `SMS_CALLBACK_ALLOWED_IPS` | Comma-separated IPs/CIDRs the provider calls from |

With both empty the endpoints are open, as the backend platform's were. Set at least one in production. Both endpoints stay reachable during maintenance mode, because most providers do not retry an MO.
