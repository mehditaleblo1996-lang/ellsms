# ELLSMS Public API (v1)

Phase 12. A small, versioned, tenant-scoped REST API for customer integrations — separate from the
web session used by the panel UI and separate from the internal backend-platform HMAC scheme (Phase
2/8). See `docs/webhooks.md` for the companion webhook delivery system and
`docs/phase-12-final-report.md` for the full acceptance-criteria record.

The Android app does not use this API: it has its own, signed in with the panel username and password
(`/api/mobile/v1`, see `docs/mobile-app.md`).

**Status by default: disabled.** Every `/api/v1/*` route returns `503 service_unavailable` unless
the operator sets `API_ENABLED=1`. This is a deliberate safe default for existing installs — see
"Activation" below.

## Base path and versioning

```
https://<your-domain>/api/v1/
```

- Every route lives under `/api/v1`. There is no unversioned path.
- **Compatibility policy:** additive changes (new fields, new endpoints, new optional request
  parameters) may ship within `v1` without notice. Removing or renaming a field, or changing a
  field's meaning, requires a new version (`/api/v2`) — never a silent breaking change to `v1`.
  Clients must ignore unknown response fields.
- Deprecations (when they happen) will be documented here with a removal timeline before anything
  is actually removed.

## Authentication

Every request must carry:

```
Authorization: Bearer ellsms_<environment>_<prefix>_<secret>
```

- The key is **never** accepted from a query string, cookie, or any other location — only this
  header.
- Authentication is completely independent of the web session cookie used by the panel UI
  (Invariant C), and independent of the internal backend-platform HMAC scheme used for
  service-to-service calls between ELLSMS and its connected SMS gateway (Invariant L) — no key
  material or verification logic is shared between the three.
- A missing, malformed, wrong, revoked, or expired key all return the same generic
  `401 unauthenticated` — the response never reveals which specific condition failed.
- Every API key belongs to exactly one organization (Invariant A) and grants nothing outside it
  (Invariant B). A key acts, for wallet/messaging purposes, on behalf of the user who created it
  (see "Key format and lifecycle" below) — this codebase's wallet model is strictly per-user (Phase
  3), not per-organization, and this phase does not change that.

### Key format and lifecycle

Format: `ellsms_{live|test}_{12-hex-char prefix}_{secret}`. The prefix is a public lookup id (not
secret, indexed); the secret is 256 bits of random data. Only a SHA-256 hash of the secret is ever
stored — the raw key is shown exactly once, at creation or rotation, and cannot be recovered
afterward. (This is a deliberately different design from this codebase's user-password hashing,
which uses Argon2id — see `app/ApiKeys.php`'s docblock for why a keyed/fast hash is the right choice
for a high-entropy API secret verified on every request, versus a slow hash for a low-entropy
human password verified at login.)

Manage keys at **Panel → Integration → API Keys** (`/api-keys.php`), gated by the
`api_keys.manage` organization permission (owner/admin by default; a member cannot create, rotate,
or revoke a key). Available actions:

- **Create** — choose a name, environment (`live`/`test`), and scopes. The raw secret is shown once.
- **Revoke** — takes effect immediately; the very next request with that key gets `401`.
- **Rotate** — revokes the current secret and issues a brand-new one under the same name/scopes, no
  overlap window. Update every integration using the old key before rotating.
- **Expire** — an optional `expires_at` may be set at creation; an expired key behaves exactly like
  a revoked one (generic `401`, nothing more specific).

## Scopes

A key's scopes control **what it may call**; the organization permission above controls **who may
create a key at all** — these are two separate, deliberately independent layers (see
`app/Support/ApiScopes.php`).

| Scope | Grants |
|---|---|
| `messages:send` | `POST /messages` |
| `messages:read` | `GET /messages/{id}`, `GET /messages/{id}/state` |
| `bulk:write` | `POST /bulk-jobs` |
| `bulk:read` | `GET /bulk-jobs/{id}`, `GET /bulk-jobs/{id}/state` |
| `contacts:read` | `GET /contacts`, `GET /contacts/{id}` |
| `contacts:write` | `POST /contacts`, `PATCH /contacts/{id}`, `DELETE /contacts/{id}` |
| `balance:read` | `GET /balance` |
| `webhooks:read` | `GET /webhooks`, `GET /webhooks/{id}` |
| `webhooks:write` | `POST /webhooks`, `PATCH`, `DELETE`, rotate-secret, test |
| `voice:send` | `POST /voice/messages`, `POST /voice/messages/{id}/cancel`, `POST /voice/otp`, `POST /voice/tts` |
| `voice:read` | `GET /voice/files`, `GET /voice/messages/{id}` |
| `bale:send` | `POST /bale/messages`, `POST /bale/otp` |
| `bale:read` | `GET /bale/messages/{id}` |
| `whatsapp:send` | `POST /whatsapp/messages`, and `whatsapp` on `POST /messages` / `POST /otp` |
| `whatsapp:read` | `GET /whatsapp/accounts`, `GET /whatsapp/messages/{id}` |
| `otp:send` | `POST /otp`, `GET /otp/templates`, `GET /otp/{id}`, `GET /otp/{id}/state` |
| `aimed:send` | `POST /aimed/requests`, `POST /aimed/requests/{id}/confirm`, `POST /aimed/requests/{id}/cancel` |
| `aimed:read` | `GET /aimed/provinces`, `GET /aimed/provinces/{code}/cities`, `POST /aimed/count`, `GET /aimed/requests/{id}` |

An unrecognized scope string is rejected outright at key-creation time — never silently dropped, and
never accepted as a partial match. A request against an endpoint the key wasn't granted returns
`403 forbidden`.

## Rate limiting

By default (`API_RATE_LIMIT_MODE=alert`) a valid key is **not limited by request rate**. Requests are
counted per key and minute, and the operator gets a Telegram alert when the servers come under pressure
— see `docs/api-traffic-and-pressure.md`. A 429 `rate_limited` is then only given for:

- a request limit on the organization's own plan (per key, and five times that for all its keys);
- requests without a valid key, above 10 x `API_RATE_LIMIT_PER_MINUTE` per minute and source IP.

With `API_RATE_LIMIT_MODE=enforce` the fixed limits apply to every key: `API_RATE_LIMIT_PER_MINUTE`
(default 60), a burst of `API_RATE_LIMIT_BURST` (default 15) per 10 s, five times the first per
organization and ten times per source IP — see `app/Api/RateLimit.php`.

The customer API guide (PDF, §11 «محدودیت‌ها») therefore states no fixed rate. It recommends full
batches of 100 destinations, starting at 2 `POST /messages` per second and raising that step by step
while answers stay fast, one unique `client_message_id` per batch, and pausing for `Retry-After` on a
429. A deployment that runs in `enforce` mode must tell its customers its own numbers.

A rate-limited request gets:

```
429 Too Many Requests
Retry-After: <seconds>
```

A revoked/invalid key never consumes an active key's quota — rate limiting for an unauthenticated
request only ever uses the IP dimension. `X-Forwarded-For` is honored only from a configured
trusted proxy (`TRUSTED_PROXY_IPS`, same mechanism the rest of the app already uses) — spraying fake
forwarded-for values from an untrusted source has no effect.

## Idempotency

Two related but distinct features share the same underlying mechanism (a real database-level
`UNIQUE` lock, not an in-process cache — it holds correctly across multiple app server
processes/containers):

### Required — `POST /bulk-jobs` (and `POST /messages` via the header)

Both can have real financial/messaging side effects if executed twice.

```
Idempotency-Key: <your-own-unique-string, 1-200 chars, [A-Za-z0-9_.:-]>
```

- The same key + the same request body → the exact original response is replayed byte-for-byte, no
  second execution.
- The same key + a **different** request body → `409 conflict`.
- A second, genuinely concurrent request with the same key while the first is still running → the
  server waits briefly for the first to finish and replays its result; if it doesn't finish quickly
  enough, `409 conflict` asking the caller to retry.
- Missing the header on `POST /bulk-jobs` → `400 invalid_request`.
- Idempotency records are retained for `API_IDEMPOTENCY_TTL_HOURS` (default 48) — see
  `cron/idempotency-prune.php`. Design your retry window accordingly.

### Optional — `client_message_id` on `POST /messages`

Unlike `POST /bulk-jobs`, a single message is often genuinely fire-and-forget (an OTP, a one-off
notification) where forcing every caller to mint an idempotency key adds friction for no benefit.
`client_message_id` is **optional**:

```
POST /api/v1/messages
{"destinations": ["09120000000"], "content": "...", "client_message_id": "your-own-id"}
```

or equivalently, the same `Idempotency-Key` header the required feature above uses — both spellings
are accepted and behave identically; use whichever fits your integration.

- **Not supplied** → an ordinary message is sent every time, never deduplicated. This is the
  default, and does not require any change to existing integrations.
- **Supplied, same tenant + same value, same request body, within 24 hours** → the original message
  is not sent again; the original response is replayed.
- **Supplied, same tenant + same value, a *different* request body, within 24 hours** →
  `409 conflict`.
- **Different tenants may reuse the exact same `client_message_id`** — the uniqueness scope is
  (tenant, `client_message_id`), never global.
- **After 24 hours**, the same `client_message_id` is treated as brand new — reusing it (even with
  identical content) sends a fresh message rather than replaying the old one. This 24-hour window is
  precise and independent of `API_IDEMPOTENCY_TTL_HOURS`/the prune cron above (which governs the
  *required* feature's much longer, operator-configurable retention) — see
  `app/Idempotency.php`'s `IDEMPOTENCY_CLIENT_MESSAGE_ID_WINDOW_HOURS`.
- To intentionally resend identical text as a genuinely new message, use a new `client_message_id`
  (or none at all).

## Errors

Every error response has the same shape:

```json
{
  "error": {
    "code": "forbidden",
    "message": "This API key does not have the required scope for this action.",
    "request_id": "a1b2c3d4e5f6a1b2"
  }
}
```

Validation errors additionally include `fields`:

```json
{
  "error": {
    "code": "validation_failed",
    "message": "Request validation failed.",
    "fields": { "mobile": ["invalid_format"] },
    "request_id": "a1b2c3d4e5f6a1b2"
  }
}
```

| HTTP | code |
|---|---|
| 400 | `invalid_request` |
| 401 | `unauthenticated` |
| 402 | `subscription_inactive` or direct send `invalid_request` |
| 403 | `forbidden`, `feature_not_available` (Phase 13) |
| 404 | `not_found` |
| 409 | `conflict`, `resource_limit_reached` (Phase 13) |
| 413 | `payload_too_large` |
| 415 | (unsupported `Content-Type` on a write endpoint) |
| 422 | `validation_failed` |
| 429 | `rate_limited`, `quota_exceeded` (Phase 13) |
| 500 | `internal_error` |
| 503 | `service_unavailable` |

An error message is always a safe, generic, non-leaking string — never a raw exception message, SQL
fragment, file path, or stack trace. `request_id` is also echoed as the `X-Request-Id` response
header; quote it when contacting support.

## Request correlation

Every response carries `X-Request-Id`. You may optionally send your own `X-Request-ID` request
header (bounded length, `[A-Za-z0-9_.-]` only) for your own log correlation — it does not replace
the server-generated id shown in error responses.

## Pagination

Collection endpoints (`GET /contacts`) use cursor pagination:

```
GET /api/v1/contacts?limit=50&after=1042
```

- `limit` — default 50, hard maximum 200.
- Response includes `"meta": {"next_cursor": "1092", "limit": 50}` — pass `next_cursor` as the next
  page's `after`. `next_cursor` is `null` on the last page.
- Every list query is scoped to the caller's own organization before pagination is ever applied —
  there is no way to page into another organization's rows.

## Request limits

- `Content-Type: application/json` is required for every JSON write endpoint.
- Body size is capped at `API_MAX_BODY_BYTES` (default 256KB), checked before parsing.
- `POST /bulk-jobs` items are capped at `API_MAX_BULK_ITEMS` (default 5000).
- `POST /messages` destinations are capped at 100 per call — for larger blasts use
  `POST /bulk-jobs`, which has its own queue.

## Endpoints

### `GET /me`
Returns the authenticated key's own metadata (scopes, environment, organization id, and the acting
user it sends/spends on behalf of).

### `GET /organization`
Returns the caller's own organization (id, name, slug, status). Never any other organization's.

### `POST /messages` — scope `messages:send`, idempotent
```json
{ "originator": "5000", "destinations": ["989121234567"], "content": "Hello" }
```
With API_ASYNC_SMS=1, direct sends via HTTP, SMPP and Bale return 201 after durable admission.
In this mode, `status: "sent"` and `message: "ارسال شد"` acknowledge queue admission only. Gateway acceptance and delivery require a separate status check.
`sent_count` counts admissions. Both `sent_by_channel` values remain zero on the initial receipt because no gateway has confirmed acceptance yet. Each recipient has only `destination` and `id`. A retry with the same body and an unexpired key returns the exact original JSON, including the previous format for older receipts.
GET or POST /messages/{id}/state
returns overall `sending`, recipient `queued` and `final=false` until dispatch. While dispatch is pending or ambiguous, `send_status: sent` retains the queue receipt meaning. Check `state` and `final` for the outcome. A 100-recipient job with two provider rejections
then reports 98 sent and 2 failed. Use the unchanged request or recipient IDs. Malformed numbers are
omitted. A number listed twice in one request is sent once. The same number in a new request is a new message, sent and charged every time, even with the same text; only a repeated `Idempotency-Key` / `client_message_id` is not sent again. The state endpoint counts opt-outs as failed. Full business refusal at admission returns 402 invalid_request with error.resource_id,
validation errors 422 and quota limits 429. A send whose outcome the gateway never told (timeout, 5xx) is reported as `unknown`, charged, and never resent; if it is later proven unsent the charge is refunded.
Bale fallback requires a definitive rejection. Without this flag, the existing synchronous response applies.
`originator` may be omitted to use the organization's configured
default. Response:
```json
{ "data": { "id": "4821730095512264", "status": "sent", "sent_count": 1, "total_count": 1,
  "channel": "sms", "sent_by_channel": {"bale": 0, "sms": 0}, "message": "ارسال شد",
  "recipients": [ { "destination": "989121234567", "id": "222092113875936" } ] } }
```
`status` is one of `sent`, `partially_sent`, `failed`. This id is the API's OWN resource id
(`ellsms_api_messages`), independent of the backend platform's own message records.

Optional `"bale": true` (default `false`, only with `channel` `sms`) also sends the text to the recipients'
Bale messenger, charged separately at the Bale price (`docs/bale-gateways.md`). `data.bale` answers
`{"status": "queued", "id": 57, "count": 1, "max_cost": 300}` — follow it with `GET /bale/messages/{id}` —
or `{"status": "not_sent", "reason": "…", "message": "…"}`. The SMS is never held back by it. No extra
scope is needed.

Optional `"channel"`: `"sms"` (default), `"bale"` or `"bale_sms"` (Bale first, SMS for whoever Bale
did not accept; see `docs/bale-channel.md`). The response carries `channel` and `sent_by_channel: {"bale": n, "sms": n}`. Text containing a prohibited
word (#40) is refused with `422` and `content: ["prohibited_content"]`.

Optional `"whatsapp": true` also sends the text from the key owner's own linked WhatsApp number
(`docs/whatsapp-service.md`). The key needs the `whatsapp:send` scope too, otherwise `403` and nothing is sent.
`"whatsapp_kind"` is `"notify"` (default) or `"otp"`; above 30 recipients `"acknowledge_block_risk": true` is
required. The SMS never depends on it: the response gains
`"whatsapp": {"status": "queued", "campaign_id", "message_ids", "max_cost"}` or
`{"status": "not_queued", "reason", "message"}`. `POST /otp` accepts `whatsapp` the same way (sent as an OTP).

### `GET /messages/{id}` — scope `messages:read`
Returns the same resource shape as above by id, scoped to the caller's organization.

### Message ids — the `id` of `POST /messages`
`id` is a **random 16-digit number, returned as a string** (e.g. `"4821730095512264"`); store it and
pass it back to `GET /messages/{id}` and `GET /messages/{id}/state`. It is random so that two ids say
nothing about how many messages anyone sent in between. Module: `app/ApiMessageIds.php`.

- **Older sends keep their id.** Until `db/migrations/2026_11_13_api_message_public_id.sql` the `id`
  was the row number of `ellsms_api_messages` (a short number such as `"482"`). Those rows have no
  public id and still answer to that number, so an id a customer stored earlier keeps working.
  Nothing is backfilled. The row number of a *new* send is not an id of the API (`404`).
- **Each recipient also has its own id** — `recipients[].id`, a random 15-digit number as a string
  (e.g. `"222092113875936"`). It is the same number the panel shows in «شناسه» for that message's
  row, it is in `POST /messages`' answer, in `GET /messages/{id}`, in every state answer and in the
  delivery webhooks (`public_id`), and `GET /messages/{id}/state` takes it as `{id}`. A send's `id`
  (16 digits) names the whole send; a recipient's `id` (15 digits) names one message to one number.
  See «One id per message» below.
- **It is not the panel's reference nor the operator's.** «شناسه» in the panel's send report is the
  report's own reference (`D34`, `B12`), and «شناسه اپراتور» is the provider's id for one recipient
  (often 19 digits). The operator's id is never accepted; the panel reference is accepted by the
  state route only (next section). The panel shows the API's id as «شناسه‌ی API»: under
  the reference in «لیست پیام‌های ارسالی» (`public/reports-v2.php`), in that page's detail drawer,
  and on `public/message-detail.php`.
- **Link to the transport rows.** The send handler collects the `ellsms_message_attempts` rows its own
  dispatch wrote and stores them in `ellsms_api_message_attempts` (attempt id → API message row).
  That is what the panel reads for «شناسه‌ی API», what `GET /messages/{id}/state` reads for a send
  made since the migration, and what puts `api_message_id` on the delivery webhooks
  (`docs/webhooks.md`). A send from before the migration has no link and is matched as described
  under «How the rows are found».
- **Deploy order does not matter.** The code checks for the column and the table before using them:
  before the migration is applied the API returns row numbers and links nothing, exactly as before.
  `ellsms_message_attempts` itself is not altered. Writing the link is bookkeeping — if it fails it
  is logged (`api_message.link_failed`) and the send is unaffected.
- `POST /bulk-jobs` and `POST /otp` ids are unchanged (row numbers; a bulk job's number is the one
  the panel shows as `B12`).

### Delivery state without webhooks — `GET /messages/{id}/state`, `GET /otp/{id}/state`, `GET /bulk-jobs/{id}/state`
The **polling** alternative to the `message.delivered` / `message.undelivered` webhooks, for an
integration that has no public HTTPS address (e.g. developing on localhost). `{id}` is the id the
send returned. Same data as the webhooks; free; poll every few minutes until `final` is `true`, not
every second. Handler: `app/Api/Handlers/DeliveryState.php`.

**One id per message, shared by the panel and the API.** Every message to one recipient has a random
15-digit id — «شناسه» in the panel's send report («لیست پیام‌های ارسالی»), `recipients[].id` in the
API, `public_id` in the delivery webhooks. `GET /messages/{id}/state` takes it as `{id}`, whatever
sent the message (panel, API, schedule, auto-reply, a bulk job), so a message that was not sent
through `POST /messages` can be polled too. The body is the same shape with exactly one recipient:
```json
{ "data": { "id": "222092113875936", "send_status": "sent", "state": "delivered", "final": true,
  "summary": { "delivered": 1, "undelivered": 0, "sent": 0, "failed": 0, "unknown": 0, "not_available": 0, "queued": 0, "cancelled": 0 },
  "recipients": [ { "id": "222092113875936", "destination": "989121234567", "state": "delivered", "delivered_at": "2026-11-10 11:00:12", "checked_at": "2026-11-10 11:01:00" } ],
  "created_at": "2026-11-10 11:00:05" } }
```
How the id is made (`app/ApiMessageIds.php`): nothing is stored. The id is the row's source and row
number (`ellsms_message_attempts` / `ellsms_bulk_items` / legacy `outbound_message`) put through a
keyed permutation — an 8-round Feistel network over 48 bits, HMAC-SHA256 round function — plus
10^14, and the same key turns it back into the row. So every message has one, also those sent before
this existed; no table gained a column and the send path writes nothing extra. Always 15 digits (`100000000000000` … `381474976710655`), which keeps it apart from a send's
16-digit id and from the old short numbers, and below 2^53. The key is 32 random bytes in
`ellsms_settings` (`message_id_key`), created by `db/migrations/2026_11_14_message_id_key.sql` (one
`INSERT IGNORE`; no table is altered) and read once per process. Where that migration has not run
yet the key is created on first use, though never inside a database transaction — a key written in
a transaction that rolls back would be lost after ids were made with it. **It must
never be changed or lost**: with another key every id names another row (the daily backup carries
`ellsms_settings`; a staging copy of the database has the same key and so the same ids). Without a
readable key, or for a row number beyond 2^46, there is no id (`null`) and the panel shows the old
letter reference.

The panel's older references still work everywhere they did — `D34` (one recipient of a direct
send) and `B12` (one recipient of a bulk job) in `{id}` here, in the report's «شناسه پیام» filter and
in a detail link — case-insensitive; `id` in the answer is then that reference. The legacy `L…`
references (and a message id that decodes to a legacy row) have no delivery report and are `404`.
`send_status` is `sent`/`failed` for a `D` reference and the bulk item's own status for a `B`
reference. Rules (`api_panel_ref_state()`): the row must belong to the key's organization — by its
own `organization_id`, or, for a row recorded without one, by its sender being an active member —
and must not have been removed from the customer's panel by an admin (`app/HiddenMessages.php`);
otherwise `404`, indistinguishable from an id that names no row. It costs two primary-key
reads, never a scan. An
aimed-bulk job's numbers are returned masked (`0912***4567`), here and in `GET /bulk-jobs/{id}/state`,
as in the panel and the webhooks.

**GET or POST.** Each route accepts POST with the same scope and fields. On `/messages/{id}/state` both answer the same body, with timestamps in Tehran time. A POST needs no body and no `Content-Type`; the bulk
route's `limit` / `after` / `state` may then be sent in a JSON body instead of the query string (the
query string wins when both are present). It is still a read: nothing is created and no
`Idempotency-Key` is involved.

Customer-facing copies of this section (Persian, examples on `https://datisrayan.com`): §6 «وضعیت
تحویل پیام (message state)» of the API guide PDF (`integrations/api-guide/body.html`), the section of
the same name in `integrations/GUIDE.fa.md` (rendered on `/integrations`), and the «API و Webhook»
section of `public/guide.php`. All three list every `state` value below — keep them in step.

SDK methods (since SDK 1.1.0, `sdk/php`, `sdk/js`, `sdk/python`):

| Route | PHP | JS | Python |
|---|---|---|---|
| `GET /messages/{id}/state` | `getMessageState($id)` | `getMessageState(id)` | `get_message_state(id)` |
| `GET /otp/{id}/state` | `getOtpState($id)` | `getOtpState(id)` | `get_otp_state(id)` |
| `GET /bulk-jobs/{id}/state` (one page) | `getBulkJobState($id, ['limit'=>, 'after'=>, 'state'=>])` | `getBulkJobState(id, {limit, after, state})` | `get_bulk_job_state(id, limit=, after=, state=)` |
| `GET /bulk-jobs/{id}/state` (every page) | `eachBulkJobRecipient($id, $state)` | `eachBulkJobRecipient(id, {state})` | `each_bulk_job_recipient(id, state=)` |

They are plain GETs, so the SDKs retry them on a network failure or 5xx. The SDKs have no method for
*sending* an OTP (`POST /otp`); `getOtpState` takes the id that call returned.

| Route | Scope | For |
|---|---|---|
| `GET /messages/{id}/state` | `messages:read` | a `POST /messages` send — every recipient |
| `GET /otp/{id}/state` | `otp:send` | a `POST /otp` code — its one recipient |
| `GET /bulk-jobs/{id}/state` | `bulk:read` | a `POST /bulk-jobs` job (or any bulk job of the organization) — counts, plus recipients page by page |

Recipient `state`:

| state | meaning |
|---|---|
| `delivered` | the operator reported it delivered |
| `undelivered` | the operator reported failed / rejected / expired / undelivered (`docs/delivery-states.md`) |
| `sent` | handed to the operator, final report not in yet |
| `failed` | not accepted, including opt-outs and gateway refusals. A single failed attempt rolls up to undelivered |
| `queued` | not sent yet (a queued SMS, a bulk item still in the queue, an OTP still sending) |
| `cancelled` | a bulk item cancelled before sending |
| `unknown` | the provider's own «unknown» or a dispatch awaiting manual review (final=false) |
| `not_available` | no delivery report exists — sent over Bale, through a gateway without delivery reports, or no transport record found |

The overall `state` rolls these up: `delivered`, `partially_delivered`, `sent`, `undelivered`,
`unknown`, `not_available`, plus `sending` for pending direct or bulk sends (and `cancelled` for one
whose items were all cancelled). `final` is `true` once no dispatch requires reconciliation and nothing is `queued` or `sent` (for a bulk
job: also the job is no longer `pending`/`processing`). For `GET /messages/{id}/state` only, `created_at`, `delivered_at` and `checked_at` use `Asia/Tehran` in `Y-m-d H:i:s` format for batch IDs, individual IDs and D/B references. Missing timestamps stay null. For example, 2026-12-27 17:45:37 UTC appears as 2026-12-27 21:15:37. The POST variant keeps the database session time (normally UTC). OTP and bulk-job routes retain their previous behavior.

`GET /messages/{id}/state`:
```json
{ "data": {
  "id": "4821730095512264", "send_status": "sent", "state": "partially_delivered", "final": true,
  "summary": { "delivered": 1, "undelivered": 1, "sent": 0, "failed": 0, "unknown": 0, "not_available": 0, "queued": 0, "cancelled": 0 },
  "recipients": [
    { "id": "222092113875936", "destination": "989121234567", "state": "delivered",   "delivered_at": "2026-11-10 11:00:12", "checked_at": "2026-11-10 11:01:00" },
    { "id": "150114141852808", "destination": "989351112233", "state": "undelivered", "delivered_at": null, "checked_at": "2026-11-10 11:01:00" }
  ],
  "created_at": "2026-11-10 11:00:05" } }
```

`GET /otp/{id}/state`:
```json
{ "data": { "id": "57", "send_status": "sent", "message_id": "326180327440739", "destination": "989121234567", "state": "delivered",
  "final": true, "delivered_at": "2026-11-10 11:00:09", "checked_at": "2026-11-10 11:01:00", "created_at": "2026-11-10 14:30:05" } }
```
(`created_at` is the OTP row's own local time, as in `GET /otp/{id}`.)

`GET /bulk-jobs/{id}/state?limit=100&after=<cursor>&state=<state>`:
```json
{ "data": {
  "id": "91", "job_status": "done", "state": "partially_delivered", "final": true,
  "summary": { "delivered": 950, "undelivered": 30, "sent": 0, "failed": 20, "unknown": 0, "not_available": 0, "queued": 0, "cancelled": 0 },
  "total_rows": 1000,
  "recipients": [
    { "item_id": "120001", "id": "332118387136327", "destination": "989121234567", "state": "delivered", "delivered_at": "2026-11-10 11:02:00", "checked_at": "2026-11-10 11:03:00" }
  ],
  "next_cursor": "120100", "limit": 100, "created_at": "2026-11-10 11:00:00" } }
```
`summary` always covers the whole job. `recipients` is one page in item order: `limit` 1–1000
(default 100); pass `next_cursor` back as `after` until it is `null`. `state` filters the page to one
recipient state (any value of the table above; anything else → `422 validation_failed`, field
`state`). Only numbers and states are returned — never message text. Items already moved to the
six-month archive (`ellsms_bulk_items_archive`) are not listed.

**Speed.** Every page counts the whole job for `summary`, so walk a large job with `limit=1000`, not the
default 100: a tenth of the requests. The counts are read from `idx_bulk_items_job_state`
(`db/migrations/2027_01_07_bulk_items_job_state_index.sql`); without it the route answers the same, slower.
Measured over HTTP on a 4-core test VM, a job of 100,000 recipients, `limit=100`:

| | one client | 16 concurrent clients (median) | requests/s |
|---|---|---|---|
| before the index | 197 ms | 1,025 ms | 15 |
| with it | 45 ms | 170 ms | 79 |

`GET /messages/{id}/state` makes 5 database round trips and no write (about 36 round trips and 3 writes
before). Measured the same way, 1 ms added between the web server and the database in the second pair:

| | one client | 16 concurrent clients (median) | requests/s |
|---|---|---|---|
| before, database on the same machine | 8 ms | 26 ms | 570 |
| now | 4 ms | 12 ms | 1,190 |
| before, database 1 ms away | 104 ms | 112 ms | 126 |
| now | 23 ms | 22 ms | 692 |

- The key, its organization, the IP allowlist and the creator's menus are still read on every request.
- The request counters of the three state routes (`ellsms_api_traffic`, `ellsms_api_request_metrics`) are
  collected in a local file and written every 5 seconds (`app/Api/CounterBuffer.php`). With a limit on the
  organization's plan, or `API_RATE_LIMIT_MODE=enforce`, each request is counted in the database at once.
- Admins watch the state requests live (per second, per customer, answer time) on `/admin/queue/monitor`; that
  counter is a file too ([send-meter](send-meter.md)).
- A key's `last_used_at` is written at most once a minute.
- The answer of the three state routes is sent, with its `Content-Length`, before the MongoDB audit record and
  the counters are written, so the client does not wait for them. The audit indexes are requested once an
  hour per web container instead of on every request (`app/Support/AuditMongo.php`).
- API, SMS callback and health requests start no PHP session (`AUDIT_SESSIONLESS_SCRIPTS`). Each used to leave
  a session file behind, and PHP's cleanup of that directory (one request in 100) held up the request it ran in.
- `cron/perf-state-api.php` measures a running server with the newest messages of one API key. It only reads;
  `docker compose exec -T -e ELLSMS_API_KEY app php cron/perf-state-api.php` (options at the top of the file).
  `--csv=FILE` takes the ids from saved `POST /messages` answers, `--ramp` looks for the most the server answers.
- `tests/Integration/ApiStateSpeedTest.php` fails when a request goes over this budget.

**How the rows are found.** Read-only. A `/messages` send made since
`2026_11_13_api_message_public_id.sql` is linked to its own transport rows
(`ellsms_api_message_attempts`, see «Message ids») and its state is read from exactly those. For
everything else — earlier sends, `/otp`, and before that migration is applied — no migration is
needed: a
bulk item carries its own `delivery_status` / `delivered_at` (`ellsms_bulk_items`). A single send's
transport rows (`ellsms_message_attempts`, written as `reference_type` `direct_send` under a
time-bucketed hash) are not linked to the API row by id, so they are matched by what both share:
- `/messages`: same user, recipient, sender line and text (each compared only when the column
  exists), `send_channel` `api`, attempted in the `API_MESSAGE_STATE_WINDOW_SECONDS` (600 s) up to the
  API row's `created_at`; per recipient the latest match wins.
- `/otp`: same user and number, an `accepted` row on the shared line that carried the code, from the
  code's time (converted from the app's local time to the database's UTC, 5 s of slack) to 600 s
  (`API_OTP_STATE_WINDOW_SECONDS`) after; earlier codes to the same number take their rows first, so
  two codes seconds apart each get their own.

### `POST /bulk-jobs` — scope `bulk:write`, idempotent
```json
{
  "type": "p2p",
  "title": "October campaign",
  "originator": "5000",
  "items": [{ "mobile": "989121234567", "content": "Hi!" }]
}
```
`type` is one of `p2p`, `smart`, `gradual` — for `gradual`, `throttle_count` and `throttle_minutes`
(integers ≥ 1) are also required. Queued through the exact same `bulk_queue_job()` service and
worker (`cron/worker.php`'s `run_bulk_send_pass()`) the panel UI uses — no separate queue path.
Response: `{"data": {"id": "91", "status": "pending", "total_rows": 1, "message": "..."}}`.

### `GET /bulk-jobs/{id}` — scope `bulk:read`
Status summary: `{"id", "type", "title", "status", "sent_rows", "failed_rows", "total_rows", "created_at"}`.
`type` is the job's own type: `p2p`, `smart` or `gradual` as created here, or `onetomany` for a
one-text-to-many-numbers send: the panel's «ارسال پیامک» or an aimed send «ارسال با کد پستی»
(`docs/onetomany-sends.md`).
Per-recipient delivery state (numbers and states only, never message text, paginated) is
`GET /bulk-jobs/{id}/state` — see «Delivery state without webhooks» above.

### `POST /messages/preview` — scope `messages:send`
### `POST /bulk-jobs/preview` — scope `bulk:write`

Read-only cost estimation using the **same request schema** as the corresponding create endpoint, so
you can preview and then send the identical payload. Returns eligible-recipient counts, encoding and
segment analysis (including a per-recipient distribution for personalized bulk), the estimated
credit cost, wallet balance before/after, and quota impact.

**These endpoints mutate nothing** — no message, no job, no reservation, no quota consumption, and
no Idempotency-Key is taken (a preview is repeatable by definition, so no `Idempotency-Key` header
is needed or honored).

Any `estimated_cost` / `unit_price` / `segments` present in the request body is **ignored entirely** —
every figure is computed server-side. Segments are counted with the part sizes of the gateway the
sender line goes out through (default 70/67 Persian, 160/153 Latin; `docs/gateway-part-limits.md`), the
same count the send is charged with. The preview is advisory: the real send recomputes and reserves
atomically, so a balance or quota that disappears in between causes the send to fail safely rather
than the preview to have guaranteed anything.

They reuse `messages:send` / `bulk:write` rather than a new scope, because a preview reveals send
capability, pricing, balance and quota — a key that cannot send must not be able to preview.

**Pricing is server-owned, and stating it is an error.** These endpoints — and the real
`POST /messages` and `POST /bulk-jobs` — REJECT (422 `validation_failed`, not silently ignore) any of
`provider_id`, `provider`, `route_id`, `route`, `operator_id`, `operator`, `unit_price`, `price`,
`price_per_segment`, `cost`, `estimated_cost`, `message_type`. Route selection is not exposed to the
customer API in any form in this phase, and the message type is decided server-side from the send
context (an OTP tariff must not be reachable by simply claiming the type). Rejecting rather than
dropping is deliberate: a client sending these has a wrong mental model of who owns pricing.

The `pricing` object carries a per-operator/provider/route `groups` breakdown. `credits_per_segment`
is populated only when every priced recipient shares one rate; when operators differ it is `null` and
`unit_price_min_millicredits`/`unit_price_max_millicredits` plus `groups` carry the truth, because a
single averaged unit price would be a number no caller is actually charged. `currency` is the unit
the cost is in: `IRR`, since the wallet is Rial-denominated (`docs/rial-currency.md`). Prices are
therefore Rial per segment and the `*_millicredits` fields are thousandths of a Rial;
`rial_per_credit` is always `1` and is kept only for existing clients. `GET /balance` reports
`unit: "IRR"`.

If any recipient cannot be priced with the current tariff configuration, the preview returns **422**
rather than a partial estimate — pricing fails closed (`docs/sms-pricing.md`).

Full reference, including the response shape and the segmentation rules: `docs/cost-preview.md`;
the pricing model itself: `docs/sms-pricing.md`.

### Contacts — scopes `contacts:read` / `contacts:write`
Standard CRUD over the organization's own contact list (the same table `/contacts.php` uses):
- `GET /contacts?limit=&after=`
- `POST /contacts` — `{"mobile": "...", "name": "...", "group": "..."}` — a mobile is stored once per group: a second copy answers `409 conflict`
- `GET /contacts/{id}`
- `PATCH /contacts/{id}` — any subset of `mobile`/`name`/`group`
- `DELETE /contacts/{id}`

### `GET /balance` — scope `balance:read`
```json
{ "data": { "available": 4200, "reserved": 100, "total": 4300, "unit": "credits" } }
```
Reads through `WalletService` (`wallet_balance()`), never `user_.currentcredit` directly.

### Webhooks — scopes `webhooks:read` / `webhooks:write`
Full CRUD plus lifecycle actions — see `docs/webhooks.md` for the complete reference:
- `GET /webhooks`, `POST /webhooks`, `GET /webhooks/{id}`, `PATCH /webhooks/{id}`, `DELETE /webhooks/{id}`
- `POST /webhooks/{id}/rotate-secret`
- `POST /webhooks/{id}/test`

### Voice messages (ZarinCall) — scopes `voice:send` / `voice:read`
Available while the platform admin has the voice service switched on (otherwise `503
service_unavailable`); the full behaviour — pricing in pulses, reserve → charge answered calls →
release the rest — is in `docs/voice-messages.md`. Voice files are uploaded in the panel
(/messages/voice/files); the API refers to them by id.
- `GET /voice/files?limit=&page=` — `[{"id", "title", "source": "upload"|"tts", "duration_seconds", "pulses", "created_at"}]`
- `POST /voice/tts` — `{"text": "…", "title": "…", "speaker": <a value the admin configured, default the first>}` → `201` with the new file
- `POST /voice/messages` — `{"voice_file_id": 12, "destinations": ["0912…"], "type": "voice"|"ivc", "ivc_digit": 1, "ivc_sms": "…", "scheduled_at": "2026-11-01T10:00:00+03:30", "title": "…", "client_message_id": "…"}`
  → `201` `{"id", "kind", "status": "sent"|"scheduled"|"failed", "recipients", "blocked", "invalid", "pulses", "unit_cost", "reserved_cost", "charged_cost", "answered", "not_answered", …}`.
  `ivc_digit`/`ivc_sms` only for `type: "ivc"`; without `scheduled_at` the send goes out at once; up to 10,000 numbers;
  blacklisted numbers are skipped. `402` when credit does not cover the worst case, `404` for an unknown file.
- `GET /voice/messages/{id}` — the same shape; `answered`, `not_answered` and `charged_cost` are final once `status` is `completed`
- `POST /voice/messages/{id}/cancel` — only while `scheduled`; the reservation is released (`409` otherwise)
- `POST /voice/otp` — `{"destination": "0912…", "code": "48213", "voice_file_id": 7}` (the file is an optional announcement played first)
  → `201`; `429` when the same number was called within the configured interval. The code is never stored.

### Shared OTP — scope `otp:send`
One-time codes from the platform's own shared lines, for customers without a sender line of their own
(the counterpart of Negar's predefined messages). The customer registers a template on
**/otp-templates.php** (fixed text with `{name}` placeholders), a platform admin approves it, and the
API then takes only the values — never a sender: `originator`/`sender` are rejected with `422`. Available
while the admin has the service switched on with at least one shared line (otherwise `503
service_unavailable`). Full behaviour: `docs/shared-otp.md`.
- `POST /otp` — `{"template_id": 12, "destination": "0912…", "parameters": {"code": "4821"}, "client_message_id": "…"}`
  (`parameters` may also be a list in the template's variable order) → `201`
  `{"id", "template_id", "destination", "originator", "status": "sent", "parts", "error", "created_at"}`.
  Every variable is required and nothing else is accepted; each value is 1–30 characters on one line,
  without a link. `422` for a template that is missing or not approved, `429` (with `Retry-After`) when
  the same number got a code within the configured interval, `402` when the send itself failed (credit,
  quota, gateway). Charged to the key owner's wallet at the shared line's OTP tariff. The rendered text
  is never stored or returned.
- `GET /otp/templates?status=` — the organization's templates: `[{"id", "title", "content", "variables", "status", "review_note", "created_at"}]`
- `GET /otp/{id}` — one send, the same shape as `POST /otp` answers
- `GET /otp/{id}/state` — the code's delivery state (`delivered` / `undelivered` / `sent` …) — see «Delivery state without webhooks»

`"bale": true` also sends the code to the recipient's Bale, charged at the Bale OTP price: the value of the
template's variable `code`, or of its only variable, which must be 4–8 digits (else `data.bale` is
`not_sent` with reason `no_code`). `data.bale` is the same object as on `POST /messages`.

### Bale messenger — scopes `bale:send` / `bale:read`
Bale only, no SMS (`docs/bale-gateways.md`). Both sends honour `client_message_id` / `Idempotency-Key` and are
queued; they go out within a second or two.
- `POST /bale/messages` (`bale:send`) — `{"destinations": ["0912…", …], "content": "…"}` (≤ 100 numbers, ≤ 4000 characters)
- `POST /bale/otp` (`bale:send`) — `{"destination": "0912…", "code": "4821"}` (4–8 digits; the text around it is Bale's own)
- `GET /bale/messages/{id}` (`bale:read`) — either kind

`201` / `200` `{"data": {"id": 57, "kind": "otp", "status": "queued"|"completed"|"cancelled", "total": 1, "cost": 0,
"max_cost": 500, "messages": [{"destination": "98912…", "status": "queued", "error": null, "cost": 0, "finished_at": null}],
"created_at": "…"}}`. A message is `queued`, `sending`, `accepted` (Bale's provider took it), `failed` (free),
`unknown` (no answer; charged) or `cancelled`. There are no delivery reports for Bale. Errors: `402` credit,
`403` not allowed for this account, `503` not set up; `error.reason` holds a stable code.

### Shared sending service — scope `shared:send`
Recipient and text only; the platform picks the line from its pool (`originator`/`sender`/`from` → `422`).
A text not yet approved for the customer, or any message of a supervised customer, is held for human
review; a promotional message outside the allowed hours waits for them. Full behaviour:
`docs/shared-service.md`.
- `POST /shared/messages` — `{"destination": "0912…", "text": "…", "line_type": "service"|"promo", "client_message_id": "…"}`
  → `201` sent, `202` `held` (`hold_reason`) or `queued` (`send_after`); `422` with `error.reason`
  (`prohibited_content`, `text_rejected`, `blacklisted`, `opted_out`, …); `402` not sent; `503` service off
- `GET /shared/messages/{id}` — the same object, to follow a held or queued message

### Telegram user-account service — scopes `telegram:send` / `telegram:read`
Messages and number checks sent from the customer's **own** connected Telegram accounts (panel
«تلگرام»). Available only while an admin has the service switched on and enabled it for the key's owner
(otherwise `503` / `403 feature_not_available`). Sending is asynchronous; follow a message with `GET` or
the `telegram.message.sent` / `.read` / `.failed` webhooks. Full behaviour: `docs/telegram-user-service.md`.
- `GET /telegram/accounts` (`telegram:read`) — `[{"id", "phone" (masked), "username", "status", "limited_until", "sent_today", "daily_send_limit", "checked_today", "daily_check_limit"}]`, with prices in `meta`
- `POST /telegram/messages` (`telegram:send`) — `{"to": "0912…", "text": "…", "kind": "otp"|"notify"|"promo", "account_id": n, "client_message_id": "…", "acknowledge_block_risk": true}`
  (`kind` defaults to `otp`; `promo` needs `acknowledge_block_risk`) → `202` with the message (`status: queued`).
  `402` insufficient credit, `409` no active Telegram account, `422` validation / prohibited content.
- `GET /telegram/messages` (`telegram:read`) — your messages, newest first: the object below plus `kind` and `source` (`panel`|`api`).
  Filters: `from`, `to` (Gregorian `YYYY-MM-DD`, Tehran days, inclusive), `status`, `kind`, `source`, `phone`. Paging: `limit` (50, at most 200), `after` = `meta.next_cursor` of the previous page (null on the last)
- `GET /telegram/report` (`telegram:read`) — totals over the same filters; the last 30 days by default, at most 366:
  `{"from", "to", "messages": {"total", "sent", "read", "failed", "pending", "cancelled", "cost"}, "lookups": {"checked", "found", "cost"}, "days": [{"date", …the same totals}]}`.
  `sent` includes the read ones; `lookups` follows only `from` / `to`
- `GET /telegram/tariff` (`telegram:read`) — your prices: `{"price_text", "price_media", "price_check", "unit"}`
- `GET /telegram/messages/{id}` (`telegram:read`) — `{"id", "campaign_id", "to", "status": queued|sending|sent|read|failed|cancelled, "error_code", "error", "account_id", "cost", "sent_at", "read_at", "created_at"}`
- `POST /telegram/lookups` (`telegram:send`) — `{"phones": ["0912…", …]}` (≤ 5000) → `202` `{"id", "status", "total", "max_cost"}`
- `GET /telegram/lookups/{id}` (`telegram:read`) — `{"id", "status", "total", "counts", "results": [{"phone", "status", "has_telegram": true|false|null, "username"}]}`

An OTP that fails (any `error_code`, e.g. `account_limited`, `not_on_telegram`) or is not `sent` within
your timeout should be sent by SMS instead.

### WhatsApp service — scopes `whatsapp:send` / `whatsapp:read`
Messages from the customer's **own** linked WhatsApp number (panel «واتس‌اپ»). Available only while an admin has
the service switched on and enabled it for the key's owner (otherwise `503` / `403 feature_not_available`).
Asynchronous, like Telegram; follow a message with `GET` or the `whatsapp.message.sent` / `.delivered` / `.read`
/ `.failed` webhooks. Full behaviour: `docs/whatsapp-service.md`.
- `GET /whatsapp/accounts` (`whatsapp:read`) — `[{"id", "phone" (masked), "name", "status", "connected", "limited_until", "sent_today", "daily_send_limit"}]`, with prices in `meta`
- `POST /whatsapp/messages` (`whatsapp:send`) — `{"to": "0912…", "text": "…", "kind": "otp"|"notify"|"promo", "account_id": n, "client_message_id": "…", "acknowledge_block_risk": true}`
  (`kind` defaults to `otp`; `promo` needs `acknowledge_block_risk`) → `202` with the message (`status: queued`).
  `402` insufficient credit, `409` no linked number, `422` validation / prohibited content.
- `GET /whatsapp/messages/{id}` (`whatsapp:read`) — `{"id", "campaign_id", "to", "status": queued|sending|sent|delivered|read|failed|cancelled, "error_code", "error", "account_id", "cost", "sent_at", "delivered_at", "read_at", "created_at"}`

### Aimed bulk «ارسال با کد پستی» — scopes `aimed:send` / `aimed:read`
One message to subscribers of the platform's own number bank, picked by postal code, province / city,
number prefix and SIM type. Same flow as the panel's /messages/aimed: create → the worker stages and
prices it → confirm. Nothing is reserved before confirm. Available while the admin has the service
switched on (otherwise `503`); the KYC gate `aimed_bulk` applies. The numbers are the platform's and
never appear in these routes; after confirm, `GET /bulk-jobs/{bulk_job_id}/state` (`bulk:read`) gives
each recipient's delivery state with the number masked (`0912***4567`). Full behaviour:
`docs/aimed-bulk.md`.

Filters (in the bodies below): `postal_code` (3–10 digits, a prefix), `province_code`, `city_code`
(codes from the two list routes), `prefix` (`"0912"`), `sim` (`all`|`prepaid`|`postpaid`). At least one
of postal code, province, city or prefix. Pick mode `pick`: `bank` (default — from the start of the bank;
the same filters and `count` give the same numbers every time), `random` (a random draw from the whole
area) or `range` with `range_from` / `range_to` (rows of the area in bank order, e.g. `1`–`10000` and
next time `10001`–`20000`; the range's length is the cap and `count` is ignored; a range past the end
sends what there is, a range that starts past it ends `failed`).

- `GET /aimed/provinces` — `[{"code", "name"}]`; `GET /aimed/provinces/{code}/cities` — the same for its cities
- `POST /aimed/count` — the filters → `202 {"status": "counting", …}` while the count runs in the
  background; send the same body again until `200 {"status": "done", "matched": n, "more_than_limit": bool, "limit"}`
  (`matched` stops at the per-request `limit`; `more_than_limit: true` means the area is larger).
  `"status": "failed"` with `error` when the area is too broad to count within 60 s. A finished count
  is reused for an hour.
- `POST /aimed/requests` — the filters, `pick` (+ `range_from`/`range_to`), `count` (optional cap for
  `bank`/`random`), `originator` (a line the key's owner may use), `text`, `title`, `client_message_id`
  → `202` with the request (`status: "staging"`). `422` for invalid filters, a cap or range longer than
  the per-request limit, a line that may not be used, prohibited content or the KYC gate.
- `GET /aimed/requests/{id}` — `{"id", "status": staging|priced|confirmed|failed|cancelled, "filters", "pick",
  "range_from", "range_to", "count", "originator", "text", "title", "matched", "staged", "blacklisted",
  "unpriced", "surcharge_percent", "total_cost" (Rial, once priced), "bulk_job_id" and "job" {status,
  total, sent, failed} (once confirmed), "error" (why it failed), "created_at", "priced_at", "confirmed_at"}`.
  Poll until `priced` (or `failed`): an area without a cap that is larger than the limit, or empty, fails here.
- `POST /aimed/requests/{id}/confirm` — reserves `total_cost` and sends → `200` with the request;
  `409` unless `priced`, `422` for insufficient credit or plan quota (nothing stays reserved).
- `POST /aimed/requests/{id}/cancel` — while `staging` or `priced` → `200`; `409` otherwise (a
  confirmed request is cancelled as its bulk job).

### WebEngage — scope `messages:send`
`POST /webengage/sms` is the SMS Service Provider endpoint WebEngage calls. It accepts WebEngage's own
payload and answers in WebEngage's own shape (`{"status":"sms_accepted"}` or
`{"status":"sms_rejected","statusCode":…,"message":"…"}`), including for the shared gates above
(401 → `2011`, 403 → `2005`, 429 → `2015`). It also accepts `Authorization: Basic` with the API key as
the password. See `docs/webengage.md`.

## Plan enforcement (Phase 13)

If this deployment has billing enabled (`BILLING_ENABLED=1`), the organization's subscription plan is
enforced on every request, **in addition to** — never instead of — the API key's own scopes. A key
may legitimately hold `messages:send` while the organization's plan doesn't include API access at
all; both checks must pass.

Checked in this order, before any handler runs:

1. **Subscription must be serviceable.** A suspended, cancelled, or expired subscription returns
   `402 subscription_inactive`.
2. **Plan must include the public API.** Otherwise `403 feature_not_available`. Webhook routes
   additionally require the webhooks entitlement — a plan can include API access without webhooks.
3. **Rate limit is plan-aware.** The effective per-key rate is `min(system limit, plan limit)` — a
   plan can only ever *lower* the operator-configured ceiling, never raise it. A plan change takes
   effect on the very next request; nothing is cached.

Then, per endpoint:

| Condition | Response |
|---|---|
| Message allowance for the period exhausted | `429 quota_exceeded` with `Retry-After` |
| API key / webhook endpoint count at the plan cap | `409 resource_limit_reached` |
| `POST /bulk-jobs` items exceed the plan cap | `422 validation_failed` (the effective cap is `min(API_MAX_BULK_ITEMS, plan)`) |
| Bulk sending not in the plan | `403 feature_not_available` |

`quota_exceeded` deliberately uses **429** so existing client back-off logic for rate limits handles
period-quota exhaustion too, rather than needing a separate code path. Retry after the period resets,
or upgrade the plan.

No error response ever reveals which plan the organization is on, or what the internal limit values
are — only that a limit was reached. See `docs/plans-and-entitlements.md`.

Subscriptions themselves are **not** manageable through this API in v1 — plan changes go through the
web UI (`/billing.php`).

## Explicitly out of scope for this API

Manual wallet adjustment, platform-admin operations, KYC documents, private support tickets,
organization ownership transfer, raw backend tables, arbitrary SQL-like filtering, internal worker
controls, and backup/restore are never exposed here, in any version.

## Auditing

Key creation/revocation/rotation and webhook endpoint changes are recorded in `ellsms_audit_log`
(same table/mechanism every other admin-adjacent action in this codebase already uses). Every API
request is logged (`api.request.completed`) with method, path, status, key prefix (never the raw
key), organization id, and duration — never the request/response body or message content.

## Activation (operator checklist)

1. Set `API_ENABLED=1`.
2. If you plan to use webhooks, generate `WEBHOOK_MASTER_KEY` (`openssl rand -base64 32`) and set
   it — required before any webhook endpoint can be created.
3. Run `make config-check` — it fails closed on a missing/malformed `WEBHOOK_MASTER_KEY` whenever
   `API_ENABLED=1`, and on `WEBHOOK_REQUIRE_HTTPS=0` in production.
4. Deploy, then verify: create a test key at `/api-keys.php`, call `GET /api/v1/me`.
5. See `docs/production-runbook.md` for the full rollout sequence.

## OpenAPI

A machine-readable description matching this document lives at `docs/openapi-v1.yaml`.
