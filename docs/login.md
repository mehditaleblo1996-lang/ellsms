# Sign-in page (`/login.php`)

The page where every user (customer, reseller, staff, admin) signs in. It shares the home page's look
([landing.md](landing.md)): a white bar, the stone ground of the opening scene and a graphite foot. The form
stands in its start half and, on the platform's own host, a slider of real photographs showing what the panel
does fills its end half. After a correct username and password the user goes to the dashboard or,
with two-step sign-in on, to «تأیید دومرحله‌ای» (`/login/verify-2fa`). The sign-in logic (rate
limits, panel access, reseller host checks, blocked accounts, SMS / app codes) is unchanged by the
page's look and is described in [reseller-panel.md](reseller-panel.md) and the README. The SMS
code is sent and paid for by the system account ([system-account.md](system-account.md)), and still sent when
that account has no credit. It is recorded with `send_channel = login`: only platform admins see it in the message reports, not the
user's own panel ([status-report.md](status-report.md), «Messages only admins see»).

| File | What |
|---|---|
| `public/login.php` | The page: the sign-in logic and the markup (bar, form, foot) |
| `app/views/partials/login_slider.php` | The slider (platform host only): five slides, each a photograph with a small animated piece of the panel, a title and a line |
| `public/assets/css/login.css` | Tokens of the sign-in page (`.auth`), bar, form, foot, the reseller card and the narrow layout |
| `public/assets/css/login-slider.css` | The slider (`.ls`), camera moves (`ls-cam-*`), the wipe and the overlays (`.sc-*`) |
| `public/assets/js/login.js` | Show / hide password, the Caps Lock hint, the busy state of «ورود», and the slider |
| `public/assets/img/login/<name>-{760,1400}.webp` | The five photographs (below) in two widths |

No table, setting or migration belongs to the page's look. It reads the registration setting (whether
«ثبت‌نام کنید» is shown) and, on a reseller's host, that reseller's brand.

## Layout

- **Bar**: the DATIS mark and logo (to the home page), «صفحه‌ی اصلی», «راهنمای استفاده» and «تماس با ما».
  On a reseller's host: the reseller's logo or name and its support phone instead.
- **Form**: the title «ورود به حساب کاربری» with the home page's drawn underline, the line under it (or the
  reseller's own login text), the error / notice box, the two fields, «ورود», the two-step sign-in note and
  «حساب کاربری ندارید؟ ثبت‌نام کنید» when sign-up is open.
- **Caps Lock hint**: while typing in the password field with Caps Lock on, «کلید Caps Lock روشن است.»
  appears under it (`#authCaps`, `role="status"`).
- **«ورود»**: the home page's main button. Once the form is submitted (after the browser's own required-field
  check) the arrow is replaced by a spinner (`.is-busy`, `aria-busy="true"`); coming back with the browser's
  back button clears it.
- **Foot** (`.auth-bottom`): the graphite band with a light streak and the version; the slider stands in it.
- **Narrow screens (≤ 860px)**: the slider becomes a 210px banner above the form (photograph, title, ticks,
  pause; swipe to change). The bar keeps only the logo and «صفحه‌ی اصلی».
- **Short laptop screens (≥ 861px wide, ≤ 820px tall)**: tighter spacing so everything stays above the fold
  (checked at 1280×720).

## Two-step sign-in countdowns

`/login/verify-2fa` (`public/verify-2fa.php`, `public/assets/css/otp-timer.css`, `public/assets/js/otp-timer.js`):

- **«فرصت وارد کردن کد»**: a ring that empties over the SMS code's 3 minutes (`TWOFA_CODE_TTL_SECONDS`), amber
  in the last minute, red in the last 20 seconds, then «زمان کد تمام شد. کد تازه بگیرید.». A code spent by 5
  wrong tries shows as no longer valid at once. The SMS itself states the same validity.
- **«ارسال دوباره‌ی کد تا ۰:۴۵»**: the button opens by itself 60 seconds after the last SMS
  (`TWOFA_RESEND_COOLDOWN`), or later when the hourly limit is reached.
- **A limit is reached**: a grey ring shows when it opens again, for SMS requests (5 an hour,
  `RATE_LIMIT_2FA_RESEND_*`) and for entering codes (10 in 15 minutes, `RATE_LIMIT_2FA_VERIFY_*`). A request
  refused by a limit is not counted, so pressing again does not lengthen the wait. The app shares both limits.

**Setting the limits.** An admin sets both in «تنظیمات» → «محدودیت‌های ورود دومرحله‌ای» (`/settings.php#twofa-limits`):

| Setting (`ellsms_settings`) | Range | Empty = |
|---|---|---|
| `twofa_resend_max` SMS requests | 1–50 | `RATE_LIMIT_2FA_RESEND_MAX` (5) |
| `twofa_resend_window_minutes` | 1–1440 | `RATE_LIMIT_2FA_RESEND_WINDOW_SECONDS` (3600) |
| `twofa_verify_max` codes entered | 3–50 | `RATE_LIMIT_2FA_VERIFY_MAX` (10) |
| `twofa_verify_window_minutes` | 1–1440 | `RATE_LIMIT_2FA_VERIFY_WINDOW_SECONDS` (900) |

`twofa_limit()` (`app/bootstrap.php`) reads them. A change applies at once, also to a user who is locked now.
To let one locked user in: «کاربران» → «ریست محدودیت ورود» ([user-admin-header.md](user-admin-header.md)).
No migration.

The seconds come from the server (`twofa_code_seconds_left()`, `twofa_resend_wait()`, `twofa_verify_wait()` in
`app/backend.php`) and the server still decides; the page only counts down. A Google Authenticator code has
no ring: the app shows its own. Tests: `tests/Integration/TwoFactorTimersHttpTest.php`.

## The photo slider

| Slide | Photograph | Drawn over it |
|---|---|---|
| «پیامک هوشمند» | `template`: hands on a phone | A template, then three personalised messages popping in |
| «ارسال گروهی» | `bulk`: a city from above | Light running from one point to six across the city |
| «گزارش لحظه‌ای» | `report`: a laptop with charts | A sample report («نمونه») whose rows turn from «در صف» to «تحویل شد» |
| «منشی پیامک» | `autoreply`: a street at dusk | 02:14, a customer's question, typing dots, the automatic reply |
| «راهنمای شروع» | `start`: a laptop and a phone | The three steps, joined by a line that fills |

Each photograph moves like a slow camera (zoom in, pan, zoom out, rise), and the next one wipes in from the
side it waits on. A slide lasts `--ls-loop` (7.5 s); the active tick's fill is the timer. Pointer or keyboard
focus on the slider, or a hidden tab, holds the timer; the pause button also stops the camera and every loop.

**Sources.** Real photographs from [Unsplash](https://unsplash.com), used under the
[Unsplash License](https://unsplash.com/license) (free for commercial use, no attribution needed); cropped,
resized and compressed. They are illustrative: not DATIS premises, customers or the panel's own screens.
Originals, at `https://images.unsplash.com/photo-<id>`:

| File | Photo id |
|---|---|
| `template` | `1592890288564-76628a30a657` |
| `bulk` | `1477959858617-67f85cf4f1df` |
| `report` | `1460925895917-afdab827c52f` |
| `autoreply` | `1519501025264-65ba15a82390` |
| `start` | `1563986768609-322da13575f3` |

To replace one, keep its name and the two sizes (1400×1272, 760×690), with the subject above the lower third,
where the caption sits.

## Colours and reseller hosts

Button, focus ring, icons and links use `--a-brand`: the home page's button colour `#087F8C` or, on a
reseller's host, `--login-brand` from `brand_color_style()` (`app/ResellerPanel.php`). A reseller's host has no
slider and no streak: the form stands alone on a white card (`.is-reseller`), the foot stays graphite.

## Motion and accessibility

With `prefers-reduced-motion: reduce` nothing moves: every slide shows its finished frame and the slider does
not advance by itself (the ticks and arrows still work). Photographs and overlays are decoration (`alt=""`,
`aria-hidden`); each slide's title and line are real text. The form works without script (the reveal button,
Caps Lock hint and busy state are added by `login.js`).
