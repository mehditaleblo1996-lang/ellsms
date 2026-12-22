<?php
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/Registration.php';
// A reseller's own host (app/ResellerPanel.php) has no platform marketing site: it opens on the login.
if (reseller_brand_for_host() !== null) redirect('/login');
// The FAQ describes how an account is actually obtained: with registration
// closed an admin creates accounts; otherwise the visitor signs up, verifies the mobile, and an admin
// approves. (The 'auto_after_otp' mode still lands in pending_admin_approval — see
// registration_verify_otp() — so it is described as approval too.)
$registrationOpen = registration_enabled();
$pageTitle = 'پنل هوشمند پیامک';
$landingTypography = true;
$extraStyles = ['/assets/css/home.css', '/assets/css/home-hero.css', '/assets/css/landing-products.css', '/assets/css/landing-ai.css', '/assets/css/landing-polish.css', '/assets/css/landing-cloud.css'];
$metaDescription = 'سامانه پیامکی و بازاریابی، خدمات ابری (VPS، هاست، دامنه و فضای ابری)، هوش مصنوعی و اتوماسیون، خدمات فناوری اطلاعات و تلفن سازمانی VoIP — ارسال مستقیم، دوره‌ای و تدریجی، پیامک هوشمند با قالب پویا، منشی هوشمند با هوش مصنوعی، منشی پیامک خودکار و گزارش لحظه‌ای — همه در یک پنل پیامکی یکپارچه.';
// «مشتریان و همکاران»: one tile per customer (banks, ministries, companies). The logo is public/assets/img/customers/<slug>.(svg|webp|png|jpg);
// until a file is there the tile shows a coloured monogram in the bank's colour instead.
$customers = [
    ['slug' => 'eghtesad-novin', 'name' => 'بانک اقتصاد نوین', 'mono' => 'ا', 'color' => '#5b2a86'],
    ['slug' => 'sarmayeh',       'name' => 'بانک سرمایه',      'mono' => 'س', 'color' => '#1f4e8c'],
    ['slug' => 'karafarin',      'name' => 'بانک کارآفرین',    'mono' => 'ک', 'color' => '#00843d'],
    ['slug' => 'sina',           'name' => 'بانک سینا',        'mono' => 'س', 'color' => '#0067b1'],
    ['slug' => 'melli',          'name' => 'بانک ملی ایران',   'mono' => 'م', 'color' => '#0b3b74'],
    ['slug' => 'parsian',        'name' => 'بانک پارسیان',     'mono' => 'پ', 'color' => '#a6192e'],
    ['slug' => 'gardeshgari',    'name' => 'بانک گردشگری',     'mono' => 'گ', 'color' => '#c8102e'],
    ['slug' => 'education',      'name' => 'وزارت آموزش و پرورش', 'mono' => 'آ', 'color' => '#0f6e5a'],
    ['slug' => 'ict',            'name' => 'وزارت ارتباطات و فناوری اطلاعات', 'mono' => 'ف', 'color' => '#1d5fa8'],
    ['slug' => 'tapsi',          'name' => 'تپسی',             'mono' => 'ت', 'color' => '#f15a24'],
    ['slug' => 'snapp',          'name' => 'اسنپ',             'mono' => 'ا', 'color' => '#00b85c'],
    ['slug' => 'digikala',       'name' => 'دیجی‌کالا',         'mono' => 'د', 'color' => '#ef394e'],
    ['slug' => 'divar',          'name' => 'دیوار',            'mono' => 'د', 'color' => '#a62626'],
    ['slug' => 'jobinja',        'name' => 'جابینجا',          'mono' => 'ج', 'color' => '#1b8f7a'],
];
foreach ($customers as &$c) {
    $c['logo'] = null;
    foreach (['svg', 'webp', 'png', 'jpg'] as $ext) {
        if (is_file(__DIR__ . "/assets/img/customers/{$c['slug']}.{$ext}")) { $c['logo'] = "/assets/img/customers/{$c['slug']}.{$ext}"; break; }
    }
}
unset($c);
require __DIR__ . '/../app/views/public_header.php';
?>
<?php
  // Icons (24×24 line glyphs) shared by the hero and the showcases.
  $dxIcons = [
      'send'   => '<path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4 20-7Z"/>',
      'cloud'  => '<path d="M17.5 19a4.5 4.5 0 1 0-1.4-8.8A6 6 0 1 0 6 16.5"/><path d="M6 19h11.5"/>',
      'spark'  => '<path d="m12 3 1.9 4.6L18.5 9l-4.6 1.9L12 15.5l-1.9-4.6L5.5 9l4.6-1.5L12 3Z"/><path d="M19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9L19 15Z"/>',
      'shield' => '<path d="M12 2 4 5v6c0 5 3.4 8.7 8 11 4.6-2.3 8-6 8-11V5l-8-3Z"/><path d="m9 12 2 2 4-4"/>',
      'phone'  => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2Z"/>',
      'clock'  => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
      'bot'    => '<rect x="4" y="8" width="16" height="12" rx="3"/><path d="M12 4v4M9 13h.01M15 13h.01M9 17h6"/>',
      'server' => '<rect x="3" y="3" width="18" height="7" rx="2"/><rect x="3" y="14" width="18" height="7" rx="2"/><path d="M7 6.5h.01M7 17.5h.01M11 6.5h6M11 17.5h6"/>',
      'globe'  => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.7 3.8 5.7 3.8 9s-1.3 6.3-3.8 9c-2.5-2.7-3.8-5.7-3.8-9S9.5 5.7 12 3Z"/>',
      'db'     => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
      'pulse'  => '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
      'pen'    => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
      'flow'   => '<rect x="3" y="3" width="6" height="6" rx="1.5"/><rect x="15" y="15" width="6" height="6" rx="1.5"/><path d="M6 9v3a3 3 0 0 0 3 3h6"/><path d="m13 13 2 2-2 2"/>',
      'chart'  => '<path d="M3 3v18h18"/><path d="M7 15l4-5 3 3 5-7"/>',
      'net'    => '<rect x="9" y="2" width="6" height="5" rx="1"/><rect x="2" y="17" width="6" height="5" rx="1"/><rect x="16" y="17" width="6" height="5" rx="1"/><path d="M12 7v5M5 17v-2a3 3 0 0 1 3-3h8a3 3 0 0 1 3 3v2"/>',
      'wrench' => '<path d="M9.3 6.3a4 4 0 0 1-5 5L3 13l8 8 3-3-8-8 1.3-1.3a4 4 0 0 0 5-5L11 2 9.3 6.3Z"/>',
      'menu'   => '<path d="M8 6h13M8 12h13M8 18h13"/><path d="M3 6h.01M3 12h.01M3 18h.01"/>',
      'branch' => '<path d="M3 21h18M5 21V8l7-5 7 5v13"/><path d="M9 21v-6h6v6"/>',
      'rec'    => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3.5" fill="currentColor"/>',
      'mic'    => '<rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3M8.5 21h7"/>',
      'chat'   => '<path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 9 9 0 0 1-3.9-.9L3 20l1.1-4.6A8 8 0 0 1 3 11.5 8.4 8.4 0 0 1 12 3a8.4 8.4 0 0 1 9 8.5Z"/>',
      'arrow'  => '<path d="M19 12H5"/><path d="m11 18-6-6 6-6"/>',
  ];
  $dxIcon = static fn (string $k, string $cls = ''): string => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"' . ($cls !== '' ? ' class="' . $cls . '"' : '') . '>' . $dxIcons[$k] . '</svg>';
  // Scenes are rendered in their own scope so their loop variables cannot leak into this page.
  $renderProdScene = static function (string $file): void { require $file; };
  // A three-slide scene carousel (docs/landing.md#it-and-telephony-carousels): slides
  // landing_product_scenes/<base>-1..3.php, a caption and dots. Each slide's story replays from the
  // start whenever it comes on; it advances when the active dot's progress line ends (7 s), pauses on
  // hover/focus and while off screen, and can be swiped. Script: the carousel block further down.
  $renderProdCarousel = static function (string $base, string $label, array $titles) use ($renderProdScene): void { ?>
      <div class="dx-scene is-short is-car" data-lp-prod-scene data-pc-car role="group" aria-roledescription="carousel" aria-label="<?= e($label) ?>">
        <div class="pc-slides">
          <?php foreach ($titles as $i => $t): ?>
          <div class="pc-slide<?= $i === 0 ? ' is-active' : '' ?>" data-pc-slide role="group" aria-roledescription="slide" aria-label="<?= e(to_persian_digits((string) ($i + 1)) . ' از ' . to_persian_digits((string) count($titles)) . ': ' . $t) ?>"<?= $i === 0 ? '' : ' aria-hidden="true"' ?>>
            <?php $renderProdScene(__DIR__ . '/../app/views/landing_product_scenes/' . $base . '-' . ($i + 1) . '.php'); ?>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="pc-bar">
          <p class="pc-title" aria-live="off"><span data-pc-title><?= e($titles[0]) ?></span></p>
          <div class="pc-dots">
            <button type="button" class="pc-toggle" data-pc-toggle aria-pressed="false" aria-label="توقف نمایش خودکار"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path class="pc-pause-icon" d="M7 5v10M13 5v10"/><path class="pc-play-icon" d="m7 4 8 6-8 6z"/></svg></button>
            <?php foreach ($titles as $i => $t): ?>
            <button type="button" class="pc-dot<?= $i === 0 ? ' is-active' : '' ?>" data-pc-dot="<?= $i ?>" data-title="<?= e($t) ?>" aria-label="<?= e('اسلاید ' . to_persian_digits((string) ($i + 1)) . ': ' . $t) ?>"<?= $i === 0 ? ' aria-current="true"' : '' ?>><i></i></button>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
  <?php };
?>
  <!-- Hero (docs/landing.md#hero-the-ecosystem-scene): the DATIS ecosystem — five service buildings wired to
       the DATIS plinth. The picture is one image; the cables' travelling light, the logo that switches
       on and off and the five labels are drawn over it, in the picture's own 1487×770 coordinates. -->
<?php
  // One entry per product line, in the order of $productsMenu (public_header.php):
  // cable from the building to the plinth, its node dots, and the label's box (left, top, width).
  $hxScene = [
      'sms'   => ['M386 532.7C391.1 531.1 407.6 525.3 416.6 523.2C425.5 521 432 521.2 439.7 519.9C447.5 518.5 455.9 517.4 463.2 514.9C470.4 512.4 477.4 509.2 483 504.9C488.6 500.7 494.4 491.9 496.7 489.3', [[416.6, 523.5], [496.7, 489.3]], [127, 378, 213]],
      'cloud' => ['M535.7 267C536.3 268.4 536.6 272 539.5 275.2C542.4 278.3 549.3 282.1 553 285.7C556.7 289.3 560.2 293.1 561.9 296.9C563.6 300.7 562.8 302 563 308.7L563.6 364', [[539.7, 275.6]], [388, 29, 179]],
      'ai'    => ['M729 353C726.3 353.7 718.6 355.4 712.7 357C706.8 358.6 699.6 360.4 693.6 362.7C687.7 365 680.8 367.1 677.1 370.8C673.3 374.5 673 380.6 671 385C669 389.3 668.5 393.6 665 397C661.5 400.4 655.7 402.3 649.9 405.1C644.1 407.9 633.3 412.2 630 413.7', [[712.7, 357]], [736, 109, 202]],
      'it'    => ['M341 332C343.6 331.7 351.6 329.9 356.7 330.3C361.8 330.8 365.6 332.9 371.7 334.7C377.7 336.5 386.4 338.7 393.1 341C399.7 343.4 406.7 345.4 411.5 348.9C416.4 352.3 419.9 356.8 422.1 361.8C424.4 366.8 423.7 373.6 425 378.7C426.3 383.7 426.9 388.1 430 392C433.1 395.9 437.5 398.7 443.3 402C449.2 405.3 461.4 410.3 465 412', [[371.7, 334.7]], [97, 97, 196]],
      'voip'  => ['M716.7 531.3C713.2 530.9 705.9 530.1 696 528.7C686.1 527.3 667.3 525.2 657 522.9C646.7 520.7 640.9 518.5 634.3 515.2C627.6 512 621.6 507.6 617 503.3C612.4 499 608.4 491.7 606.7 489.3', [[696, 528.7], [606.7, 489.3]], [868, 396, 204]],
  ];
  $hxRim = 'M447.3 466C451.7 468.2 465.2 475.2 473.4 479.1C481.7 483 488.3 486 496.7 489.3C505.1 492.6 515.5 496.3 523.8 498.9C532.1 501.5 539.1 504.3 546.7 504.8C554.3 505.4 561.4 504.2 569.7 502.2C577.9 500.2 590.2 495.2 596.4 493C602.5 490.8 601 491.5 606.6 489.1C612.2 486.7 623.3 482.1 630 478.7C636.7 475.3 644.2 470.3 647 468.7';
  $hxPct = static fn (float $v, int $of): string => round($v / $of * 100, 3) . '%';
?>
  <section class="hx-hero" aria-labelledby="hxTitle" data-hx-live>
    <div class="hx-frame">
      <div class="hx-copy">
        <h1 id="hxTitle"><span>یک اکوسیستم، برای</span> <span><em>همه نیازهای<svg viewBox="0 0 250 16" preserveAspectRatio="none" aria-hidden="true" focusable="false"><path d="M3 13C70 4 160 2 247 6"/></svg></em> فناوری شما</span></h1>
        <p>ارتباطات، زیرساخت و هوشمندسازی؛ در یک مسیر.</p>
        <div class="hx-actions">
          <a href="/contact.php" class="btn hx-btn hx-btn-main">مشاوره با کارشناسان <?= $dxIcon('arrow') ?></a>
          <a href="<?= e($primaryHref) ?>" class="btn hx-btn hx-btn-line"><?= e($primaryLabel) ?></a>
        </div>
      </div>
      <div class="hx-view">
        <div class="hx-scene">
          <img class="hx-scene-img" src="<?= e(asset_url('/assets/img/home/ecosystem-scene.webp')) ?>" width="1487" height="770" alt="پنج ساختمان خدمات داتیس که با کابل‌های نوری به سکوی مرکزی داتیس وصل شده‌اند" fetchpriority="high">
          <svg class="hx-wires" viewBox="0 0 1487 770" aria-hidden="true" focusable="false">
            <?php require __DIR__ . '/../app/views/landing_ecosystem_live.php'; ?>
            <g class="hx-wire is-rim"><path class="hx-wire-base" d="<?= $hxRim ?>"/><path class="hx-wire-halo" d="<?= $hxRim ?>" pathLength="100"/><path class="hx-wire-flow" d="<?= $hxRim ?>" pathLength="100"/></g>
            <?php foreach ($hxScene as $k => [$d, $dots]): ?>
            <g class="hx-wire is-<?= $k ?>">
              <path class="hx-wire-base" d="<?= $d ?>"/><path class="hx-wire-halo" d="<?= $d ?>" pathLength="100"/><path class="hx-wire-flow" d="<?= $d ?>" pathLength="100"/>
              <?php foreach ($dots as [$cx, $cy]): ?><circle class="hx-dot-ring" cx="<?= $cx ?>" cy="<?= $cy ?>" r="7"/><circle class="hx-dot" cx="<?= $cx ?>" cy="<?= $cy ?>" r="6"/><?php endforeach; ?>
            </g>
            <?php endforeach; ?>
          </svg>
          <span class="hx-mark" aria-hidden="true">
            <span class="hx-mark-pool"></span>
            <img class="hx-mark-off" src="<?= e(asset_url('/assets/img/brand/mark-teal.svg')) ?>" alt="" width="96" height="61">
            <img class="hx-mark-on" src="<?= e(asset_url('/assets/img/brand/mark-teal.svg')) ?>" alt="" width="96" height="61">
          </span>
          <?php foreach ($productsMenu as $k => [$href, $title, , $icon]): [, , [$x, $y, $w]] = $hxScene[$k]; ?>
          <a class="hx-label is-<?= $k ?>" href="<?= e(strstr($href, '#')) ?>" style="left:<?= $hxPct($x, 1487) ?>;top:<?= $hxPct($y, 770) ?>;width:<?= $hxPct($w, 1487) ?>"><?= e($title) ?><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><?= $icon ?></svg></a>
          <span class="hx-mobile-pin" aria-hidden="true" style="left:<?= $hxPct($x, 1487) ?>;top:<?= $hxPct($y, 770) ?>;width:<?= $hxPct($w, 1487) ?>"><svg viewBox="0 0 24 24" focusable="false"><?= $icon ?></svg></span>
          <?php endforeach; ?>
        </div>
      </div>
      <nav class="hx-mobile-products" aria-label="خدمات داتیس">
        <?php foreach ($productsMenu as [$href, $title, , $icon]): ?>
          <a href="<?= e(strstr($href, '#')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><?= $icon ?></svg><?= e($title) ?></a>
        <?php endforeach; ?>
      </nav>
    </div>
  </section>

  <!-- «هر مشتری، پیام خودش»: the graphite band that opens the SMS line; the phone rises over the scene. -->
  <section id="product-sms" class="hx-band" aria-labelledby="hxBandTitle" data-hx-live>
    <div class="hx-band-inner">
      <svg class="hx-streaks" viewBox="0 0 1487 252" aria-hidden="true" focusable="false">
        <defs>
          <linearGradient id="hxStreakA" x1="0" x2="1"><stop offset="0" stop-color="#19d3d6" stop-opacity="0"/><stop offset=".7" stop-color="#19d3d6"/></linearGradient>
          <linearGradient id="hxStreakB" x1="0" x2="1"><stop offset=".2" stop-color="#19d3d6"/><stop offset="1" stop-color="#19d3d6" stop-opacity="0"/></linearGradient>
        </defs>
        <?php foreach (['A' => 'M36 224C130 166 230 112 372 98', 'B' => 'M600 186C690 200 765 172 842 124'] as $g => $d): ?>
        <path class="hx-streak-glow" d="<?= $d ?>" stroke="url(#hxStreak<?= $g ?>)"/><path class="hx-streak" d="<?= $d ?>" stroke="url(#hxStreak<?= $g ?>)"/><path class="hx-streak-run is-<?= strtolower($g) ?>" d="<?= $d ?>" pathLength="100"/>
        <?php endforeach; ?>
      </svg>
      <div class="hx-band-copy lp-reveal">
        <h2 id="hxBandTitle">هر مشتری، <em>پیام خودش</em></h2>
        <p>ارسال پیامک‌های هوشمند و شخصی‌سازی‌شده، با محتوای متناسب برای هر مشتری.</p>
      </div>
      <div class="hx-phone" aria-hidden="true">
        <img src="<?= e(asset_url('/assets/img/home/sms-phone.webp')) ?>" alt="" width="488" height="316">
        <div class="hx-phone-name"><i><svg viewBox="0 0 24 24"><rect x="3.5" y="6" width="17" height="12.5" rx="1.5"/><path d="m4 7 8 6.5L20 7"/></svg></i>داتیس</div>
        <div class="hx-phone-screen">
          <div class="hx-bubble">
            <p>مشتری عزیز،<br>پیشنهاد ویژه شما آماده است؛<br>برای مشاهده و استفاده،<br>روی لینک زیر کلیک کنید.</p>
            <span class="hx-bubble-link">مشاهده پیشنهاد<svg viewBox="0 0 24 24"><path d="M10 13.5a4.5 4.5 0 0 0 6.6.4l2.6-2.6a4.5 4.5 0 0 0-6.4-6.4l-1.4 1.4"/><path d="M14 10.5a4.5 4.5 0 0 0-6.6-.4l-2.6 2.6a4.5 4.5 0 0 0 6.4 6.4l1.4-1.4"/></svg></span>
            <small>۱۰:۲۴</small>
          </div>
        </div>
        <svg class="hx-phone-tie" viewBox="0 0 488 316"><path d="M326 164C356 154 338 124 386 112"/></svg>
        <span class="hx-phone-chip">نمونه<svg viewBox="0 0 24 24"><rect x="2.5" y="5" width="19" height="14.5" rx="2"/><path d="m3 6.5 9 7 9-7"/></svg></span>
      </div>
    </div>
  </section>

  <div class="lp-scroll-progress" aria-hidden="true"><div class="lp-scroll-progress-bar" id="lpScrollBar"></div></div>

  <!-- Showcase 1 — the SMS platform: what it does, its channels, and a mock-up of a real flow
       (one template → a personal message per row, then the delivery report). -->
  <section class="dx-section dx-show dx-show-sms" aria-labelledby="product-sms-t">
    <div class="dx-show-grid">
      <div class="dx-show-copy lp-reveal">
        <p class="dx-kicker">سامانه پیامکی و بازاریابی</p>
        <h2 id="product-sms-t">از ارسال انبوه <span class="dx-accent">تا گزارش هر پیام</span>، همان لحظه</h2>
        <p class="dx-lead">پنل پیامک تحت وب برای ارسال انبوه، شخصی‌سازی‌شده و خودکار؛ از یک پیام تبلیغاتی ساده تا کمپین‌های هدفمند با قالب پویا، زمان‌بندی با تقویم شمسی، منشی هوشمند با هوش مصنوعی و گزارش لحظه‌ای تحویل هر پیام.</p>
        <ul class="dx-feats">
          <li><span class="dx-ico"><?= $dxIcon('send') ?></span><div><strong>ارسال انبوه و هدفمند</strong><span>ارسال به فایل مخاطبین، گروه‌ها، ارسال منطقه‌ای و نظیربه‌نظیر با خط اختصاصی.</span></div></li>
          <li><span class="dx-ico"><?= $dxIcon('spark') ?></span><div><strong>پیامک هوشمند با قالب پویا</strong><span>یک قالب بنویسید و برای هر ردیف فایل، پیامی با نام و مبلغ و کد خودش بفرستید.</span></div></li>
          <li><span class="dx-ico"><?= $dxIcon('clock') ?></span><div><strong>زمان‌بندی و ارسال دوره‌ای</strong><span>کمپین‌های تولد، یادآوری قسط و پیام‌های تکرارشونده با تقویم شمسی.</span></div></li>
          <li><span class="dx-ico"><?= $dxIcon('bot') ?></span><div><strong>منشی هوشمند و وب‌سرویس</strong><span>پاسخ خودکار با هوش مصنوعی، API و SDK برای اتصال سایت و نرم‌افزار شما.</span></div></li>
        </ul>
        <div class="dx-channels">
          <p>کانال‌های ارسال از همان پنل</p>
          <ul>
            <li><?= $dxIcon('chat') ?><div><b>پیامک</b><span>فوری یا زمان‌بندی‌شده، با پیگیری تحویل هر پیام</span></div></li>
            <li><?= $dxIcon('mic') ?><div><b>پیام صوتی</b><span>تماس خودکار روی تلفن ثابت و همراه، بدون نیاز به اینترنت</span></div></li>
            <li><?= $dxIcon('send') ?><div><b>پیام در بله</b><span>ارزان‌تر از پیامک؛ برای هر کس که در بله نبود، پیامک جایگزین</span></div></li>
          </ul>
        </div>
        <div class="dx-actions">
          <a href="<?= e($primaryHref) ?>" class="btn btn-primary"><?= e($primaryLabel) ?></a>
          <a href="/guide.php" class="btn btn-ghost">راهنمای استفاده</a>
        </div>
      </div>
      <div class="dx-show-visual lp-reveal" style="--i:1" data-dx-live aria-hidden="true">
        <div class="dx-ui dx-ui-template">
          <div class="dx-ui-head"><span class="dx-ui-dots"><i></i><i></i><i></i></span><b>پیامک هوشمند</b></div>
          <div class="dx-ui-body">
            <span class="dx-ui-label">قالب پیام</span>
            <p class="dx-ui-template-text">سلام <b>{نام}</b>، سفارش <b>{کد}</b> شما ارسال شد.</p>
            <div class="dx-ui-rows">
              <span><b>سارا</b>۴۸۲۱</span><span><b>علی</b>۴۸۲۲</span><span><b>مریم</b>۴۸۲۳</span>
            </div>
            <div class="dx-ui-out">
              <p style="--i:0">سلام <b>سارا</b>، سفارش <b>۴۸۲۱</b> شما ارسال شد.</p>
              <p style="--i:1">سلام <b>علی</b>، سفارش <b>۴۸۲۲</b> شما ارسال شد.</p>
              <p style="--i:2">سلام <b>مریم</b>، سفارش <b>۴۸۲۳</b> شما ارسال شد.</p>
            </div>
          </div>
        </div>
        <div class="dx-ui dx-ui-report">
          <div class="dx-ui-report-head"><span>نمونه — ارسال امروز</span><b>۱۲٬۴۸۰</b></div>
          <div class="dx-ui-bars"><i style="--h:45%"></i><i style="--h:70%"></i><i style="--h:52%"></i><i style="--h:88%"></i><i style="--h:64%"></i><i style="--h:96%"></i><i style="--h:78%"></i></div>
          <div class="dx-ui-row"><span class="ltr">0912•••4471</span><em class="is-ok">تحویل شد</em></div>
          <div class="dx-ui-row"><span class="ltr">0935•••1187</span><em class="is-ok">تحویل شد</em></div>
          <div class="dx-ui-row"><span class="ltr">0919•••0032</span><em class="is-wait">در حال ارسال</em></div>
        </div>
        <div class="dx-float dx-float-ok"><span><svg viewBox="0 0 24 24"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg></span><div><b>گزارش تحویل</b>هر پیام، همان لحظه</div></div>
        <div class="dx-float dx-float-time"><span><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span><div><b>زمان‌بندی</b>با تقویم شمسی</div></div>
      </div>
    </div>
  </section>

  <!-- Showcase 2 — cloud: the animated rack scene on a graphite panel, text on the other side. -->
  <section id="product-cloud" class="dx-section dx-show dx-show-cloud" aria-labelledby="product-cloud-t">
    <div class="dx-show-grid is-flip">
      <div class="dx-show-visual lp-reveal">
        <?php $renderProdScene(__DIR__ . '/../app/views/landing_product_scenes/cloud.php'); ?>
      </div>
      <div class="dx-show-copy lp-reveal" style="--i:1">
        <p class="dx-kicker">خدمات ابری و زیرساختی</p>
        <h2 id="product-cloud-t">زیرساختی پایدار، <span class="dx-accent">هر وقت بزرگ‌تر شدید</span></h2>
        <p class="dx-lead">زیرساخت پایدار و مقیاس‌پذیر برای میزبانی سایت، اپلیکیشن و داده‌های کسب‌وکار شما؛ از یک هاست ساده برای وب‌سایت شرکتی تا سرور مجازی قدرتمند و فضای ذخیره‌سازی ابری امن، با منابع قابل ارتقا و پشتیبانی فنی کارشناسان داتیس رایان.</p>
        <ul class="dx-feats is-grid">
          <li><span class="dx-ico"><?= $dxIcon('server') ?></span><div><strong>سرور مجازی (VPS)</strong><span>منابع اختصاصی پردازنده، حافظه و دیسک SSD، دسترسی کامل root و انتخاب سیستم‌عامل.</span></div></li>
          <li><span class="dx-ico"><?= $dxIcon('globe') ?></span><div><strong>هاست و دامنه</strong><span>هاست لینوکسی و وردپرسی با کنترل‌پنل، گواهی SSL و ثبت و مدیریت دامنه‌ی ملی و بین‌المللی.</span></div></li>
          <li><span class="dx-ico"><?= $dxIcon('db') ?></span><div><strong>فضای ذخیره‌سازی ابری</strong><span>نگهداری امن فایل‌ها و نسخه‌های پشتیبان با امکان افزایش ظرفیت هر زمان که لازم شد.</span></div></li>
          <li><span class="dx-ico"><?= $dxIcon('pulse') ?></span><div><strong>پایش و پشتیبان‌گیری</strong><span>نظارت بر سلامت سرویس‌ها و پشتیبان‌گیری منظم برای آسودگی خاطر شما.</span></div></li>
        </ul>
        <div class="dx-actions">
          <a href="/contact.php" class="btn btn-primary">درخواست مشاوره و قیمت</a>
          <a href="/contact.php" class="btn btn-ghost">تماس با کارشناسان</a>
        </div>
      </div>
    </div>
  </section>

  <!-- Showcase 3 — AI, on a soft turquoise-tinted light band: «منشی هوشمند» answering a customer
       (styles: landing-ai.css; animates while on screen via [data-dx-live]). -->
  <section id="product-ai" class="dx-section dx-show dx-show-ai" aria-labelledby="product-ai-t">
    <div class="dx-show-grid">
      <div class="dx-show-copy lp-reveal">
        <p class="dx-kicker">هوش مصنوعی و اتوماسیون</p>
        <h2 id="product-ai-t">کارهای تکراری را <span class="dx-accent">به هوش مصنوعی</span> بسپارید</h2>
        <p class="dx-lead">محتوای تبلیغاتی و پیام‌های کمپین را در چند ثانیه به فارسی روان بسازید و فرآیندهای کسب‌وکار — از ثبت سفارش تا پیگیری مشتری — را خودکار کنید. منشی هوشمند به پیامک‌هایی که به خط شما می‌رسد، از روی اطلاعات کسب‌وکار و جدول‌های خودتان، شبانه‌روزی جواب می‌دهد.</p>
        <ul class="dx-feats is-grid">
          <li><span class="dx-ico"><?= $dxIcon('pen') ?></span><div><strong>تولید محتوا با هوش مصنوعی</strong><span>متن تبلیغاتی، پیامک کمپین، پست شبکه‌های اجتماعی و توضیح محصول، متناسب با لحن برند شما.</span></div></li>
          <li><span class="dx-ico"><?= $dxIcon('flow') ?></span><div><strong>اتوماسیون فرآیندهای کسب‌وکار</strong><span>گردش‌کارهای خودکار بین فرم، فروشگاه، CRM و پیامک؛ بدون کار دستی و خطای انسانی.</span></div></li>
          <li><span class="dx-ico"><?= $dxIcon('bot') ?></span><div><strong>دستیار و چت‌بات هوشمند</strong><span>پاسخ‌گویی شبانه‌روزی به مشتریان از روی اطلاعات و جدول‌های کسب‌وکار شما.</span></div></li>
          <li><span class="dx-ico"><?= $dxIcon('chart') ?></span><div><strong>گزارش و تحلیل خودکار</strong><span>خلاصه‌ی روزانه‌ی فروش، پیام‌ها و عملکرد، بدون ساختن دستی گزارش.</span></div></li>
        </ul>
        <div class="dx-actions">
          <a href="/guide.php#guide-ai-secretary" class="btn btn-primary">آشنایی با منشی هوشمند</a>
          <a href="/contact.php" class="btn btn-ghost">درخواست مشاوره</a>
        </div>
      </div>
      <div class="dx-show-visual lp-reveal" style="--i:1" data-dx-live aria-hidden="true">
        <div class="lp-banner-ai">
          <div class="lp-ai-chat">
            <div class="lp-ai-chat-head">
              <span class="lp-ai-orb"><i></i><i></i><svg viewBox="0 0 24 24"><path d="m12 3 1.9 4.6L18.5 9l-4.6 1.9L12 15.5l-1.9-4.6L5.5 9l4.6-1.5L12 3Z"/><path d="M19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9L19 15Z"/></svg></span>
              <div><b>منشی هوشمند</b><span>پاسخ خودکار روی خط شما</span></div>
              <em class="lp-ai-live">آنلاین</em>
            </div>
            <div class="lp-ai-chat-body">
              <p class="lp-ai-msg is-in lp-ai-pop" style="--t:.3s">سلام، کیف چرمی قهوه‌ای موجوده؟ قیمتش چنده؟<small>۲۳:۴۸</small></p>
              <p class="lp-ai-typing" style="--t:1.1s"><i></i><i></i><i></i></p>
              <p class="lp-ai-msg is-out lp-ai-pop" style="--t:2.7s">سلام! بله موجود است. قیمت <b>۱٬۸۵۰٬۰۰۰ تومان</b>. برای سفارش، کد <b>۲۱۴</b> را بفرستید.<small>۲۳:۴۸ · منشی هوشمند</small></p>
            </div>
          </div>
          <div class="lp-ai-chip is-a lp-ai-pop" style="--t:3.4s"><svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 4v16"/></svg>از جدول «محصولات»</div>
          <div class="lp-ai-chip is-b lp-ai-pop" style="--t:3.8s"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>شبانه‌روزی</div>
        </div>
      </div>
    </div>
  </section>

  <!-- IT services and enterprise telephony: two companion panels, each with its scene. -->
  <section class="dx-section dx-duo" aria-label="خدمات فناوری اطلاعات و تلفن سازمانی">
    <article id="product-it" class="dx-panel dx-spot lp-reveal" aria-labelledby="product-it-t">
      <?php $renderProdCarousel('it', 'نمایش خدمات فناوری اطلاعات', ['پشتیبانی و پایش شبکه', 'سرور و مجازی‌سازی', 'امنیت و نگهداری']); ?>
      <p class="dx-kicker">خدمات فناوری اطلاعات</p>
      <h2 id="product-it-t">یک تیم فنی کامل، بدون هزینه‌ی استخدام</h2>
      <p class="dx-lead">کارشناسان داتیس رایان شبکه، سرورها و نرم‌افزارهای سازمان شما را راه‌اندازی می‌کنند، سالم نگه می‌دارند و در برابر تهدیدها ایمن می‌کنند؛ تا شما فقط روی کسب‌وکارتان تمرکز کنید.</p>
      <ul class="dx-mini">
        <li><?= $dxIcon('net') ?><span><b>پشتیبانی شبکه</b>طراحی، راه‌اندازی و عیب‌یابی شبکه‌ی سیمی و بی‌سیم دفتر و شعب، حضوری و از راه دور.</span></li>
        <li><?= $dxIcon('server') ?><span><b>نصب و راه‌اندازی سرور</b>نصب و پیکربندی سرورهای ویندوز و لینوکس، مجازی‌سازی و سرویس‌های سازمانی.</span></li>
        <li><?= $dxIcon('wrench') ?><span><b>نگهداری و پشتیبانی نرم‌افزار</b>به‌روزرسانی، رفع اشکال و پشتیبانی مستمر نرم‌افزارها و سامانه‌های سازمان.</span></li>
        <li><?= $dxIcon('shield') ?><span><b>مشاوره‌ی امنیت زیرساخت</b>ارزیابی آسیب‌پذیری، سخت‌سازی سرورها، فایروال و سیاست‌های دسترسی امن.</span></li>
      </ul>
      <a href="/contact.php" class="btn btn-primary">درخواست مشاوره و قیمت</a>
    </article>
    <article id="product-voip" class="dx-panel dx-spot lp-reveal" style="--i:1" aria-labelledby="product-voip-t">
      <?php $renderProdCarousel('voip', 'نمایش خدمات تلفن سازمانی', ['سانترال تحت شبکه', 'منشی گویا و صف تماس', 'شعب، دورکاری و ضبط مکالمات']); ?>
      <p class="dx-kicker">تلفن و ارتباطات سازمانی</p>
      <h2 id="product-voip-t">هیچ تماس مشتری بی‌پاسخ نماند</h2>
      <p class="dx-lead">سیستم تلفن سازمانی مبتنی بر VoIP؛ تماس‌های داخلی و شعب روی بستر اینترنت، منشی تلفنی گویا و صف تماس. داخلی‌ها روی گوشی رومیزی، موبایل یا کامپیوتر، هر جا که تیم شما باشد.</p>
      <ul class="dx-mini">
        <li><?= $dxIcon('phone') ?><span><b>سانترال تحت شبکه (VoIP)</b>راه‌اندازی مرکز تلفن IP، تعریف داخلی‌ها و اتصال به خطوط شهری و سیپ‌ترانک.</span></li>
        <li><?= $dxIcon('menu') ?><span><b>منشی تلفنی و صف تماس</b>پیام خوشامد، منوی گویا («برای فروش ۱ را بگیرید») و توزیع هوشمند تماس‌ها بین کارشناسان.</span></li>
        <li><?= $dxIcon('branch') ?><span><b>اتصال شعب و دورکاری</b>تماس رایگان بین دفاتر و داخلی روی موبایل برای همکارانی که بیرون از دفترند.</span></li>
        <li><?= $dxIcon('rec') ?><span><b>ضبط و گزارش مکالمات</b>ضبط تماس‌ها، گزارش تماس‌های ازدست‌رفته و عملکرد هر داخلی برای کنترل کیفیت.</span></li>
      </ul>
      <a href="/contact.php" class="btn btn-primary">درخواست مشاوره و قیمت</a>
    </article>
    <?php require __DIR__ . '/../app/views/landing_product_scenes/photo-credits.php'; ?>
  </section>
<script>
(function () {
  // Showcase visuals and product scenes animate only while on screen; with no IntersectionObserver
  // they simply run.
  var els = document.querySelectorAll('[data-lp-prod-scene], [data-dx-live]');
  if (!('IntersectionObserver' in window)) { els.forEach(function (s) { s.classList.add('is-live'); }); return; }
  var io = new IntersectionObserver(function (entries) {
    entries.forEach(function (en) {
      // Scenes loop, so they stop off-screen; one-shot mock-ups keep their finished state.
      if (en.target.hasAttribute('data-dx-live')) { if (en.isIntersecting) en.target.classList.add('is-live'); }
      else en.target.classList.toggle('is-live', en.isIntersecting);
    });
  }, { threshold: 0.25 });
  els.forEach(function (s) { io.observe(s); });
  // The hero and the SMS band pause their light (cables, logo, streaks) while they are off screen.
  var hx = new IntersectionObserver(function (entries) {
    entries.forEach(function (en) { en.target.classList.toggle('is-paused', !en.isIntersecting); });
  });
  document.querySelectorAll('[data-hx-live]').forEach(function (s) { hx.observe(s); });
  // Spotlight: cards marked .dx-spot light up under the pointer (--mx/--my, read by home.css).
  if (window.matchMedia && matchMedia('(hover: hover)').matches) {
    document.querySelectorAll('.dx-spot, .dx-feats li, .dx-ui, .dx-scene').forEach(function (el) {
      el.addEventListener('pointermove', function (ev) {
        var r = el.getBoundingClientRect();
        el.style.setProperty('--mx', (ev.clientX - r.left).toFixed(0) + 'px');
        el.style.setProperty('--my', (ev.clientY - r.top).toFixed(0) + 'px');
      }, { passive: true });
    });
  }
})();
(function () {
  // Scene carousels (IT / telephony panels): the active dot's progress line runs 7 s (CSS) and its
  // animationend moves to the next slide, so hover/focus (CSS pause) and off-screen (.is-live off)
  // pause it for free. Dots jump, horizontal swipes step; reduced motion = no autoplay.
  document.querySelectorAll('[data-pc-car]').forEach(function (car) {
    var slides = car.querySelectorAll('[data-pc-slide]'), dots = car.querySelectorAll('[data-pc-dot]');
    var title = car.querySelector('[data-pc-title]'), cur = 0;
    var toggle = car.querySelector('[data-pc-toggle]'), manuallyPaused = false, hovering = false, focused = false;
    var motion = matchMedia('(prefers-reduced-motion: reduce)');
    function syncPause() {
      car.classList.toggle('is-hold', hovering || focused || document.hidden || manuallyPaused || motion.matches);
      car.classList.toggle('is-user-paused', manuallyPaused || motion.matches);
      toggle.setAttribute('aria-pressed', String(manuallyPaused || motion.matches));
      toggle.setAttribute('aria-label', manuallyPaused || motion.matches ? 'ادامه نمایش خودکار' : 'توقف نمایش خودکار');
      // Keep browsing controls available whenever motion is disabled.
      toggle.disabled = motion.matches;
      toggle.title = motion.matches ? 'حرکت در تنظیمات دستگاه غیرفعال است' : '';
    }
    function go(k, user) {
      cur = (k + slides.length) % slides.length;
      slides.forEach(function (s, i) {
        var on = i === cur;
        s.classList.toggle('is-active', on);
        if (on) s.removeAttribute('aria-hidden'); else s.setAttribute('aria-hidden', 'true');
      });
      dots.forEach(function (d, i) {
        var on = i === cur;
        d.classList.toggle('is-active', on);
        if (on) d.setAttribute('aria-current', 'true'); else d.removeAttribute('aria-current');
      });
      title.parentElement.setAttribute('aria-live', user ? 'polite' : 'off');
      title.textContent = dots[cur].getAttribute('data-title');
    }
    dots.forEach(function (d, i) {
      d.addEventListener('click', function () { go(i, true); });
      d.querySelector('i').addEventListener('animationend', function (ev) {
        if (ev.animationName === 'pc-clock' && i === cur && !car.classList.contains('is-hold') && car.classList.contains('is-live')) go(cur + 1, false);
      });
    });
    toggle.addEventListener('click', function () { manuallyPaused = !manuallyPaused; syncPause(); });
    car.addEventListener('mouseenter', function () { hovering = true; syncPause(); });
    car.addEventListener('mouseleave', function () { hovering = false; syncPause(); });
    car.addEventListener('focusin', function () { focused = true; syncPause(); });
    car.addEventListener('focusout', function (ev) { if (!car.contains(ev.relatedTarget)) { focused = false; syncPause(); } });
    car.addEventListener('keydown', function (ev) {
      if (!ev.target.matches('[data-pc-dot]') || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(ev.key)) return;
      ev.preventDefault();
      go(ev.key === 'Home' ? 0 : ev.key === 'End' ? slides.length - 1 : cur + (ev.key === 'ArrowLeft' ? 1 : -1), true);
      dots[cur].focus();
    });
    document.addEventListener('visibilitychange', syncPause);
    if (motion.addEventListener) motion.addEventListener('change', syncPause); else motion.addListener(syncPause);
    syncPause();
    var sx = null, sy = 0;
    car.addEventListener('touchstart', function (e) { sx = e.touches[0].clientX; sy = e.touches[0].clientY; }, { passive: true });
    car.addEventListener('touchend', function (e) {
      if (sx === null) return;
      var dx = e.changedTouches[0].clientX - sx, dy = e.changedTouches[0].clientY - sy; sx = null;
      if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) go(cur + (dx > 0 ? 1 : -1), true);  // RTL: swipe right = next
    });
  });
})();
</script>

  <section id="customers" class="dx-section lp-customers lp-reveal" aria-labelledby="dxCustomersTitle">
    <div class="dx-head">
      <p class="dx-kicker">اعتماد سازمان‌ها</p>
      <h2 id="dxCustomersTitle">مشتریان و همکاران</h2>
    </div>
    <?php
    // One rail of monochrome logos (coloured on hover/focus). It holds the list twice so translating
    // it by -50% loops seamlessly; only the first copy is exposed to screen readers.
    $customerRails = [$customers];
    $renderCustomer = static function (array $c): void { ?>
          <li class="lp-bank">
            <span class="lp-bank-logo">
              <?php if ($c['logo'] !== null): ?>
              <img src="<?= e($c['logo']) ?>" alt="لوگوی <?= e($c['name']) ?>" loading="lazy" decoding="async" width="120" height="120">
              <?php else: ?>
              <span class="lp-bank-mono" style="--bank:<?= e($c['color']) ?>" aria-hidden="true"><?= e($c['mono']) ?></span>
              <?php endif; ?>
            </span>
            <span class="lp-bank-name"><?= e($c['name']) ?></span>
          </li>
    <?php };
    ?>
    <!-- Monochrome logos: every pixel becomes charcoal (#25292d), its darkness becomes opacity (1.3 × (1 − luminance)),
         so a logo's white square vanishes and the mark stays. Used by .lp-bank-logo img in style.css. -->
    <svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
      <filter id="lp-logo-mono" x="0" y="0" width="1" height="1" color-interpolation-filters="sRGB">
        <feColorMatrix type="matrix" values="0 0 0 0 .145  0 0 0 0 .161  0 0 0 0 .176  -0.2764 -0.9298 -0.0939 0 1.3"/>
        <feComposite in2="SourceAlpha" operator="in"/>
      </filter>
    </svg>
    <div class="lp-marquee" data-lp-marquee>
      <?php foreach ($customerRails as $r => $rail): ?>
      <div class="lp-marquee-row"<?= $r === 1 ? ' aria-hidden="true"' : '' ?>>
        <div class="lp-marquee-track">
          <?php foreach ([0, 1] as $copy): ?>
          <ul class="lp-marquee-set"<?= $copy === 1 ? ' aria-hidden="true"' : '' ?>>
            <?php foreach ($rail as $c) $renderCustomer($c); ?>
          </ul>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </section>
  <script src="/assets/js/landing-customers.js" defer></script>

  <section id="faq" class="dx-section dx-faq" aria-labelledby="dxFaqTitle">
    <div class="dx-faq-head lp-reveal">
      <p class="dx-kicker">پرسش‌ها</p>
      <h2 id="dxFaqTitle">سوالات پرتکرار</h2>
      <p>پاسخ کامل هر بخش در <a href="/guide.php">راهنمای استفاده</a> آمده است.</p>
    </div>
    <div class="lp-guide-list lp-reveal" style="--i:1">
      <details class="lp-guide-item">
        <summary>چطور به پنل دسترسی پیدا می‌کنم؟</summary>
        <?php if (!$registrationOpen): ?>
        <div class="lp-guide-body">ثبت‌نام عمومی در حال حاضر بسته است و حساب کاربری را مدیر سامانه می‌سازد. برای دریافت حساب با ما <a href="/contact">تماس بگیرید</a>.</div>
        <?php else: ?>
        <div class="lp-guide-body">از صفحه‌ی <a href="/register">ثبت‌نام</a> مشخصات خود را وارد کنید و شماره موبایل را با کد پیامکی تأیید کنید. درخواست شما سپس توسط مدیر بررسی می‌شود و پس از تأیید، حساب فعال می‌شود و می‌توانید وارد شوید.</div>
        <?php endif; ?>
      </details>
      <details class="lp-guide-item">
        <summary>خرید اعتبار چقدر طول می‌کشد؟</summary>
        <div class="lp-guide-body">پرداخت از طریق درگاه بانکی فعال (زرین‌پال یا پرداخت الکترونیک سامان) انجام می‌شود و اعتبار پس از تأیید تراکنش در پنل شما فعال است. شرایط انصراف و بازگشت وجه در <a href="/refund">این صفحه</a> آمده است.</div>
      </details>
      <details class="lp-guide-item">
        <summary>آیا می‌توانم زمان‌بندی ارسال را لغو یا تغییر دهم؟</summary>
        <div class="lp-guide-body">بله، تا پیش از رسیدن زمان ارسال می‌توانید هر ارسال زمان‌بندی‌شده را از صف حذف یا ویرایش کنید.</div>
      </details>
      <details class="lp-guide-item">
        <summary>منشی پیامک روی چه اساسی پاسخ می‌دهد؟</summary>
        <div class="lp-guide-body">بر اساس قوانینی که خودتان از پیش تعریف می‌کنید — مثلاً کلمات کلیدی خاص در پیامک دریافتی — بدون نیاز به دخالت دستی.</div>
      </details>
      <details class="lp-guide-item">
        <summary>منشی هوشمند چیست و چه هزینه‌ای دارد؟</summary>
        <div class="lp-guide-body">یک منشی هوش مصنوعی روی خط شماست که از اطلاعات کسب‌وکار و جدول‌هایی که خودتان می‌دهید به پیامک‌های ورودی جواب می‌دهد و در صورت نیاز گفتگو را به اپراتور می‌سپارد. هر پاسخ دو بخش هزینه دارد: پیامکِ پاسخ (مثل پیامک عادی) و هزینه‌ی هوش مصنوعی طبق تعرفه، که فقط پس از ارسال موفق پاسخ کسر می‌شود. برای فعال‌سازی با <a href="/contact">پشتیبانی</a> تماس بگیرید. <a href="/guide.php#guide-ai-secretary">راهنمای منشی هوشمند</a></div>
      </details>
      <details class="lp-guide-item">
        <summary>راهنمای کامل استفاده از پنل کجاست؟</summary>
        <div class="lp-guide-body">در صفحه‌ی <a href="/guide.php">راهنمای استفاده</a> مرحله‌به‌مرحله همه‌ی بخش‌های پنل توضیح داده شده است.</div>
      </details>
    </div>
  </section>

  <section class="dx-section dx-cta-wrap">
    <div class="lp-cta dx-cta lp-reveal">
      <span class="dx-cta-aura" aria-hidden="true"></span>
      <span class="dx-cta-grid" aria-hidden="true"></span>
      <span class="dx-cta-ring" aria-hidden="true"></span>
      <span class="dx-cta-ring is-2" aria-hidden="true"></span>
      <p class="dx-kicker">گام بعدی</p>
      <h2>برای کسب‌وکار خود، فناوری مناسبش را انتخاب کنید</h2>
      <p>با کارشناسان داتیس گفت‌وگو کنید تا سرویس مناسب شما را پیشنهاد دهند، یا مستقیم وارد پنل پیامک شوید و اولین ارسال خود را انجام دهید.</p>
      <div class="dx-actions">
        <a href="/contact.php" class="btn btn-primary dx-btn-lg">مشاوره با کارشناسان</a>
        <a href="<?= e($primaryHref) ?>" class="btn btn-ghost dx-btn-lg"><?= e($primaryLabel) ?></a>
      </div>
    </div>
  </section>
<script src="<?= e(asset_url('/assets/js/landing-cloud.js')) ?>" defer></script>
<?php require __DIR__ . '/../app/views/public_footer.php'; ?>
