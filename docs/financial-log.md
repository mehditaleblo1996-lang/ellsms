# Financial log (تاریخچه مالی)

**«مالی» → «تاریخچه مالی»** (`/financial-log.php`): every increase and decrease of an account's balance,
with the balance before and after it, read from the wallet ledger (`ellsms_wallet_transactions`,
`app/wallet.php`). Filters: user (admins), type, direction (increase/decrease), date range; a CSV
download of the filtered list. A platform admin sees every account, anyone else only their own.
The system account (id 0, [`system-account.md`](system-account.md)), which pays for sign-in codes («کد ورود به
پنل») and low-credit alerts, is found by its username, `notification` (or its name, «حساب سامانه»), in the user filter.
Code: `app/FinancialLog.php` (queries, labels), `public/financial-log.php` (page, CSV). No API route.

The same ledger, one Jalali month at a time with opening and closing balances, totals by type,
messages per operator and a PDF, is **«صورت‌حساب ماهانه»** (`/billing/statement`,
[`statement.md`](statement.md)); each message's own charge and refund is in its detail drawer
([`message-cost.md`](message-cost.md)). What a month was spent on, per service, is **«ریز مصرف»**
(`/billing/usage`, [`usage.md`](usage.md)).

## «مدیریت اعتبار» — charging a customer (admins)

On **مدیریت → کاربران** each row has a **«شارژ اعتبار»** icon (wallet; its name pops up on hover). It
opens this page filtered to that customer (`/financial-log.php?user_id=<id>`), headed by a card with
their name, current credit, «ویرایش کاربر» and **«مدیریت اعتبار»**. The button opens a dialog:
«اعتبار جاری», «اعتبار جدید» (recomputed as you type), «مبلغ موردنظر» (rial; Persian or Latin digits,
thousands separators are added), «افزایش» / «کاهش» and «توضیحات» (optional, stored as the ledger
row's reason; a default is used when empty). «ذخیره» posts `do=credit_adjust`.

- Platform admins only (`require_admin()`, so not during a support session); CSRF-checked; the target
  must be a panel account (`resolve_ellsms_managed_user()`).
- Goes through `wallet_manual_adjustment()` — the same path as the credit form on the user's edit
  page: a `manual_credit` / `manual_debit` ledger row with `actor_user_id`, plus `user.credit` in the
  audit log. A decrease larger than the balance stops at zero (the dialog warns).
- Each rendered dialog carries a one-time token used as the idempotency key
  (`credit_dialog:<user>:<token>`), so a double-submit applies once while a new, identical
  adjustment from a freshly opened dialog applies again.
- No migration, no API route. Test: `tests/Integration/FinancialLogCreditDialogHttpTest.php`.

## A bulk send is one row

How a bulk send (p2p, smart, gradual, imports, regional, aimed — `ellsms_bulk_jobs`) is charged:

1. When the send is queued, its whole worst-case cost is **reserved**: the available balance drops at
   once. There is no ledger row for this step.
2. Each message the provider accepts is charged on its own ledger row (`sms_debit`, reference
   `bulk_job:{id}`, idempotency key `commit:bulk_item:{item id}`). That row takes the money from the
   reservation, not from the available balance, so its own balance before and after are equal.
   These per-message rows are required: delivery refunds (`app/DeliveryRefunds.php`) and crash-replay
   protection are keyed on them.
3. When the send finishes or is cancelled, what was not spent comes back in one
   `reservation_release` row.
4. Rarely, after the send finished: rows that the provider's own report shows as sent although the
   worker had failed them as `[SEND_UNCERTAIN]` are charged by
   `cron/bulk-reconcile-provider-report.php` — same `sms_debit` type, reference and key, but taken from
   the available balance (balance before ≠ after), because the reservation is already released. They
   are part of the send's row like any other charge (`docs/job-queue-architecture.md`).

The log therefore shows a bulk send as **one row**, «هزینه‌ی ارسال گروهی», with:

- **کاهش**: the sum of its per-message charges (what the send actually cost);
- **شرح**: «ارسال گروهی #<id> — N پیامک», linking to the send's page; «در حال ارسال» while it is
  still sending;
- **مانده بعد**: the balance once the send settled — after its release row, or after its last charge
  when nothing was left to release; **مانده قبل** = مانده بعد + the cost. While the send is still
  running: مانده بعد = the balance after its last charge (the whole reservation is still held) and
  مانده قبل = that + the reservation.

These balances are exact when nothing else touched the account while the send ran; with overlapping
activity the row still shows the send's real cost and the real balance at its settlement.

**How a page is built (speed).** Not with a `GROUP BY` over the ledger: that took ~5 s for the
admins' unfiltered view on 740k ledger rows. `financial_log_page_ids()` walks the ledger backwards by
primary key in chunks of small rows (id, reference), keeps every non-bulk row and only the newest row
of each bulk job, leaves out jobs already met, and stops once the page is full (~50 ms for that same
view). Each job's figures come from its reservation and a few indexed lookups
(`financial_log_bulk_job_facts()`: cost = reserved − still reserved or − released; the release row by
its idempotency key; the row count by the `(reference_type, reference_id)` index), never by reading
all its charge rows. The total row count is the other rows plus `COUNT(DISTINCT reference_id)` of the
bulk rows. No extra index is needed; the existing primary key, `(reference_type, reference_id)` and
`uniq_idempotency` are used. A group is identified by `reference_type = 'bulk_job'` alone: charges and
releases are the only ledger rows written with it.

A filter for «برگشت رزرو ارسال‌نشده» or «فقط افزایش» lists the raw ledger rows instead
(`financial_log_grouped()`). Direct, scheduled, API and other sends were always one row each and stay so.

## Totals: a reservation release is not an increase

The summary cards above the table (`financial_log_totals()`):

- **«جمع افزایش»** — every positive row **except `reservation_release`**, grouped or not.
- **«جمع کاهش»** — every negative row (charges, transfers out, admin decreases, …).
- **«برگشت رزرو ارسال‌نشده»** — shown only when not zero: the sum of the `reservation_release` rows,
  kept apart. Every kind of send (direct, API, scheduled, file, regional, voice, Telegram, LBA, bulk)
  reserves its worst-case cost first — the balance drops with **no ledger row** — and the release only
  gives back the unspent part of that reservation, so it is not income.
- **«در رزرو ارسال‌های در جریان»** — shown only when not zero, when one account is in view: credit held
  by sends still running (`wallet_balance()['reserved']`), already off the current credit but not
  charged yet.

A file send («ارسال از فایل») used to add one such release as large as the whole send, because
confirming it reserved the cost a second time for its bulk job and released the file's reservation.
Since 2026-11 the reservation is handed over instead (`wallet_move_reservation()`,
[`large-import-architecture.md`](large-import-architecture.md)), so a file send shows only its
«هزینه‌ی ارسال گروهی» row; the old rows remain in the history.

So, over an account's whole history: **جمع افزایش − جمع کاهش − در رزرو = اعتبار فعلی**. (Until
2026-11 releases of non-bulk sends were counted in «جمع افزایش», so the increase total overshot the
real credit by every such release — e.g. an account showing +3,230,241,548 / −1,221,264,264 against a
credit of 778,735,736.) The monthly statement already treated releases the same way
([`statement.md`](statement.md)). Test: `tests/Integration/BulkBillingTest.php`
(`testAReleaseOfAnyOtherSendIsNotAnIncrease`).

## Mismatch check (مغایرت مالی ارسال گروهی)

Because the summed row hides the per-message detail, every charged bulk send is checked when it
finishes (`run_bulk_send_pass()`, `app/BulkFastWorker.php`) or is cancelled (`bulk_cancel_campaign()`),
by `bulk_billing_check_job()` in `app/BulkBilling.php`:

- messages sent (`status = 'sent'`) = messages charged (`sms_debit` rows);
- amount charged = the prices frozen on the sent messages (`price_cost_credits`; skipped when a row
  has no frozen price);
- the reservation is released, and reservation = charged + released.

A send with no reservation (an admin's own send, a free send) is not charged and not checked. A send
that does not add up is:

- recorded once in **`ellsms_bulk_billing_issues`** (migration
  **`db/migrations/2026_11_17_bulk_billing_issues.sql`**);
- flagged **«⚠ مغایرت: …»** on its financial-log row and in the CSV, and on the send's page
  (`/messages/bulk-jobs?id=…`) — platform admins only;
- announced to every platform admin as a panel notification (event `billing.bulk_mismatch`,
  «مغایرت مالی ارسال گروهی», severity error) and posted to the support Telegram group
  (`telegram_chat_id`, the «تماس با ما» chat) — once, the first time it is found;
- logged as `bulk.billing.mismatch` (with the figures) and counted in the `bulk.billing.mismatch` metric.

Without the migration the check still logs, notifies and posts, but nothing is flagged in the log.
A failing check is logged (`bulk.billing.check_failed`) and never stops the worker.

Tests: `tests/Unit/FinancialLogTest.php`, `tests/Integration/BulkBillingTest.php`,
`tests/Integration/FailedResendHttpTest.php` (page and CSV).
