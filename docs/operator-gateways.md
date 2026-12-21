# Dedicated gateway per operator (درگاه اختصاصی هر اپراتور)

An operator can be given its own sending gateway. Every recipient of that operator is then sent through
it, whatever route or line pin the send would otherwise use. Recipients of every other operator keep the
gateway they had.

Example: the SMSC behind `smpp_192_168_111_80` carries only Hamrah-e Avval. Irancell recipients go
through `smpp_armaghan_mtn` and Rightel recipients through `smpp_armaghan_rightel`
(`docs/smpp-gateway.md` §The Irancell and Rightel gateways). A bulk send to all three operators is split
into one request per gateway.

## Where it is set

**Platform Admin → درگاه‌های پیامک → «درگاه اختصاصی هر اپراتور»** (`/sms-gateways.php`, under the
gateway list). It has one dropdown per active operator:

- **«— بر اساس مسیر (پیش‌فرض) —»**: no dedicated gateway. This is the behaviour before this feature.
- **A gateway**: that operator's recipients go through it.

On save the server checks that the gateway is active and carries the operator, or carries every
operator (none ticked on its «اپراتورها» tab). Otherwise the gateway would refuse the very recipients it
is meant for. A choice that is saved but not in use right now is marked red: «هنوز استفاده نمی‌شود».
Each change is audited (`gateway.operator_gateway`) and bumps the version of the gateways involved.

## Rules

| Topic | Behaviour |
|---|---|
| Order | dedicated gateway of the recipient's operator → gateway pinned to the line (`docs/number-gateway.md`) → the route's gateway (sender route → operator route → default route) → the default gateway |
| Only when it can send | A dedicated gateway is used only while it is active, has sending on, is not a disabled mock, carries the operator and, for SMPP, has a stored password. Until then the recipient goes where it went before, so a half-configured gateway never holds up traffic. Once in use, a bind or SMSC failure is handled like on any SMPP gateway: retryable failures go back to pending (`docs/smpp-gateway.md`). |
| Unknown operator | A number whose operator is not recognised (no prefix match) is never sent to a dedicated gateway. |
| Price | The price matrix cell of the gateway that carries the message (`sms_pricing_gateway_for()`), so a dedicated gateway with its own prices is priced on them. Without them, the default row prices it. The route still provides `route_id`. |
| Part count | Like the line pin, the part count used for charging still follows the sending line's gateway (`docs/gateway-part-limits.md`). Give a dedicated gateway the same part sizes, or none. |
| Inbound / receipts | Not affected. Receipts are matched by the gateway that sent the message. |
| Gateway mode | Needs `SMS_GATEWAY_TRANSPORT=1`, as for every gateway. |
| Propagation | The map is loaded in one query and cached for `gateway_version_check_seconds()`; running workers pick up a change within that interval. |

## Code

- **Table:** `ellsms_sms_operator_gateways` (`operator_id` primary key, `gateway_id`), created by
  `db/migrations/2026_12_21_smpp_rx_port_operator_gateways.sql`. The same migration adds `rx_port` to
  the SMPP connector. `db/migrations/2026_12_22_smpp_armaghan_mtn_rightel.sql` fills it for Irancell
  and Rightel.
- **`app/Sms/OperatorGateways.php`:**
  - `operator_gateway_map()`: operator → gateway, only the ones that can send.
  - `operator_gateway_for_destination()` / `operator_gateway_id_for_destination()`.
  - `operator_gateway_split_groups()`: splits route groups.
  - `operator_gateway_set()`: the panel's save, with its checks.
- **Send path:** `gateway_send_for_dispatch()` splits the route groups and
  `gateway_send_for_dispatch_group()` sends a tagged group through its dedicated gateway. Direct sends,
  bulk, scheduled sends, the API and auto-reply all go through it.
- **Pricing:** `sms_pricing_gateway_for()` (`app/GatewayPrices.php`).
- **Tests:** `tests/Integration/OperatorGatewayTest.php`.
