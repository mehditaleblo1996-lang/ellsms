# One-to-many sends («پیامک انبوه») and their report

## The two kinds of bulk send

| Kind | Persian name | Meaning | Where it is sent from | Bulk job `type` |
| --- | --- | --- | --- | --- |
| **manyToMany** | «نظیر به نظیر» (P2P) | each number gets **its own** text — a file of (number, text) rows | «ارسال پیامک» ← «نظیر به نظیر» (`/p2p-send.php`), the app's `kind: p2p`, `POST /api/v1/bulk-jobs` with `type: p2p`, «ارسال مجدد ناموفق‌ها» of a P2P job, Remote DB sync | `p2p` |
| **oneToMany** | «پیامک انبوه» | **one** text for many numbers | «ارسال پیامک» (`/new-send.php`), the app's `kind: simple` and «ارسال با کد پستی» (`/messages/aimed`, the app and `/api/v1/aimed/*`) | `onetomany` (or `gradual` when paced) |

Before this change a large «ارسال پیامک» send (more recipients than `import_sync_max_recipients()`,
which go through the import pipeline) was queued as `p2p`, so it showed up in «ارسال‌های نظیر به
نظیر» on `/p2p-send.php`. It is now `onetomany`:

- `public/new-send.php` creates the import with `source_type = 'onetomany'`; the import worker copies
  it to the bulk job (`import_create_bulk_job()`, allowed values `BULK_JOB_TYPES` in `app/import.php`).
- The app (`app/MobileBulk.php`) queues a `simple` send — small or large — as `onetomany`.
- «ارسال با کد پستی» (`app/AimedBulk.php`) stages its bulk job as `onetomany` (it was `p2p`).
- `/p2p-send.php` lists only `type = 'p2p'` jobs and `source_type = 'p2p'` imports, so a send from
  «ارسال پیامک» never appears there.
- The fast path for generated CSVs (`app/import_fast_worker.php`) and «ارسال خودکار نظیر به نظیر»
  (`app/P2pAutoSend.php`) treat `onetomany` like before, so a large send behaves exactly as it did.
- «ارسال مجدد ناموفق‌ها» of a `onetomany` job (`app/FailedResend.php`) creates a new `onetomany` job.
- Small direct sends (up to `import_sync_max_recipients()`) still go straight to the gateway and are
  recorded per recipient in `ellsms_message_attempts` under one reference id — they were never P2P.
- The job page (`/messages/bulk-jobs?id=`) of a `onetomany` / `gradual` job links back to the
  one-to-many report instead of the P2P list.
- Labels: «پیامک انبوه» in `sent_report_types()`, `SEND_CHANNELS` («عامل ارسال پیام» in the status and
  operator reports), the queue monitor, `report_bulk_type_label()` and the app's `type_label`.

## The report: «لیست پیام‌های ارسالی» and its «نوع درخواست» tabs

`/reports.php` (menu «گزارش و دریافت» ← «گزارش ارسال») has a row of tabs under the summary cards, one
per request type (`?type=`; the filter form keeps the open tab and no longer has a «نوع درخواست» select):

- **«همه پیام‌ها»** (default) lists every message one row per recipient (`app/Reports/SentMessages.php`);
  the recipients of one-to-many sends are in it with everything else (a large «ارسال پیامک» send's rows
  read «پیامک انبوه» in «نوع درخواست», a small direct send's «عادی / API»).
- **«پیامک انبوه»** (`/reports.php?type=onetomany`) lists one row per **send** (`app/Reports/SendRequests.php`)
  — every one-to-many send of the window, whatever its kind (direct / API, large, gradual, scheduled).
  The old link `?view=requests` opens the same tab.
  Only sends to **more than one number** are listed: a single-number send (an API verification code,
  a one-off message) is not one-to-many and stays in «همه پیام‌ها» / «عادی / API» only.
- «نظیر به نظیر», «عادی / API», «پیامک هوشمند», «ارسال تدریجی», «زمان‌بندی‌شده», «منشی پیامک», «تأیید لغو / دریافت مجدد», «ارسال
  حجیم»: that type's messages, one row per recipient.
  «پیامک‌های سامانه» (`?type=system`, admins only) holds the platform's sign-in codes and low-credit alerts
  ([`system-account.md`](system-account.md)). A tab keeps the other filters (dates, sender, …)
  and drops the status card filter.

Each row of the per-send view shows: row number, «شناسه ارسال» (`#<job id>` for a bulk job, the
message id of the first recipient for a direct send), sender line, user (admins / organizations),
«متن / عنوان» (the job title, if any, above the text), «نوع درخواست» (عادی / API, پیامک انبوه, ارسال
تدریجی, زمان‌بندی‌شده), «فرمت» (فارسی / انگلیسی), «پارت», «تاریخ ارسال», «وضعیت» and
**«توضیحات ارسال»** — chips with the number of recipients, sent, delivered (delivery-billing
viewers and admins only, like the rest of the report), failed and still queued, plus a coloured bar of
the same shares. Summary cards above the list count the sends, recipients, sent, failed and queued.

A bulk job that is still queued or sending also has «لغو» on its row (`send_requests_can_cancel()`: its owner
with the send permission, or an admin). It posts to the job page, which re-checks access, stops the rows not
sent yet and releases their reserved credit.

Clicking a row (or «جزئیات») opens:

- a bulk job → its job page `/messages/bulk-jobs?id=<id>` (per-recipient status, cancel, resend);
- a direct / scheduled send → the «پیام‌ها» list filtered to that send's recipients on its day
  (`?group=D:<reference id>` / `?group=S:<schedule id>`; `?group=B<job id>` works for a job too),
  with a notice and a link back.

### Sources

| Source | Rows | Grouped by |
| --- | --- | --- |
| `ellsms_message_attempts` (`reference_type` `direct_send`, `schedule`) | direct sends from «ارسال پیامک» and the API, scheduled sends | user, `reference_type`, `reference_id`, day (each run of a repeating schedule is its own row) |
| `ellsms_bulk_jobs` with `type` `onetomany` or `gradual` | large «ارسال پیامک» sends, «ارسال با کد پستی» sends and gradual sends | the job; the page's jobs get their live counts from `ellsms_bulk_items` |

P2P and smart sends are not one-to-many and are not in this view, and neither are regional sends, which
are not ELLSMS bulk jobs (their own pages cover them). Filters: user (admins), «مشتری ویژه», message / job id, sender,
text (bounded to `SENT_REPORT_TEXT_SEARCH_MAX_DAYS`), request type, date and time window, rows per
page. Tenant scope, hidden messages (`app/HiddenMessages.php`) and line masking work as in the
per-recipient list. The «گیرنده» and «وضعیت» filters and «دانلود» (CSV export) are hidden in this view; they work in the
per-recipient list.

## Migration

`db/migrations/2026_12_12_onetomany_send_type.sql`:

1. adds `onetomany` to `ellsms_bulk_jobs.type` and `ellsms_import_jobs.source_type`;
2. moves past sends out of the P2P list: imports still marked `p2p` whose file name is their random
   storage basename (only `new-send.php` and the app's typed-number sends write those — a P2P upload
   keeps the user's own file name), and their bulk jobs, become `onetomany`.

`db/migrations/2026_12_25_aimed_bulk_onetomany.sql` moves past «ارسال با کد پستی» jobs from `p2p` to
`onetomany`.

Both are rerun-safe and applied by `./deploy.sh` (`cron/db-migrate.php --apply`). The status and operator
reports read older days from a stored daily summary: days the `report-summary-worker` still rebuilds (the
last five weeks) follow the new type by themselves, older ones keep «نظیر به نظیر» for those sends.

## Tests

`tests/Integration/SendRequestsReportTest.php` — grouping, counts, P2P left out, the `group`
drill-down, type and text filters, who may cancel a row, and the import pipeline keeping `onetomany`.
`AimedBulkTest` / `AimedBulkHttpTest` cover «ارسال با کد پستی» in this view.
