# Sender report («گزارش شماره‌های فرستنده»)

How much every sender line — or every customer and each of its lines — sent over a Jalali date range:
messages and SMS parts, per mobile operator (همراه اول، ایرانسل، رایتل، سایر), per outgoing SMS gateway and
per status, with the totals and a per-day part.

| | |
|---|---|
| Page | `public/sender-report.php` — `/messages/reports/senders` |
| Menu | «گزارش و دریافت» → «گزارش شماره‌های فرستنده» (opens with the «گزارش ارسال» menu; permission `reports.view`) |
| Code | `app/Reports/SenderReport.php`, `public/assets/css/sender-report.css`, `public/assets/js/count-reports.js` |
| Data | `ellsms_operator_report_daily`, built by `report-summary-worker` ([operator-reports](operator-reports.md), [scheduler](scheduler.md)) |
| Migrations | none of its own; needs the operator report's (`2026_10_26_operator_report_daily.sql`, `2026_11_11_status_report.sql`, `2026_11_11_report_parts.sql`, `2026_11_25_operator_report_gateway.sql` for the gateways) |
| Setting | `SENDER_REPORT_CACHE_SECONDS` (300) |
| Tests | `tests/Unit/SenderReportTest.php`, `tests/Integration/SenderReportHttpTest.php` |
| API | none |

## The two modes

| Mode | Rows | A click opens |
|---|---|---|
| «بر اساس شماره فرستنده» (default) | one per line, with the customers that used it | the line: who used it and its days (`sender=`) |
| «بر اساس کاربر» (`view=users`, admins) | one per customer, with its number of lines | the customer: each of its lines (`user_id=`), and from there one line of it |

Filters: line (typed; an exact line first, else every line containing the digits; Persian digits work),
and for admins customer, gateway («درگاه خروجی») and «مشتری ویژه» ([vip-customers](vip-customers.md)); the
dates (default the last 30 days, at most 400), with امروز / دیروز / ۷ روز / ۳۰ روز / این ماه shortcuts. «دانلود
اکسل (CSV)» gives the shown rows with every operator and status in messages and parts.

* **«اپراتور گیرنده»** — a card per mobile operator with its logo, colour, share, messages, parts, statuses.
* **«درگاه خروجی»** (admins) — a card per SMS gateway the messages left through, with an icon by protocol
  (SMPP / web service) and its split by mobile operator. Queued messages, legacy backend sends and the
  days built before the gateway column are under «بدون درگاه ثبت‌شده».
* **«ارسال هر روز»** — chart and table per day, per month for a range over 62 days.

## What is counted

«کل ارسال» is the operator report's «مجموع ارسال‌شده»: everything but queued and cancelled. It is the sum of

| Group | Statuses |
|---|---|
| تحویل‌شده | `delivered` |
| بدون گزارش تحویل | `sent`, `unknown` |
| ناموفق | `undelivered`, `expired`, `rejected`, `blacklisted`, `invalid_sender` |

«در صف» and «لغوشده» are shown beside it, not in it.

## What a customer sees

Its own organization's lines, the operators and the days — no gateways, no other customers, no statuses;
«تحویل گرفته‌شده» only on delivery-based billing ([delivery-based-billing](delivery-based-billing.md)). The
platform's shared lines appear under their label («خط اشتراکی»), never the number.

## Speed: no heavy query on a click

1. The page never reads the message tables, only the daily summary. A day the worker has not built yet is
   **not** counted live: the page says how many days are missing and they appear once built. (The operator
   report does count such days live.)
2. The answer is cached in a file (`ellsms-sender-report-*` in the container's temp directory, readable by
   the web server only). One dataset per viewer scope and date range serves both modes, every opened line,
   customer or gateway, and the CSV; the per-day part is cached per opened item.
3. A cached answer is served as it is for `SENDER_REPORT_CACHE_SECONDS` (60 s while days are missing). Then
   only the list of built days is read; if none was rebuilt the same answer is kept. Otherwise one request
   recomputes it and the others get the previous answer meanwhile.

So figures lag by the worker's refresh (today every 5 minutes) plus the cache time; «آخرین به‌روزرسانی آمار» shows
the summary's build time. Cached files unused for a day are deleted.
