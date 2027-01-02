# Dashboard («داشبورد»)

The panel's home page (`/index.php`, `public/index.php`) for a logged-in admin or customer. Its data
comes from ELLSMS's own send records — bulk items (`ellsms_bulk_items`, by `claimed_at`) and gateway
direct / scheduled / auto-reply / secretary sends (`ellsms_message_attempts`) — through
`app/Dashboard.php`; the legacy backend's `outbound_message` is not read. An admin sees every account,
a customer their own sends (or their organization's), minus anything an admin hid from the customer's
panel (`app/HiddenMessages.php`).

From top to bottom: shortcut tiles (ارسال سریع، افزودن مخاطب، خرید اعتبار، گزارش ارسال — each only when
its menu is open for the account), reseller announcements, the account-setup card (onboarding), today's
band and cards, the 7 / 30 day chart with its ring, and two tabs «آخرین پیامک‌ها» / «ارسال‌های حجیم اخیر». The cards, the chart and
the two lists are lazily loaded parts (`app/LazyParts.php`): the page answers at once and they fill in.

## Today's band and cards

«کل پیامک‌های امروز» is a wide band in the brand colour: the day's total on the right, and beside it
the day **hour by hour** (`dashboard_hourly_counts()`) — a solid line for today up to the current hour and a
dashed one for the whole of yesterday, both on one scale, with each hour's figures on hover and the busiest
hour named above. The hours count messages (not parts), the same ones as the total. Time runs from right
to left, like the rest of the panel. Under the band is a card per outcome, each with a bar showing its
share of the day's messages.

Each count is for today in Tehran time. The bold number is SMS parts («پارت»), the small line the
message count («N پیام») — see [message-parts](message-parts.md). The comparison chip («↑ ۱۲٪ نسبت به
دیروز») compares with yesterday **up to this same time of day** (`dashboard_yesterday_counts_so_far()`);
for «ناموفق» a rise shows red.

What the cards show depends on whether the viewer sees delivery reports (`delivery_status_visible()`:
admins and customers on [delivery-based billing](delivery-based-billing.md)).

**With delivery reports — the band and four cards**

| Card | Counts | Field |
|---|---|---|
| «کل پیامک‌های امروز» | every message tried today: accepted by the provider + refused at send time | `total` |
| «ارسال‌شده امروز» | accepted by the provider and not reported delivered: still waiting for a report, or reported undelivered (failed / rejected / expired) | `not_delivered` |
| «تحویل‌شده امروز» | the delivery report says delivered; also «نرخ تحویل» = delivered ÷ accepted | `delivered` |
| «ناموفق امروز» | refused at send time (never accepted by the provider) | `send_failed` |
| «در صف ارسال» | recipients still waiting in running bulk sends and in the API send queue (not tried yet, so not in «کل»), plus the number of active schedules | `dashboard_queued_count()` |

So «ارسال‌شده» + «تحویل‌شده» + «ناموفق» = «کل پیامک‌های امروز». A message moves from «ارسال‌شده» to
«تحویل‌شده» when a delivered report arrives; one reported undelivered stays in «ارسال‌شده» (the operator
did accept it). «ارسال‌شده» has no comparison chip, since yesterday's messages have mostly had their
reports by now. Note the 7 / 30 day chart splits differently: its «ناموفق» also holds messages reported
undelivered, and its «در انتظار گزارش» only the ones still waiting.

**Without delivery reports — the band and three cards**: «کل پیامک‌های امروز» (accepted + refused), «ارسال‌شده امروز»
(everything the provider accepted), «ناموفق امروز» (refused at send time only) and «در صف ارسال»;
«ارسال‌شده» + «ناموفق» = «کل».

`dashboard_counts_between()` returns `sent`, `delivered`, `failed`, `send_failed` (and their `*_parts`);
`dashboard_with_totals()` adds `total` = sent + send_failed and `not_delivered` = sent − delivered (never
below 0), for counts and parts alike.

**Layout** (`.dash-hero`, `.dash-stats` in `public/assets/css/panel.css`). The cards sit in one row, in two
columns at 1100 px and below; the band stacks its curve under the total at 760 px and below; on phones the
shortcuts become a row of app-style tiles.

## 7 / 30 day chart

«پیامک‌های ۷ روز اخیر» / «… ۳۰ روز اخیر» — one stacked bar a day (`dashboard_daily_breakdown()`):
«تحویل‌شده», «در انتظار گزارش» and «ناموفق», with a tooltip of the day's figures. The ring «سرنوشت
پیام‌ها» beside it adds the same days up. Without delivery reports both show «ارسال‌شده» and «ناموفق».

The range is the `?days=30` parameter (anything else is 7, `dashboard_chart_days()`). The «۷ روز» / «۳۰ روز»
links work as plain links; `public/assets/js/panel-tools.js` fetches only the `chart` part instead and keeps
the range in the address, so the 30-second refresh below does not reset it.

## Lists

«آخرین پیامک‌ها» — the latest 10 sent or failed messages (`dashboard_recent_messages()`); «ارسال‌های حجیم
اخیر» — the latest 5 bulk sends with progress (`dashboard_recent_jobs()`); while one is sending the tab
refreshes every 30 seconds.

No public API route, periodic job, setting or migration.
