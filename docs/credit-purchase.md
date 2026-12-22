# Buying credit by number of SMS (خرید اعتبار بر اساس تعداد)

On **/billing/credit** («خرید اعتبار», `public/buy-credit.php`) the customer asks for a **number of
SMS**, not a Rial amount. Everything on the invoice follows from that number:

| Line | Formula |
|---|---|
| Product («جمع جزء») | count × the customer's own Hamrah-e Aval (همراه اول) tariff |
| «ارزش افزوده» | `BILLING_TAX_PERCENT` (10%) of the product |
| «درآمد عمومی دولت» | count × 40 Rial |
| «مبلغ نهایی» (what the customer pays) | the sum of the three |
| **Credited to the wallet** | **the product only** |

Example, 10,000 SMS at 1,150 Rial: product 11,500,000 + VAT 1,150,000 + public revenue 400,000 =
13,050,000 Rial payable; the wallet gets 11,500,000 Rial.

Code: `app/CreditPurchase.php`. `credit_purchase_quote()` is the only place the amounts are put
together; the online gateway (`payment_start_online_credit_purchase()`), the manual methods
(`manual_payment_submit()`, [manual-payments](manual-payments.md)) and the Android app
([mobile-app](mobile-app.md)) all use it, so the same count costs the same everywhere. The figures the
page shows while typing are a preview; the server recomputes them and never reads an amount from the
request.

## The tariff

`credit_purchase_tariff()` takes the Hamrah-e Aval, **Persian** (فارسی), per-segment price from
`customer_tariff_rows()` — the same figure the customer sees on «تعرفه من» (/my-tariff.php): its own
price, else the list price times its tariff percentage, or its reseller's tariff. When the customer's
lines are priced differently, the dearest one is used, so the credit covers the requested number from
any of them. With no Hamrah-e Aval price at all the page says so and nothing can be bought.

A tariff may be a fraction of a Rial. The product is computed from thousandths of a Rial and rounded up
once, as a send is charged (`sms_pricing_cost_for_segments()`).

The wallet is still in Rial ([rial-currency](rial-currency.md)). How many messages the credit really sends
depends on the recipient's operator, the language and the number of segments.

## Settings (Settings → پرداخت آنلاین)

| Setting | Meaning |
|---|---|
| `min_credit_purchase` | Minimum purchase in Rial before VAT (default 100000). The minimum count is this divided by the customer's tariff, rounded up, unless the user has its own (below). |
| `sms_count_packages` | Suggested counts, comma-separated (default `1000,5000,10000,50000,100000`). Those below the customer's minimum are hidden. Replaces `credit_packages`, which held Rial amounts and is no longer read. |

One purchase is at most 100,000,000 SMS. The 40 Rial is `CREDIT_PURCHASE_PUBLIC_REVENUE_RIAL`.

### Minimum per user

A platform admin can set «حداقل تعداد خرید» for one user on **/users.php?edit=…**, tab «حساب و اعتبار»:
the fewest SMS that user may buy at a time, e.g. 50,000. It **replaces** the general minimum for that
user, whether higher or lower; empty returns to the general one. It applies to the online gateway, the
manual methods and the app, and hides the suggested counts below it. The change is audited
(`user.min_purchase_count`). It is per user: subsets and organization members have their own. An unpaid
invoice issued before the change can still be paid.

Stored in `ellsms_meta.min_purchase_count`, `db/migrations/2026_12_29_user_min_purchase_count.sql`; until
it is applied the card is not shown and the general minimum applies.

## Schema

`db/migrations/2026_12_28_invoice_sms_count.sql` adds `ellsms_invoices.public_revenue_amount` and
`ellsms_invoice_items.unit_price_millicredits` (the exact tariff; the item's `quantity` is the count).
Until it is applied, buying credit is refused with a "temporarily unavailable" message; every other
purchase works. Invoices issued before it are immutable and keep their amounts, paid or not.

Public revenue belongs to the invoice, not to a line:
`SUM(line_total) + public_revenue_amount = total_amount`.

Not affected: subscriptions, reseller packages and the number shop. They carry VAT only.

Tests: `tests/Unit/CreditPurchaseTest.php`, `tests/Integration/CreditPurchaseTest.php`.
