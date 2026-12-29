# Bale gateways («درگاه‌های Bale»)

Sends a copy of a message to the recipient's account in the **Bale** messenger through a provider,
first PishgamRayan. Customers tick «به Bale هم ارسال شود» on a send page or pass `"bale": true` to the
API: the SMS goes out as always, and the same text (or code) also goes to Bale, **at Bale's own price**.

Code: `app/BaleGateways.php` (gateways, prices, queue, money), `app/Bale/PishgamBale.php` (the
provider), `app/ExtraChannels.php` (the check boxes), `app/Api/Handlers/Bale.php`,
`cron/bale-worker.php`. Migration: `db/migrations/2027_01_10_bale_gateways.sql`.

This is not the older Bale channel ([bale-channel](bale-channel.md)), which talks to Bale's own business
API and is now «پنل قبلی بله», for platform admins only.

## Pages

| Page | Who | What |
|---|---|---|
| «درگاه‌های Bale» `/admin/bale-gateways` | admin | gateways: address, token, senders, the file of text messages, prices, per-second cap, connection check, test send |
| «تعرفه‌ی پیامک» › tab «Bale» `/admin/sms/pricing?tab=bale` | admin | each gateway's prices; one customer's own gateway and prices |
| «گزارش Bale» `/messages/bale` | everyone | the messages, with filters and CSV. A customer sees their organization's, without the provider. An admin also filters by customer and provider («سرویس‌دهنده»), gets both summaries, and can refund an unknown message |
| «پنل قبلی بله» `/admin/bale-legacy` | admin | the older channel's settings and record |
| «تعرفه من» `/my-tariff.php` | customer | what one Bale code / text costs them |

Closing the menu «ارسال و گزارش Bale» (`bale`) for a user closes the report, the check box and the API too.

## Setup

1. `SMS_GATEWAY_MASTER_KEY` must be set: the token is stored encrypted with a key derived from it.
2. In PishgamRayan's panel (`sms.pishgamrayan.com`): register this server's public IP under «کاربران ← آی‌پی‌های
   امن» with «استفاده برای ساخت توکن» and have it approved; then create a token with the «ارسال پیام» permission
   under «تنظیمات ← توکن» and have that approved as well. IPs outside Iran and private IPs are refused.
3. On «درگاه‌های Bale» add the gateway with the token and press «بررسی اتصال», which also lists the account's
   Bale senders.
4. **Codes** need only the OTP sender. **Texts** also need a file: PishgamRayan accepts a text only together
   with a file it has approved (`socialMediaFileId`), e.g. a logo. Upload one on the gateway's page (png, jpg,
   jpeg, pdf, mp3, mp4, mkv; ≤ 10 MB), ask PishgamRayan's support to approve it, then press «استفاده برای پیام متنی».
5. Set the prices, enable the gateway and make it the default.

A kind (code / text) that is not fully set up, or has no price, is off for customers; the check box is
then shown disabled with the reason.

## Where a copy can be sent from

| From | Copies |
|---|---|
| «ارسال پیامک» (direct, scheduled, gradual, large lists) | Bale, Telegram |
| «نظیر به نظیر», «پیامک هوشمند» | Bale (each row's own text) |
| `POST /api/v1/messages` with `"bale": true` | Bale text |
| `POST /api/v1/otp` with `"bale": true` | Bale code |
| `POST /api/v1/bale/messages`, `POST /api/v1/bale/otp` | Bale only, no SMS |

- The choice is checked before the SMS goes out. Afterwards a copy that cannot be made (e.g. too little
  credit left) never undoes the SMS: the page or the API's `bale` object says why.
- A copy goes out only when the SMS was accepted. Numbers that opted out of the line («لغو۱۱») and, when
  asked, blacklisted numbers are left out. The text is the SMS's, including an added «لغو۱۱».
- A schedule or a file keeps the choice in `extra_channels` (`ellsms_schedule`, `ellsms_import_jobs`) and
  makes the copy when it runs / is confirmed. A gradual send's copy follows the same pace.
- Cancelling the SMS send does not cancel a copy that is already queued: cancel it on «گزارش Bale».

### «به تلگرام هم ارسال شود»

Sends the text from the customer's **own** Telegram account ([telegram-user-service](telegram-user-service.md))
as a «اطلاع‌رسانی» campaign with that service's prices and limits. The box is disabled while the service is
off, not enabled for the customer, or no account is connected. Above the admin's warning threshold the
customer must also tick that they accept the risk of their account being limited.

## Codes

PishgamRayan's OTP method takes only the code; the text around it is Bale's. The code must be 4–8 digits
(the provider's guide gives no length for Bale; this is its rule for voice codes). For `POST /otp` it is
the value of the template's variable named `code`, or of its only variable. A code not sent within 5
minutes is dropped. Once final, the stored code is replaced with `••••`.

## Money

- Price × recipients is reserved (`bale_send`) when the send is queued. Per message, whatever its length.
- `accepted` and `unknown` are charged; `failed` and `cancelled` are not, and the rest is released when
  the send ends. The charges of one worker claim are one ledger row.
- `unknown` = no readable answer after the request went out (timeout, 5xx, a worker that died). It may have
  been delivered, so it is never sent again. If PishgamRayan's panel shows it was not sent, an admin
  presses «ارسال نشده (بازگشت هزینه)».
- Platform admins pay nothing. Bale messages do not count against a plan's SMS quota.

## Sending

`cron/bale-worker.php` (container `bale-worker`, one instance) takes at most `tps` due messages of each
gateway per second, codes first, and sends them at once, **one recipient per request**: the provider's
answer covers a whole request and does not say which recipient failed. A refusal that surely sent nothing
and may pass (no connection, 429, codes 20, 21, 27) is retried up to 5 times, a code after 5 seconds and a
text after a minute. A disabled gateway keeps its queue; archiving it fails the queue at no cost.

| Provider answer | State |
|---|---|
| 2xx with `statusCode` 0, 1, 2 or 32 | accepted («ارسال شد») |
| the same with `blackListCount` > 0 | failed |
| any other `statusCode`, or a 4xx | failed (or retried, above) |
| timeout, 5xx, unreadable | unknown |

**No delivery reports:** the provider documents none for Bale, and does not say what happens to a number
without a Bale account. «ارسال شد» means the provider accepted the message. For the same reason there is no
automatic «Bale first, SMS if it fails».

`make bale-worker-once` runs one pass by hand. The service is on «وضعیت سرویس‌ها» ([system-status](system-status.md)).

## Open points in the provider's guides

Handled defensively, to confirm with PishgamRayan (031-34049): the OTP parameter is `code` in the table and
`codes` in every sample (`codes` is sent); the sender list is `privateNumbers` in the table and
`privateaNumbers` in the sample (both are read); `DeleteFile` does not say whether the id goes in the query
or the body (both are sent); delivery status, rate limit and non-Bale numbers are not documented.

## Staging

`ops/staging/sanitize.sql` disables the gateways, deletes their tokens and cancels the queue of a production
copy. To test on staging, enter a token there; its messages are real. The staging server's IP must be approved.

## Tests

`tests/Integration/BaleGatewayTest.php`, `tests/Integration/BaleGatewayHttpTest.php`, against
`tests/fixtures/fake_pishgam_bale_server.php`.
