# Live send speed and state requests (سرعت ارسال و استعلام وضعیت لحظه‌ای)

The first two cards of «مانیتورینگ صف‌ها» (`/admin/queue/monitor`, `public/queue-monitor.php`) show how fast
messages are going out right now, and how often customers ask for the state of their messages, without reading
or writing the database for it. Platform admins only.

Code: `app/SendMeter.php`, `app/StateMeter.php`. No migration, setting, container, scheduled job or API route.

## Gauge and trend

Both cards start with the same two pictures (`app/views/meter-charts.php`, plain SVG, no library):

- **Gauge**: the speed now. Its full scale is the highest ten-second speed of the last hour, printed under it, so
  a full gauge means «as fast as it has been in the last hour», not the capacity of the system.
- **«روند ۱۰ دقیقه‌ی گذشته»**: the speed of each finished ten seconds of the clock, with the value and time of a
  point under the pointer or finger. The scale on the left follows the highest point shown.

## «سرعت ارسال لحظه‌ای»

Refreshed every 2 seconds while the tab is visible, in total, per gateway and per kind of send
(«ارسال انبوه و کمپین‌ها», API, panel, scheduled, …):

| Number | Meaning |
|---|---|
| پیام در ثانیه | average of the last 10 finished seconds (one batch answers for hundreds of messages at once, so a single second would jump) |
| ۶۰ ثانیه / یک ساعت | messages the gateway accepted in that window |
| امروز | since midnight, in the server's time zone (Tehran) |
| پذیرفته‌نشده | recipients the gateway refused, or whose request failed or got no answer |

- «ارسال‌شده» means **accepted by the gateway**, not delivered to the handset.
- Messages are counted, not SMS parts.
- A message that fails and is retried counts as «پذیرفته‌نشده» on every failed try.
- Counted: everything sent through an HTTP or SMPP gateway or the legacy backend API. Not counted: Bale, Telegram,
  voice, LBA and regional bulk, and recipients dropped before any request (blacklist, opt-out, an
  operator the gateway does not carry, no time left for the request).
- The counters are for watching. Reports and billing keep using the database and are the source of truth.

## «استعلام وضعیت لحظه‌ای (message state)»

Requests to `/api/v1/messages/{id}/state`, `/otp/{id}/state` and `/bulk-jobs/{id}/state` (GET and POST): per
second, last 60 seconds, last hour and today, per route and for the 10 busiest customers (organizations), and
the average answer time of the last 60 seconds as measured on the server.

- «پاسخ‌داده‌شده» are the 2xx answers; the speed counts these. «خطا» is every other answer: unknown id (404),
  bad key (401), rate limit (429), a server error, …. A request with an unrecognised key has no customer.
- One request is one count, however many recipients its answer lists.
- `state_meter_record()` is called by `public/api/index.php` when the request ends. Other API routes are not
  counted here; «مرکز پایش API» covers them all.
- Files: `api-<messages|otp|bulk>`, `apiorg-<organization id>`, `apims` (milliseconds, requests). A customer who
  asks all day long takes up to 700 KB a day.

## How it works

`send_meter_record()` is called once per answered gateway request, in `gateway_send()` (HTTP),
`smpp_gateway_send()` and the legacy path of `dispatch_message_raw()` / `system_sms_send()`. It adds to two
files in `storage/send-meter`, the folder all containers share through the bind mount:

- `<day>.g<gateway id>.bin` (gateway 0 = legacy backend)
- `<day>.s-<source>.bin`

Each file is a 16-byte header with the day's two totals, then 8 bytes for every second of the day. Counting
is a locked read-add-write at a known offset; reading a window is one read. A file never exceeds 700 KB,
whatever the traffic. Files older than yesterday are deleted when a new day's file is created.

Measured on a small VM: about 12 µs per gateway request to count, and 3 ms to build the send card from 16 files.

**Database use.** Counting: none. Each refresh of the two cards (one request): only the panel's ordinary sign-in check (five
indexed one-row lookups). Gateway and customer names are read at most once every 5 minutes. The queue tables lower on
the page do query the database, within the limits described in [queue-monitor](queue-monitor.md).

## Limits

- It works for containers on **one server**. A worker on another machine would count into its own folder.
- Counting never delays a send: if a file is locked for more than 10 ms or cannot be written, that count
  is skipped. If the card stays at zero while messages go out, check that `storage/send-meter` is writable
  by the workers and by Apache (`www-data`).
- Workers count only once they run this code; `deploy.sh` restarts them when `app/` changes.
- To reset the counters, delete the files in `storage/send-meter`.

## Tests

`ApiStateSpeedTest` (state requests over HTTP), `tests/Unit/SendMeterTest.php` (windows, midnight, pruning, parallel processes),
`GatewayDispatchTest::testEveryGatewayRequestIsCountedInTheSendMeter` and
`GatewayAdminHttpTest::testTheLiveSendSpeedIsForAdminsOnly`.
