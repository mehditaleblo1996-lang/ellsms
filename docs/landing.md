# Public home page (`/landing.php`)

The marketing home page that visitors who are not logged in see at the site root. A reseller's own
host has no landing page: it opens on the login (`reseller_brand_for_host()`).

It is built as a short guided story rather than a catalogue: a brand statement (the page's h1), the cinematic hero core with a click-to-explain card per service line, three showcases (SMS, cloud, AI), the IT and
telephony panels, customers, FAQ and a closing call to action.

| File | What |
|---|---|
| `public/landing.php` | The page: every section below, the `$customers` list, and two small inline scripts (on-screen animation trigger plus the cards' pointer spotlight; the hero core's orbit and pointer tilt) |
| `app/views/public_header.php` / `public_footer.php` | Shared public chrome: the floating nav (with the «درباره ما» submenu, see [about.md](about.md)), footer, scroll progress, `.lp-reveal` fade-in, and `--lp-nav-h` (the nav's measured height, used for anchor offsets). The header preloads the two main Estedad weights, takes an optional `$extraStyles` list of extra stylesheets for one page and an optional `$lpNavCurrent` (`'about'` / `'contact'`) that marks that nav link `aria-current="page"`. The footer's trust badges (ساماندهی، اینماد، the ecunion.ir «عضو اتحادیه کشوری کسب و کارهای مجازی» badge, which opens ecunion.ir's verification popup, and the «سازمان نظام صنفی رایانه‌ای کشور — استان تهران» badge, which for now links to the site's home page (`/`) — the company's member page on tehran.irannsr.org is kept commented out in `legal_nsr_badge_html()` to restore later; its green emblem and calligraphic caption are `public/assets/img/nsr-tehran-emblem.png` / `nsr-tehran-text.png`, the caption drawn as an SVG mask in the footer's text colour) come from `legal_trust_badges_html()` in `app/Legal.php` and are shared with the panel footer. The اینماد badge is the site's real eNamad seal (id `8308816`, constants `LEGAL_ENAMAD_ID` / `LEGAL_ENAMAD_CODE`): an image from `trustseal.enamad.ir` linked to its verification page, which is why the Content-Security-Policy `img-src` allows `https://trustseal.enamad.ir`. |
| `public/assets/css/style.css` | Design tokens of the public pages (`.lp-body`), the floating nav, footer, FAQ list, customer rail, `.lp-reveal` |
| `public/assets/css/home.css` | Everything specific to this page (prefix `.dx-`): intro, hero stage and its 3D core with the explanation card, showcases, IT/telephony panels, the visual layer (glows, spotlight, floating chips), FAQ layout, CTA. Loaded only by `landing.php`. |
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
  headings use `clamp()` sizes. The panel still uses Vazirmatn ([font-integration.md](font-integration.md)).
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
| — | **Intro** (first, centred): a frosted eyebrow pill «پنج خط خدمت، یک تیم پشتیبانی» with a pinging turquoise dot; the page's `<h1>` «یک شریک فناوری برای همه‌ی نیازهای کسب‌وکار شما» (accent words in a turquoise gradient ink with a hand-drawn stroke drawn in under them); a short paragraph; and three actions: «مشاوره با کارشناسان» (→ `/contact.php`), the panel login («ورود به پنل پیامک» / «بازگشت به داشبورد») and «آشنایی با داتیس رایان» (→ `/about`) |
| — | **Hero**: the signature core (below), centred on a stage (see «Visual layer»), with the hint pill «روی هر خدمت بزنید تا معرفی شود؛ …» (a small hand icon nudging sideways) under it. Clicking a service node opens its explanation card (see below). |
| `#product-sms` | Showcase: the SMS platform — four features, its channels (پیامک، پیام صوتی، پیام در بله), and a mock-up of «قالب ← پیام شخصی هر ردیف ← گزارش تحویل» |
| `#product-cloud` | Showcase: cloud and infrastructure, with the animated rack scene |
| `#product-ai` | Showcase on a light full-width band (page background with a faint turquoise tint, hairline borders): AI and automation, with the «منشی هوشمند» chat as a light chat window (white card, grey customer bubble, pale-turquoise reply bubble, white chips; colours from the `.lp-body` tokens in `landing-ai.css`) (its button opens `/guide.php#guide-ai-secretary`) |
| `#product-it`, `#product-voip` | Two companion panels: IT services and enterprise telephony, each with a three-slide animated carousel (below) and four sub-services |
| `#customers` | «مشتریان و همکاران»: one scrolling rail of monochrome customer logos (see below) |
| `#faq` | Questions (includes «منشی هوشمند چیست و چه هزینه‌ای دارد؟») |
| — | Call to action: «مشاوره با کارشناسان» and the panel login |

The nav is a light bar floating over the page (frosted white, hairline border, a soft shadow once the
page scrolls): the DATIS logo on the right, «محصولات» (`/landing.php#product-sms`, the first showcase), «سوالات»
(`/landing.php#faq`), «راهنمای استفاده», «درباره ما» (`/about`, with a submenu of that page's sections,
see [about.md](about.md)) and «تماس با ما» in the middle, and «ورود به پنل پیامک» («بازگشت به داشبورد»
when logged in) on the left. Under 980px the links fold into a card opened by the menu button.

The content of the old seven-slide banner lives on in the showcases: bulk SMS, the smart template and
the live report in `#product-sms` (with voice and Bale as channels), «منشی هوشمند» in `#product-ai`.
The products' texts are those of the former product rows, unchanged. No figures, clients or claims are
invented: the one number on the page (۱۲٬۴۸۰ in the report mock-up) is labelled «نمونه».

### Visual layer (depth, light and hover)

All in `home.css` (blocks «intro», «the stage under the core», «depth and light», «call to action»), no
images or libraries; everything decorative is `aria-hidden` with no pointer events.

- **Hero stage** (`.dx-stage` in `.dx-hero`): a slowly turning turquoise aura (blurred conic + radial
  gradient), a perspective grid floor that drifts towards the viewer under the core, and a soft white
  light beam; the whole stage fades out at its top and bottom edges so no glow is cut off.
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
- Reduced motion: the aura, floor, ping, swash, hint nudge, floating chips and CTA aura stand still (the
  swash is shown drawn), and nothing lifts on hover.

### The signature core (hero)

A graphite sphere with a glass shell and the DATIS mark, a brushed-metal ring and a wide second ring in
tilted planes, and the five service lines orbiting on the main ring. CSS 3D draws the rings and light
effects. The hub and product buttons live on a separate flat layer so text and SVG glyphs are painted
at their display size. Invisible anchors on the main ring supply each button's screen position, size
and stacking order. The scene scales per breakpoint with `--k`.

**Sharp icons.** Every frame the script snaps each button's position to whole device pixels and gives
its ball an even whole-pixel size (`--ball`) and its icon an even whole-pixel size (`--ico`, ≈ 42 % of
the ball), so the 24-unit SVG glyphs sit on the pixel grid and stay sharp while the orbit turns and
after it stops. Nothing in the flat layer is scaled with `transform` (the core no longer grows on
hover; its rim lights up instead). A node passing behind the core fades out (and stops taking clicks)
instead of being cut in half by the sphere's edge.

**Graphics.**
- The core: a turquoise halo that breathes behind it; three energy pulses that ripple outwards, one
  after another; a soft light sweep turning inside the graphite; a glassy highlight that slides opposite
  the pointer (`--px`/`--py`), so the core reads as round.
- Constellation links (`svg.dx-links`, see below): an arc from the core to each service with light
  running along it, and a faint dotted web between neighbouring services.
- Sparks (`.dx-dust`): fifteen tiny twinkling lights on a second, slower orbit turning the other way.
- Entrance: the services pop out of the core one after another.

**Interaction (the inline script after the hero).** One rAF loop sets `--rot` (the orbit angle, in
degrees) on `.dx-core-world`; `.dx-orbit` turns by it and the buttons follow their projected anchors.
- It turns slowly on its own (360° per 56 s) and slows to a fifth while a service is hovered or
  focused.
- **Drag / swipe** anywhere on the core to spin it, with momentum that eases back to the slow turn.
  Only horizontal drags count (`touch-action: pan-y`), so vertical swipes still scroll the page. The
  click that ends a drag is ignored.
- **Click a service:** the orbit turns the shortest way to bring it to the front, a little to the side
  of the nearest point (`FRONT` = 52° on the tilted ring, so it stays clear of the core and its link
  shows); its white ball gets a turquoise rim, a halo, a light running round the rim and a ripple —
  the icon keeps its colour family and stroke weight; its link thickens, glows and flows faster while
  the other links thin out and stop; the core swaps the DATIS mark for that service's icon (48 px at
  `--k` 1, thin stroke; `.dx-core[data-sel]`) and its card opens below (see «Click-to-explain»).
  Clicking it again or «×» releases the orbit.
- **Click the core** (a `<button>`): a shockwave ring, a thump, the card closes and the orbit gets a spin
  boost that decays back.
- The loop runs only while the core is on screen and the tab is visible; off screen the CSS animations
  pause too (`.is-paused`).
- `prefers-reduced-motion`: no auto-turn, no pulses, sparks, sweep or flowing light; a click still selects
  and the service jumps to the front.

### The constellation links

`<svg class="dx-links" data-dx-links>` is the first child of the flat `.dx-core-faces` layer (z-index 0:
under every button and under the core). Its geometry is written by the same rAF loop from the projected
node positions, in screen pixels, so it is as sharp as the buttons:
- per service (`g.dx-link[data-dx-link]`): a quadratic arc from a socket dot on the core's rim to a port
  dot on the ball's edge, all bowed the same way like the arms of a spiral; a turquoise gradient
  (`#dxLinkGrad<k>`, user-space, re-aimed every frame) fading towards the core; a soft wide glow path;
  and two light pulses (a turquoise one and a small white one, `pathLength="100"`, dash-offset animation,
  staggered per service) that run from the core out to the service;
- a link fades with its node's depth, and hides when the node is behind or too close to the core;
- `path.dx-web`: a dotted line between neighbouring services on the ring (0-1-2-3-4-0), skipping a node
  that is hidden behind the core;
- selected (`.dx-link.is-on`): thicker line, brighter glow, pulses about three times as fast, a beating
  port; the other links thin out and their pulses stop.

**Rendering rule.** A translucent layer that crosses the tilted ring's plane is split there by the
browser and shows a seam. So the core's soft glows (`.dx-core-light`, `.dx-sphere-halo`) sit behind the
whole ring (`translateZ(-300px)`, scaled up for the perspective), the selected-state glow is in the halo
rather than on the shell, and the second ring is wide enough that its front arc passes around the core
rather than across it.

### Click-to-explain (the core's nodes)

Each of the five nodes is a `<button data-dx-node>` (`$dxLines` in `landing.php` holds its anchor, short
name, icon, title, one-paragraph explanation and three main services). A click turns the orbit to bring the node to the front and holds it there
(`.dx-core.is-held`), highlights the node (`aria-pressed="true"`, turquoise rim and glow, graphite label) and shows
its card in `#dxCoreInfo` under the core: title, explanation, the three services as
chips and «جزئیات …» linking to its showcase (`#product-*`). Clicking the same node again, «×» or the core closes the
card and the orbit turns again. The decorative 3D layers have `pointer-events: none` so only the nodes
take clicks (plus the core and dragging on the core itself); nodes behind the sphere (faded out,
`.is-hidden`) are not clickable until they come round. The card region is
`aria-live="polite"`.

The «محصولات و خدمات» bento grid (`#products`, «پنج خدمت، یک تیم») that used to sit between the hero and
the showcases was removed; the page goes from the core to `#product-sms`.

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
| `#product-sms` | سامانه پیامکی و بازاریابی | ارسال انبوه و هدفمند، پیامک هوشمند با قالب پویا، زمان‌بندی و ارسال دوره‌ای، منشی هوشمند و وب‌سرویس | Template → personal messages → delivery report mock-up | Panel login, «راهنمای استفاده» |
| `#product-cloud` | خدمات ابری و زیرساختی | سرور مجازی (VPS)، هاست و دامنه، فضای ذخیره‌سازی ابری، پایش و پشتیبان‌گیری | Cloud over blinking racks, globe, storage (`cloud.php`) | `/contact.php` |
| `#product-ai` | هوش مصنوعی و اتوماسیون | تولید محتوا با هوش مصنوعی، اتوماسیون فرآیندهای کسب‌وکار، دستیار و چت‌بات هوشمند، گزارش و تحلیل خودکار | «منشی هوشمند» chat | `/guide.php#guide-ai-secretary`, `/contact.php` |
| `#product-it` | خدمات فناوری اطلاعات | پشتیبانی شبکه، نصب و راه‌اندازی سرور، نگهداری و پشتیبانی نرم‌افزار، مشاوره‌ی امنیت زیرساخت | Network, shield, gears (`it.php`) | `/contact.php` |
| `#product-voip` | تلفن و ارتباطات سازمانی | سانترال تحت شبکه (VoIP)، منشی تلفنی و صف تماس، اتصال شعب و دورکاری، ضبط و گزارش مکالمات | VoIP core linking offices and a mobile (`voip.php`) | `/contact.php` |

Only the SMS panel is sold inside the panel; the other four lines are services ordered through
«تماس با ما», so the page names no prices. The texts are in the section markup of `landing.php`.
Scenes are included through a closure (`$renderProdScene`), so their loop variables cannot leak into
the page; they sit on graphite `.dx-scene` panels and show their fully drawn still frame when off
screen.
