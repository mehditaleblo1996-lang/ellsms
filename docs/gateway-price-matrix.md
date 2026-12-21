# SMS price matrix: gateway × operator × encoding

The price of one SMS segment depends on three things:

- **the sending gateway** (عامل ارسال): the dedicated gateway of the recipient's operator
  (`docs/operator-gateways.md`), else the gateway pinned to the sending number, else the gateway of
  the route chosen for that recipient, else the default gateway;
- **the destination column**: each active operator, **سایر** (an Iranian number whose operator is
  unknown) or **بین‌الملل** (a number outside Iran, i.e. not starting with 98);
- **the encoding**: فارسی (any non-ASCII character, UCS-2) or لاتین (GSM-7), the same rule
  `sms_parts()` uses.

Code: `app/GatewayPrices.php`; table: `ellsms_gateway_prices` (migration
`2026_10_14_gateway_price_matrix.sql`); form: `app/views/price_matrix.php`.

## Where it is set

- **Global matrix:** تعرفه‌ی پیامک → تعرفه‌ی درگاه‌ها. A list price; each account's tariff
  percentage applies to it.
- **Per account:** Users → edit → تعرفه‌ی اختصاصی. The same table; a filled cell is that account's
  exact price (no tariff percentage); an empty cell shows the global value greyed out and falls back
  to it.

Every cell without a saved price shows its default in grey, editable in place: on the global table
the default row (whose own default is the route price: the default route's price for that operator,
else the fallback); on an account's table the account's default row, else what the global table
gives that cell times the account's tariff percentage — what the account pays for it. A grey value submitted unchanged is not saved, so the cell keeps following the default;
an edited value is saved; a cleared cell has no own price and falls back to the default
(`gateway_price_defaults()`, `gateway_prices_drop_defaults()`).

In both tables the top row of each column has an input and a ↓ button that writes that value into
every gateway of the column; an empty value clears the column. Nothing is saved unless every cell is
a valid positive Rial amount (up to three decimals; `1,124` and Persian digits are accepted).

## The default row

Both tables start with a **پیش‌فرض همه‌ی درگاه‌ها** row (stored as `gateway_id` NULL,
`gateway_slot` 0, migration `2026_10_15_gateway_price_default_row.sql`). It is the admin-set default
tariff: it prices every gateway that has no value of its own in that cell, including gateways added
later and sends with no gateway at all (the legacy backend path).

## Shared-service rows

Under the gateways, both tables have two more rows, «سرویس اشتراکی خدماتی» and «سرویس اشتراکی تبلیغاتی»
(`GATEWAY_PRICE_SHARED_SERVICE` / `GATEWAY_PRICE_SHARED_PROMO`, stored as `gateway_id` NULL with
`gateway_slot` 4294967001 / 4294967002). They price only messages of the shared sending service
(`docs/shared-service.md`), whatever line or gateway carries them: the account's row, else the global row
× the tariff percentage, else the normal price of the sending line. On an account's table an empty shared
cell shows the global row × the account's percentage in grey; on the global table it has no default. The
column ↓ buttons do not fill these rows.

## How a message is priced

`sms_pricing_price_messages()` works out the cell (gateway, column, encoding) for each message and
takes, in order:

1. the account's cell for that gateway, else the account's default row → exact price,
   `price_source = 'customer_price'`;
2. the global cell for that gateway, else the global default row → price × tariff percentage,
   `price_source = 'gateway_price'`;
3. otherwise the route price (تعرفه‌ها) or the fallback, × tariff percentage, as before.

A cell also prices a recipient the route catalog could not price. Platform admins are still not
charged. Snapshots keep the unit price actually charged, so later changes never alter past sends.

## Who can have own prices

Accounts not under a reseller. An account under a reseller pays the reseller's tariff, and reseller
profit is computed from tariffs; such accounts get no form, saving is refused and pricing ignores
any row. A reseller itself may have own prices. A sub-organization pays its parent organization's.

## Preview, scheduling and revert

Neither table saves straight away: its button opens a **preview** of what the change does to the last
30 days of real traffic (customers touched, monthly revenue shift), and the change is then applied now
or at a chosen time; every applied change can be reverted in one click from «تاریخچه‌ی تغییرات تعرفه»
under the table. See [`price-changes.md`](price-changes.md) (migration `2026_11_20_price_changes.sql`;
without it the tables save directly).

## History

Cells are effective-dated: saving closes the changed cells' current period and opens a new one at
the same instant (UTC); unchanged cells are untouched. Pricing reads the period in effect at the
pricing instant, so an import costed at analysis time and a retried send keep their price. Every
save is audited (`gateway_prices.saved`) and recorded as a price change (`ellsms_price_changes`, with
the values it replaced, `docs/price-changes.md`).

The per-operator account prices of the previous version (`ellsms_customer_operator_prices`) were
copied into the matrix by the migration: each price on every active gateway, both encodings, the
"every other operator" price into both سایر and بین‌الملل.
