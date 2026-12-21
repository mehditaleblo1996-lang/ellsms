# Dedicated gateway per operator (درگاه اختصاصی هر اپراتور)

An operator can be given its own sending gateway, either for **every line** or for **one sending line**.
Recipients of that operator are then sent through it, whatever route or line pin the send would otherwise
use. Recipients of every other operator, and every other line (for a one-line choice), keep the gateway
they had.

Example: line `98500040957831` is pinned to `smpp_192_168_111_80`, which carries only Hamrah-e Avval.
Its Irancell recipients go through `smpp_armaghan_mtn` and its Rightel recipients through
`smpp_armaghan_rightel` (`docs/smpp-gateway.md` §The Irancell and Rightel gateways). Other lines send
Irancell and Rightel as before. A bulk send to all three operators is split into one request per gateway.

## Where it is set

**Platform Admin → درگاه‌های پیامک → «درگاه اختصاصی هر اپراتور»** (`/sms-gateways.php`, under the
gateway list).

**For one line**, there are two places that edit the same rows:

- **Numbers page** (`/numbers.php?id=…`, «ویرایش شماره» → **«درگاه به تفکیک اپراتور»**, under «درگاه ارسال»):
  - One select per operator. «— مثل بقیه (درگاه ارسال بالا / مسیر) —» means no row for that operator.
  - If an operator has an every-line choice, it is shown as a hint.
  - A chosen gateway that cannot send now is marked «هنوز استفاده نمی‌شود».
  - Saving replaces a row the line has under its other spelling (`98…` / without `98`), so a line never has two
    (`operator_gateway_set_for_line()`).
  - The list's «درگاه ارسال» column shows each operator row of a line under its pin, e.g. «ایرانسل: SMPP ایرانسل 192.168.111.80».
- **Gateways page**: «فقط برای یک خط» at the bottom of the card. It lists the rows set per line, each with
a «حذف» button. The add form takes the line, the operator and the gateway; saving an existing line and
operator pair replaces its gateway. A row for `98…` also matches the line written without `98`, and the
other way round. A line's row comes before the every-line choice.

**For every line**, the top of the card has one dropdown per active operator:

- **«— بر اساس مسیر (پیش‌فرض) —»**: no dedicated gateway. This is the behaviour before this feature.
- **A gateway**: that operator's recipients go through it.

On save the server checks that the gateway is active and carries the operator, or carries every
operator (none ticked on its «اپراتورها» tab). Otherwise the gateway would refuse the very recipients it
is meant for. A choice that is saved but not in use right now is marked red: «هنوز استفاده نمی‌شود».
Each change is audited (`gateway.operator_gateway`) and bumps the version of the gateways involved.

## Rules

| Topic | Behaviour |
|---|---|
| Order | the sending line's own dedicated gateway for the recipient's operator → the every-line dedicated gateway for that operator → the gateway pinned to the line (`docs/number-gateway.md`) → the route's gateway (sender route → operator route → default route) → the default gateway |
| Only when it can send | A dedicated gateway is used only while it is active, has sending on, is not a disabled mock, carries the operator and, for SMPP, has a stored password. Until then the recipient goes where it went before, so a half-configured gateway never holds up traffic. Once in use, a bind or SMSC failure is handled like on any SMPP gateway: retryable failures go back to pending (`docs/smpp-gateway.md`). |
| Unknown operator | A number whose operator is not recognised (no prefix match) is never sent to a dedicated gateway. |
| Price | The price matrix cell of the gateway that carries the message (`sms_pricing_gateway_for()`), so a dedicated gateway with its own prices is priced on them. Without them, the default row prices it. The route still provides `route_id`. |
| Part count | Like the line pin, the part count used for charging still follows the sending line's gateway (`docs/gateway-part-limits.md`). Give a dedicated gateway the same part sizes, or none. |
| Inbound / receipts | Not affected. Receipts are matched by the gateway that sent the message. |
| Gateway mode | Needs `SMS_GATEWAY_TRANSPORT=1`, as for every gateway. |
| Propagation | The map is loaded in one query and cached for `gateway_version_check_seconds()`; running workers pick up a change within that interval. |
| Cost | Sends from a line with no dedicated row (and no every-line row) skip the check entirely (`operator_gateway_applies_to_sender()`). For other lines the operator of each recipient is resolved from the cached prefix rules, in memory — no per-message query. |

## Code

- **Table:** `ellsms_sms_operator_gateways` (`sender`, `operator_id`, `gateway_id`; primary key
  (`sender`, `operator_id`); `sender` `''` = every line).
  - `db/migrations/2026_12_21_smpp_rx_port_operator_gateways.sql` creates it, and also adds `rx_port` to
    the SMPP connector.
  - `db/migrations/2026_12_22_smpp_armaghan_mtn_rightel.sql` fills it for Irancell and Rightel.
  - `db/migrations/2026_12_23_operator_gateways_per_line.sql` adds `sender` and narrows those two rows to
    the line `98500040957831`, so other lines are not affected. A row the admin changed in the panel is left alone.
- **`app/Sms/OperatorGateways.php`:**
  - `operator_gateway_map()`: operator → gateway, only the ones that can send.
  - `operator_gateway_for_destination()` / `operator_gateway_id_for_destination()`.
  - `operator_gateway_split_groups()`: splits route groups.
  - `operator_gateway_set()`: the panel's save (every line or one line), with its checks.
  - `operator_gateway_line_rows()`: the one-line rows for the panel.
  - `operator_gateway_choices_for_line()` / `operator_gateway_set_for_line()`: the numbers page.
- **Send path:** `gateway_send_for_dispatch()` splits the route groups and
  `gateway_send_for_dispatch_group()` sends a tagged group through its dedicated gateway. Direct sends,
  bulk, scheduled sends, the API and auto-reply all go through it.
- **Pricing:** `sms_pricing_gateway_for()` (`app/GatewayPrices.php`).
- **Tests:** `tests/Integration/OperatorGatewayTest.php`, `tests/Integration/NumberGatewayHttpTest.php`
  (the numbers page).
