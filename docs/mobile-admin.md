# Platform admin in the Android app («مدیریت سامانه»)

What a platform admin can do on the phone without opening a panel page: watch the API traffic, watch the
sending queues, find a customer and change their account, and acknowledge alerts. Customers and resellers
never see it; every route answers 403 to them.

Code: `app/MobileAdmin.php` (handlers), routes in `public/api/mobile.php`. No table, migration or setting of
its own. The app side is in the `ellsms-mobile` repository from version 2.0.0; on an older panel (these routes
answer 404) the app opens the matching panel page instead. The rest of the mobile API is in
[mobile-app](mobile-app.md).

## Routes

Base `/api/mobile/v1`, platform admins only.

| Method & path | Mirrors | Notes |
|---|---|---|
| `GET /admin/api-monitor?range=&route=&method=&status=&options=1` | «مرکز پایش API» (`/admin/api-monitor`) | One snapshot of `api_monitor_fetch()`: state and freshness of the collector, requests per second now, totals, p50/p95/p99, the last 60 seconds, the trend of the range (`1h`, `24h`, `7d`, `30d`), and the busiest routes, networks and signed-in users. `options=1` adds the filter's choices. The app asks every 3 seconds while the screen is open. |
| `GET /admin/queues` | «مانیتورینگ صف‌ها» (`/admin/queue/monitor`) | The shared cached `queue_monitor_snapshot()`: totals, each queue, active campaigns, provider health, and `stalled` (messages ready but none being sent). |
| `GET /admin/users/{id}` | top of `/users.php?edit=…` ([user-admin-header](user-admin-header.md)) | Profile, status, credit, messages sent, lines, last sign-in, own minimum purchase, and the switches of «تنظیمات و دسترسی‌ها» with their text, state and lock — the app draws the list the server sends. |
| `POST /admin/users/{id}/credit` | «تغییر اعتبار» | `{amount, reason?, request_id}`: Rial, negative takes credit back (never below zero), at most 100,000,000,000 at a time. `wallet_manual_adjustment()` with an idempotency key made from `request_id`, so a request repeated on a bad network changes the credit once. |
| `POST /admin/users/{id}/password` | «رمز عبور» | `{password}`, under the panel's password rules. Signs the account out everywhere. |
| `POST /admin/users/{id}/settings` | the switches | `{key, on}` with `key` one of `admin`, `twofa`, `vip`, `p2p_auto_send`, `optout_suffix`. `on` is the state wanted, so repeating it changes nothing. `admin` on one's own account: 403. |
| `POST /admin/users/{id}/min-purchase` | «حداقل تعداد خرید» ([credit-purchase](credit-purchase.md)) | `{count}`; empty or null returns the user to the general rule. |
| `POST /admin/users/{id}/revoke` | «لغو دسترسی» | Takes panel access and the admin role away; never one's own. The account stays in `GET /admin/users` with `active: false, panel_access: false`, after the others; «فعال‌سازی دوباره» is on the web list only ([user-admin-header](user-admin-header.md)). |
| `POST /admin/alerts/{id}/ack` | «هشدارها» ([alerting](alerting.md)) | `AlertManager::acknowledge()`: stops the repeats. 409 when it is already acknowledged or resolved. |

Every write answers `{message, user}`: a Persian message to show and the user's fresh profile.

## Safety

- The same helpers, checks and audit actions as the panel page (`user.credit`, `user.password_reset`,
  `user.toggle_admin`, …); the application log marks those made from the phone with `via: mobile`.
- `resolve_ellsms_managed_user()` guards every user route: an account outside ELLSMS, or one whose access is
  revoked, answers 404 (for the latter the message says it is disabled).
- In the app every change asks for confirmation, and changing credit, the password, the admin role or
  access also asks for the phone's fingerprint, face or screen lock.
- The API monitor's private filters (exact IP, organization, key, user) and «نمایش IP کامل» are not
  available here: networks are masked, and those audited searches stay on the panel page.
- Emptying a queue («خالی کردن») stays on the panel page too.

## API monitor routes

These paths are in `ops/api-monitor/routes.json` and in the route map of `ops/api-monitor/nginx-http.conf`.
Until the new `nginx-http.conf` is installed on the edge, their traffic is counted under `/api/other`
([api-monitor-production-fa](api-monitor-production-fa.md)).

## Tests

`tests/Unit/MobileAdminTest.php` (the shape of the monitor and queue snapshots, unknown is never shown as
zero) and `tests/Integration/MobileApiHttpTest.php` (`testAdminMonitorsAndAlerts`, `testAdminManagesAUser`).
