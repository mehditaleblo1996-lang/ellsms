# Public home page (`/landing.php`)

> **Current landing refinement:** `landing-anti-slop.css` is the final landing-only layer; the
> earlier technical descriptions below document the original implementation and source assets.
> In the current page, the original hero image and the five services, CTAs, FAQ and official
> contact/legal settings are retained. The hero image is explicitly conceptual and signal animation
> has a manual pause/resume control with reduced-motion and offscreen handling. The central logo is
> steady. SMS and AI mock-ups are marked synthetic and are readable without JavaScript; the volume
> counter, floating chips, pointer spotlight, background waves and CTA aura/rings are removed.
> The customer directory lists the existing fourteen entries once, in natural colours, without
> a scrolling rail; customer affiliations were not independently revalidated in this design pass.
> The established Estedad/Vazirmatn fonts and navy/teal colours remain. Real cloud and IT/VoIP images
> are the same illustrative photographs; the existing attribution and licence documentation below
> is retained (photos are not represented as the company's premises). Browser regression:
> `tests/browser/landing-anti-slop.py` against a test instance via `LANDING_TEST_URL`.


The marketing home page that visitors who are not logged in see at the site root. A reseller's own
host has no landing page: it opens on the login (`reseller_brand_for_host()`).

It opens on the **ecosystem scene**: five service buildings wired by optical cables to a central DATIS
plinth, with the page's h1 beside it, then the graphite band «هر مشتری، پیام خودش» with a phone. Below come
three showcases (SMS, cloud, AI), the IT and telephony panels, customers, FAQ and a closing call to action.

| File | What |
|---|---|
| `public/landing.php` | The page: every section below, the `$customers` list, and two small inline scripts (on-screen animation triggers plus the cards' pointer spotlight; the IT / telephony carousels) |
| `app/views/public_header.php` / `public_footer.php` | Shared public chrome: the nav bar (with the «محصولات» submenu, `$productsMenu`, and the «درباره ما» submenu, see [about.md](about.md)), footer, scroll progress, `.lp-reveal` fade-in, and `--lp-nav-h` (the nav's measured height, used for anchor offsets). The header preloads the two main Estedad weights, takes an optional `$extraStyles` list of extra stylesheets for one page and an optional `$lpNavCurrent` (`'about'` / `'contact'`) that marks that nav link `aria-current="page"`. The footer's trust badges (ساماندهی، اینماد، the ecunion.ir «عضو اتحادیه کشوری کسب و کارهای مجازی» badge, which opens ecunion.ir's verification popup, and the «سازمان نظام صنفی رایانه‌ای کشور — استان تهران» badge, which for now links to the site's home page (`/`) — the company's member page on tehran.irannsr.org is kept commented out in `legal_nsr_badge_html()` to restore later; its green emblem and calligraphic caption are `public/assets/img/nsr-tehran-emblem.png` / `nsr-tehran-text.png`, the caption drawn as an SVG mask in the footer's text colour) come from `legal_trust_badges_html()` in `app/Legal.php` and are shared with the panel footer. The اینماد badge is the site's real eNamad seal (id `8308816`, constants `LEGAL_ENAMAD_ID` / `LEGAL_ENAMAD_CODE`): an image from `trustseal.enamad.ir` linked to its verification page, which is why the Content-Security-Policy `img-src` allows `https://trustseal.enamad.ir`. |
| `public/assets/css/style.css` | Design tokens of the public pages (`.lp-body`), the nav bar, footer, FAQ list, customer rail, `.lp-reveal` |
| `public/assets/css/home-hero.css` | The first two sections (prefix `.hx-`): the ecosystem scene with its cables, blinking mark and labels, and the graphite SMS band with the phone. Loaded only by `landing.php`. |
| `public/assets/img/home/ecosystem-scene.webp`, `sms-phone.webp` | The two pictures: the scene (1487×770, with no text, centre logo, rack lights or screen content in it) and the phone on its podium (488×316, transparent, empty screen) |
| `public/assets/img/brand/mark.svg`, `mark-teal.svg` | The DATIS mark alone: in the logo's colours for the nav bar, in turquoise for the plinth |
| `public/assets/css/home.css` | The rest of the page (prefix `.dx-`): showcases, IT/telephony panels, the visual layer (glows, spotlight, floating chips), FAQ layout, CTA. Loaded only by `landing.php`. |
| `public/assets/css/landing-ai.css` | The «منشی هوشمند» chat in the AI showcase (`.lp-banner-ai`, `.lp-ai-*`). Loaded only by `landing.php`. |
| `public/assets/css/landing-products.css` | The `.ps-*` primitives of the product scenes, and the IT / telephony carousels (`.pc-*`: carousel chrome and each slide's story). Loaded only by `landing.php`. |
| `app/views/landing_product_scenes/cloud.php`, `it-{1,2,3}.php`, `voip-{1,2,3}.php` | Animated SVG scenes: the cloud showcase, and the three slides of each of the IT / telephony carousels |
| `public/assets/fonts/estedad/` | Estedad (SIL OFL 1.1, `OFL.txt`), Arabic + Latin subsets, weights 400/500/700/800; `@font-face` rules in `fonts.css` |
| `public/assets/js/landing-customers.js` | Drives the `#customers` logo rail (scroll speed-up, hover glide, drag, centre focus) |
| `public/assets/img/customers/` | Customer logos for `#customers`, one file per customer named `<slug>.svg/.webp/.png/.jpg` |

There is no database table behind the page: it is fixed HTML. It reads only the registration setting
(how the FAQ says an account is obtained). No migration or setting is needed. The SMS packages managed
at `/pricing.php` (`ellsms_pricing_packages`) and the admin slides of «اسلایدر صفحه‌ی اصلی»
(`/slides.php`) are not shown on this page.

## Colours (public site and sign-in pages)

The public pages (home, «درباره ما», «تماس با ما», «راهنما», the legal pages) and the sign-in pages
(login, «ثبت‌نام», «تأیید دومرحله‌ای», «خروج») use a **white + graphite + turquoise** identity in a
60 / 30 / 10 split; the turquoise is the cyan-turquoise of the triangle in the DATIS logo. There is no
blue and no green in the UI; status colours (success / warning / error) keep their own meaning. The
logged-in panel keeps its own teal glass theme ([panel-ui-review.md](panel-ui-review.md#colours-and-glass-theme)): every value below is scoped to `.lp-body`, `.auth` or
`.login-body`, never to `:root`.

| Token | Value | Use |
|---|---|---|
| `--background` / `--surface` | `#F8FAFA` / `#FFFFFF` | Page background and cards (the 60%) |
| `--foreground` / `--muted-foreground` | `#25292B` / `#697477` | Headings and text / secondary text (4.6:1 on the background) |
| `--dark-surface` | `#25292B` | The graphite bands: the CTA, the footer, the scene panels, the about hero, section bar, statement and mission/vision cards (the 30% with the type) |
| `--primary` | `#11B8C5` | Primary buttons (with graphite text, 6.1:1), selected states, icons, highlights |
| `--primary-hover` | `#087F8C` | Hover of primary buttons (white text, 4.75:1), turquoise text on white |
| `--primary-ink` | `#076F7A` | Small turquoise text on the pale surface |
| `--primary-light` / `--primary-border` | `#E7F8FA` / `#B8E8EC` | Pale turquoise surfaces and their borders |
| `--border` | `#E4EAEB` | Hairlines and card borders |

- **Where:** the `.lp-body` token block in `public/assets/css/style.css` (it also maps the older
  names `--ink`, `--muted`, `--line`, `--card`, `--t-*`, `--charcoal` onto these, and holds the
  fluid type scale, radii, shadows and the `--ease` timing). The graphite bands re-declare `--ink`,
  `--muted`, `--line`, `--card` light-on-dark in the rule just below it (the `.lp-dark` utility class
  was removed with the last graphite band on the home page). The sign-in page's tokens are the `.auth` block of
  `public/assets/css/login.css` (slider: `.ls` in `login-slider.css`; see [login.md](login.md)); the pages around sign-in get
  theirs from `.login-body` in `style.css`.
- **Type:** Estedad (self-hosted, OFL) on the public and sign-in pages, with Vazirmatn as fallback;
  headings use `clamp()` sizes. The home page and `/login.php` set body text in Vazirmatn and headings in Estedad 700. The panel still uses Vazirmatn ([font-integration.md](font-integration.md)).
- **Logo:** the official DATIS logo in its own colours (`assets/img/brand/logo.svg` in the nav and on
  a white plate in the footer) — it is never recoloured.
- **Scenes:** the SVG scenes and the AI chat were recoloured to the turquoise hue; their motion is
  unchanged. «تلفن و ارتباطات سازمانی» keeps its amber.
- **Reseller hosts:** `brand_color_style()` (`app/ResellerPanel.php`) also sets `--login-brand`,
  `--login-on-brand` and `--login-brand-hover`, so a reseller's own host shows its colour on the
  sign-in page instead of the turquoise.

## Sections, top to bottom

| Anchor | Section |
|---|---|
| — | **Hero**: the ecosystem scene (below) with the `<h1>` «یک اکوسیستم، برای همه نیازهای فناوری شما», the line «ارتباطات، زیرساخت و هوشمندسازی؛ در یک مسیر.» and two actions: «مشاوره با کارشناسان» (→ `/contact.php`) and the panel login («ورود به پنل پیامک» / «بازگشت به داشبورد») |
| `#product-sms` | Graphite band «هر مشتری، پیام خودش»: opens the SMS line, with the phone rising over the scene (below) |
| — | Showcase: the SMS platform «از ارسال انبوه تا گزارش هر پیام، همان لحظه» — four features, its channels (پیامک، پیام صوتی، پیام در بله), and a mock-up of «قالب ← پیام شخصی هر ردیف ← گزارش تحویل» |
| `#product-cloud` | Showcase: cloud and infrastructure, with the animated rack scene |
| `#product-ai` | Showcase on a light full-width band (page background with a faint turquoise tint, hairline borders): AI and automation, with the «منشی هوشمند» chat as a light chat window (white card, grey customer bubble, pale-turquoise reply bubble, white chips; colours from the `.lp-body` tokens in `landing-ai.css`) (its button opens `/guide.php#guide-ai-secretary`) |
| `#product-it`, `#product-voip` | Two companion panels: IT services and enterprise telephony, each with a three-slide animated carousel (below) and four sub-services |
| `#customers` | «مشتریان و همکاران»: one static grid of the existing customer logos (see below) |
| `#faq` | Questions (includes «منشی هوشمند چیست و چه هزینه‌ای دارد؟») |
| — | Call to action: «مشاوره با کارشناسان» and the panel login |

The nav is a full-width white bar that stays at the top (a soft shadow once the page scrolls): the DATIS mark
and logo on the right (the mark only above 1080px); «محصولات» (`/landing.php#product-sms`, with a submenu of
the five product lines, `$productsMenu` in `public_header.php`), «راهنمای استفاده», «درباره ما» (`/about`, with a
submenu of that page's sections, see [about.md](about.md)) and «تماس با ما» in the middle; and «ورود به پنل
پیامک» («بازگشت به داشبورد» when logged in) on the left. Under 980px the links fold into a card opened by the
menu button. The FAQ (`#faq`) has no nav link; it is reached by scrolling.

The content of the old seven-slide banner lives on in the showcases: bulk SMS, the smart template and
the live report in `#product-sms` (with voice and Bale as channels), «منشی هوشمند» in `#product-ai`.
The products' texts are those of the former product rows, unchanged. No figures, clients or claims are
invented: the one number on the page (۱۲٬۴۸۰ in the report mock-up) is labelled «نمونه».

### Visual layer (depth, light and hover)

All in `home.css` (blocks «depth and light», «call to action»), no images or libraries; everything decorative is `aria-hidden` with no pointer events.

- **Section kickers** (`.dx-kicker`) are small pale-turquoise pills with a dot instead of a dash;
  accent words (`.dx-accent`) use a deep-to-bright turquoise gradient ink (plain colour in forced-colours
  mode).
- **Showcase visuals** (`.dx-show-visual`) sit on a soft turquoise glow over a fading dot grid. The SMS
  mock-up has coloured window dots, deeper tinted shadows and two floating glass chips that bob gently:
  «گزارش تحویل — هر پیام، همان لحظه» and «زمان‌بندی — با تقویم شمسی» (`.dx-float`; they fade in after the
  mock-up has built; the second is hidden on phones).
- **Spotlight**: the mock-up windows, the graphite scenes and the IT / telephony panels (`.dx-spot`)
  get a turquoise border light that follows the pointer (`--mx`/`--my`, set by the small script after
  the panels; hover-capable devices only). Feature rows (`.dx-feats li`) become a light card under the
  pointer and their icon tile fills turquoise; the panels lift 4px on hover.
- **Customers**: the logo rail runs on a frosted white band between two turquoise hairlines, with
  slightly larger logos (72px).
- **FAQ**: an open question gets a turquoise edge on its start side and a filled turquoise toggle;
  closed ones nudge sideways on hover.
- **Closing CTA**: graphite gradient with a drifting turquoise aura, a faint grid fading from the ring
  side, and two brushed-metal rings (`.dx-cta-ring`, `.is-2`).
- Reduced motion: the floating chips and the CTA aura stand still, and nothing lifts on hover.

### Hero: the ecosystem scene

`section.hx-hero` in `landing.php`, styles in `home-hero.css`. One picture carries the buildings; everything
that moves or is text is drawn over it in the picture's own 1487×770 coordinates, so it stays aligned at every
size. The frame is at most 1800px wide; beyond that the picture's sides fade into the background.

- **Optical cables** (`svg.hx-wires`, data in `$hxScene` / `$hxRim`): each cable is traced over the picture's
  own. A turquoise core (`.hx-wire-base`) covers the white tube and packets of white light with a halo
  (`.hx-wire-flow`, `.hx-wire-halo`: dashes on `pathLength="100"`, `hx-flow`) run from each building to the
  plinth and around its rim, slowly and softly (5–7 s a cycle, `--t`). Node dots send out a ring (`hx-ring`).
- **Rack lights** (`.hx-leds`): the servers' lights in the cloud and IT buildings, in six groups that blink out
  of step (`hx-led`).
- **Monitors** (`.hx-screens`): growing bars, text that writes itself, the chip with light on its traces and a
  scan line, and a ringing phone on the operator's screen. Lights and monitors are in
  `app/views/landing_ecosystem_live.php`; in the picture the racks are dark and the screens empty.
- **The mark in the centre** (`.hx-mark`) switches on and off every 3.2 s (`hx-blink`): a dim grey copy under a
  lit turquoise one with a glow and a pool of light on the plinth. There is no wordmark on the plinth.
- **Labels** (`a.hx-label`): the five product lines, from `$productsMenu`, each a link to its section
  (`#product-*`). Hovering or focusing one makes its cable run faster (`:has()`).
- **Replacing the picture:** keep the size and re-trace the paths, dots and label boxes in `$hxScene`, and the
  lights and screens in `landing_ecosystem_live.php`.
- Up to 1080px the copy stands above the scene, which is cropped to its buildings (`.hx-scene` at 121% width);
  up to 640px the labels keep a fixed readable size.
- The lights pause while the section is off screen (`.is-paused`, set by the script for `[data-hx-live]`). With
  `prefers-reduced-motion` the cables and mark stay lit and nothing moves.

### The SMS band («هر مشتری، پیام خودش»)

`section.hx-band#product-sms`: a graphite band pulled up over the scene's floor, with the headline, one
sentence, and the phone standing on its podium above the band's top edge. The text on the phone's glass is HTML
sheared to its tilt (`.hx-phone-*`, `--u` = one picture pixel), a sample message labelled «نمونه»; the bubble
pops in when the band is reached. Light runs along two streaks behind it (`.hx-streaks`). The phone is
`aria-hidden`. Under 1080px the copy stands above the phone.

### IT and telephony carousels

Each of the two panels opens with a three-slide carousel (`$renderProdCarousel()` in `landing.php`; slides
`app/views/landing_product_scenes/it-1..3.php` and `voip-1..3.php`, 440×250 SVGs on the graphite scene
surface; IT in turquoise, telephony in its amber). Every slide is a short story on a 7 s clock (one-shot
keyframes with fill `both`, plus a few loops); only the active slide animates, so its story replays from
the start each time it comes on.

| Slide | Story |
|---|---|
| IT 1 «پشتیبانی و پایش شبکه» | Core switch with live traffic (packets both ways) to the office, laptops, Wi-Fi and a branch; at 2 s the branch link fails (amber dashes, «!»), a wrench works on it, at 4.6 s it is back with a check; «پایش شبانه‌روزی» chip |
| IT 2 «سرور و مجازی‌سازی» | Rack with blinking LEDs, activity bars and a scan line; three VMs (Windows, Linux, Mail) rise onto the virtualisation layer one by one, fill their boot bars and get a check; CPU and RAM gauges fill |
| IT 3 «امنیت و نگهداری» | Threats fly in and burst on a turning firewall ring; the shield draws its check; the «نگهداری و به‌روزرسانی» checklist (وصله‌های امنیتی، پشتیبان‌گیری، بررسی آسیب‌پذیری) ticks off while the update bar fills |
| Telephony 1 «سانترال تحت شبکه» | An incoming call rings («تماس ورودی…»), the IP PBX routes it (scans past ۱۰۱, lights ۱۰۲), ۱۰۲ rings, then «در حال مکالمه» with a live voice wave |
| Telephony 2 «منشی گویا و صف تماس» | «سلام، به داتیس خوش آمدید» types out; the IVR menu highlights ۱، ۳ and settles on «۲ پشتیبانی», «انتقال به پشتیبانی ←»; callers move up the queue to the agents |
| Telephony 3 «شعب، دورکاری و ضبط مکالمات» | Head office, branch and a remote colleague connected through the VoIP hub with calls flowing on the arcs; a blinking REC badge over a waveform; the «گزارش تماس‌ها» bars grow |

**Controls.** A caption (the slide title, e.g. «پشتیبانی و پایش شبکه»; no number) and three dots; the active dot is a pill whose fill is
the 7 s clock, and its `animationend` advances to the next slide, so pausing that one animation pauses the
carousel: on hover/focus (`.is-hold`) and while the panel is off screen (`.is-live` off). Dots jump to a
slide; a horizontal swipe steps (right = next, RTL). Accessibility: `role="group"` +
`aria-roledescription="carousel"/"slide"`, inactive slides `aria-hidden`, the caption is
`aria-live="polite"`, dots are buttons with `aria-label` and `aria-current`. Reduced motion: no clock (no
autoplay), each slide shows its finished state, dots still switch slides. No new table, setting or
migration.

### Office phone and address

The phone and address on «تماس با ما», in the public footer and in the provider block of the legal pages
come from the settings `contact_phone` / `contact_address` («تنظیمات ← تماس با ما»). They were filled in
by `db/migrations/2026_10_27_contact_office_details.sql` and set to the current values (phone
۰۲۱-۶۶۹۵۰۵۹۱; address «تهران، خیابان جمهوری، برج آهنگ», without plak and unit) by
`db/migrations/2026_12_14_contact_office_update.sql`, which overwrites what is stored.

### Animated background

Every public page (home, «درباره ما», «تماس با ما», «راهنما», the legal pages: all that use
`app/views/public_header.php`) has one fixed, decorative layer behind the content, `.lp-bg`, matched to
the light identity: two soft turquoise glows that float slowly, two layers of thin wave lines that drift
sideways at different speeds (120s / 180s, opposite directions) — the front layer stroked with a
repeating turquoise gradient (`#lpBgShine`, period 1600 like the waves) so each line brightens and fades
along its length, the back layer a faint graphite — and ten faint light streaks (2px, soft turquoise
tail and a pale head; every second one thinner). All of it is kept faint so it never competes with the content that glide right to left (six on phones). The wave paths are generated in the
header (`$lpBgWave`): each strip is 3200 units wide and repeats every 1600, so sliding it by −50% loops
with no seam; on narrow screens the strip is at least 2000px wide so the waves stay gentle. Only
transform/opacity animate (compositor only), the layer is `aria-hidden` with no pointer events, it stands
still without streaks for `prefers-reduced-motion`, and it is hidden for `prefers-contrast: more`. Styles:
the «Animated page background» block in `style.css`. Full-width bands let it show through: the cloud
showcase's band is 72% white and the AI band is a transparent turquoise tint.

### Motion

Reveals use `.lp-reveal` (`public_footer.php`). Showcase mock-ups
(`[data-dx-live]`) build once when they come on screen; the product scenes (`[data-lp-prod-scene]`)
animate only while on screen. Everything uses transform/opacity and stops for `prefers-reduced-motion`.

## «مشتریان و همکاران» (`#customers`)

One tile per customer from the `$customers` list at the top of `landing.php`: the banks اقتصاد نوین,
سرمایه, کارآفرین, سینا, ملی ایران, پارسیان, گردشگری, and «وزارت آموزش و پرورش» (`education`) 
«وزارت ارتباطات و فناوری اطلاعات» (`ict`), and the companies تپسی (`tapsi`), اسنپ (`snapp`),
دیجی‌کالا (`digikala`), دیوار (`divar`) and جابینجا (`jobinja`). Each entry has a `slug`, the Persian `name`, a one-letter
`mono` and a brand `color`.

The logo is the first of `public/assets/img/customers/<slug>.svg`, `.webp`, `.png`, `.jpg` that exists,
shown **monochrome** by default: the inline SVG filter `#lp-logo-mono` (in the section markup) paints
every pixel charcoal and turns its darkness into opacity, so the file's white square disappears and the
logo stays as a grey mark on the white page (opacity .7; .85 on touch screens, which have no hover).
On hover or keyboard focus the tile lifts and the logo shows in its own colours on a white plate, with
the name brightening. With no file the tile shows a monogram badge instead (grey by default, filled with
the customer's `color` on hover), so a missing logo never breaks the layout. The logo files themselves
stay full-colour on white; no separate monochrome copy is needed. To add or
replace a logo, drop the file in that folder (a square, trimmed image, e.g. 240×240 WebP); to add a
customer, add a row to `$customers`.

The tiles run as one edge-to-edge **rail** (`.lp-marquee`) moving to the right, with the ends faded out
by a mask. The `.lp-marquee-track` holds the list twice, so the loop is seamless. Only the first copy is
exposed to screen readers (the second is `aria-hidden`).

Motion is driven by `public/assets/js/landing-customers.js` (loaded right after the section, adds
`.is-live`):

| Behaviour | Detail |
|---|---|
| Base speed | 38 px/s to the right |
| Scroll | scrolling down pushes the rail faster, scrolling up runs it backwards; the boost fades out in about a second |
| Hover / focus | the rail glides to a stop under the pointer and starts again smoothly |
| Drag | mouse or touch drags the rail sideways and the throw keeps its momentum (`touch-action: pan-y`, so a vertical swipe still scrolls the page) |
| Centre focus | tiles near the middle are full size; towards the ends they shrink (×0.86) and fade (`--s`, `--o`) |
| Tile effects (CSS) | tiles have no plate or border at rest; the hovered/focused tile gets a card background, lifts 4 px, and its logo turns from monochrome to full colour on a white plate |

The script runs only while the section is on screen and the tab is visible. Without it the rail runs on
a plain CSS animation (70 s per loop) that pauses on hover. With `prefers-reduced-motion` the script
does nothing and the rail is replaced by one still, wrapped list of every customer. Styles:
`.lp-marquee-*` and `.lp-bank-*` in `style.css`.

## Products (`#product-*`)

| Anchor | Product line | Sub-services | Visual | Buttons |
|---|---|---|---|---|
| `#product-sms` | سامانه پیامکی و بازاریابی | ارسال انبوه و هدفمند، پیامک هوشمند با قالب پویا، زمان‌بندی و ارسال دوره‌ای، منشی هوشمند و وب‌سرویس | Phone band, then template → personal messages → delivery report mock-up | Panel login, «راهنمای استفاده» |
| `#product-cloud` | خدمات ابری و زیرساختی | سرور مجازی (VPS)، هاست و دامنه، فضای ذخیره‌سازی ابری، پایش و پشتیبان‌گیری | Cloud over blinking racks, globe, storage (`cloud.php`) | `/contact.php` |
| `#product-ai` | هوش مصنوعی و اتوماسیون | تولید محتوا با هوش مصنوعی، اتوماسیون فرآیندهای کسب‌وکار، دستیار و چت‌بات هوشمند، گزارش و تحلیل خودکار | «منشی هوشمند» chat | `/guide.php#guide-ai-secretary`, `/contact.php` |
| `#product-it` | خدمات فناوری اطلاعات | پشتیبانی شبکه، نصب و راه‌اندازی سرور، نگهداری و پشتیبانی نرم‌افزار، مشاوره‌ی امنیت زیرساخت | Network, shield, gears (`it.php`) | `/contact.php` |
| `#product-voip` | تلفن و ارتباطات سازمانی | سانترال تحت شبکه (VoIP)، منشی تلفنی و صف تماس، اتصال شعب و دورکاری، ضبط و گزارش مکالمات | VoIP core linking offices and a mobile (`voip.php`) | `/contact.php` |

Only the SMS panel is sold inside the panel; the other four lines are services ordered through
«تماس با ما», so the page names no prices. The texts are in the section markup of `landing.php`.
Scenes are included through a closure (`$renderProdScene`), so their loop variables cannot leak into
the page; they sit on graphite `.dx-scene` panels and show their fully drawn still frame when off
screen.

## Real photographs for public IT and VoIP showcases

The six photographs are authentic documentary/source photos, not AI-generated, not Datis facilities; overlaid paths/labels illustrate example workflows, not telemetry. All WebP derivatives are cropped, resized, and compressed; their original licenses apply to the image derivatives, not application code. Public attributions appear immediately below the cards in the photo credits disclosure.

- `services/it-1-{480,960}.webp` — [Cable racks at grid computing center, Fermilab with blue lights.jpg](https://commons.wikimedia.org/wiki/File:Cable_racks_at_grid_computing_center%2C_Fermilab_with_blue_lights.jpg) by ENERGY.GOV (U.S. Department of Energy); [public domain (U.S. Government work)](https://commons.wikimedia.org/wiki/File:Cable_racks_at_grid_computing_center%2C_Fermilab_with_blue_lights.jpg#Licensing).
- `services/it-2-{480,960}.webp` — [Datacenter Server Racks (22370909788).jpg](https://commons.wikimedia.org/wiki/File:Datacenter_Server_Racks_%2822370909788%29.jpg) by Carl Lender; [CC BY 2.0](https://creativecommons.org/licenses/by/2.0/).
- `services/it-3-{480,960}.webp` — [Technician monitoring room at NERSC data center.jpg](https://commons.wikimedia.org/wiki/File:Technician_monitoring_room_at_NERSC_data_center.jpg) by Derrick Coetzee; [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/).
- `services/voip-1-{480,960}.webp` — [IP-телефон Cisco SPA303.jpg](https://commons.wikimedia.org/wiki/File:IP-%D1%82%D0%B5%D0%BB%D0%B5%D1%84%D0%BE%D0%BD_Cisco_SPA303.jpg) by Anton Pishchulin (Антон Пищулин) ; [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/).
- `services/voip-2-{480,960}.webp` — [Cisco phone.jpg](https://commons.wikimedia.org/wiki/File:Cisco_phone.jpg) by Garvid; [CC BY 3.0](https://creativecommons.org/licenses/by/3.0/).
- `services/voip-3-{480,960}.webp` — [Ip-phones.jpg](https://commons.wikimedia.org/wiki/File:Ip-phones.jpg) by Anton Pishchulin (Антон Пищулин); [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/).

Landing-specific typography uses the self-hosted Estedad 700 display face and Vazirmatn 400/500/600 for body and controls. Hero text shares a continuous scale across the tablet/desktop breakpoint. At compact widths, the complete ecosystem photograph stays visible and five readable links are grouped below it. The scene cards retain six selectable slides with hover/focus/visibility/offscreen pause, reduced-motion respect, explicit pause, arrow navigation and touch.

## Documentary cloud showcase

The cloud section uses two new, distinct, authentic photo sources, separately from
the IT and VoIP pictures. The responsive WebP photos are cropped/resized; the
schematic overlay is a conceptual illustration rather than live customer
telemetry or a claim that the facilities belong to Datis. The actual four service
descriptions and CTAs are unchanged.

- `cloud/racks-{480,960}.webp` — [CSIRO ScienceImage 2042 A row of computer servers in a server rack.jpg](https://commons.wikimedia.org/wiki/File:CSIRO_ScienceImage_2042_A_row_of_computer_servers_in_a_server_rack.jpg) by CSIRO, [CC BY 3.0](https://creativecommons.org/licenses/by/3.0/).
- `cloud/power-{200,400}.webp` — [UPS Power Management Module, racks with network cabling in NERSC data center.jpg](https://commons.wikimedia.org/wiki/File:UPS_Power_Management_Module,_racks_with_network_cabling_in_NERSC_data_center.jpg) by Derrick Coetzee, [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/).

Attribution is available via the disclosure below the cloud visual. The signal
paths are separate SVG overlays, aligned to the physical photo/inset, with CSS
service-node emphasis. The existing landing intersection observer stops
offscreen motion; the dedicated pause control also respects document visibility
and OS reduced-motion preferences.
