<?php
/** Shared chrome for public marketing pages (landing, contact) — not
 *  the logged-in app shell in app/views/header.php.
 *  Expects: $pageTitle, optional $metaDescription, optional $extraStyles (list of
 *  /assets/... stylesheet paths a single page adds after style.css), optional $lpNavCurrent
 *  ('about' | 'contact': the nav link marked aria-current="page"). */
$loggedIn     = (bool) current_user();
$primaryHref  = $loggedIn ? '/index.php' : '/login.php';
$primaryLabel = $loggedIn ? 'بازگشت به داشبورد' : 'ورود به پنل پیامک';
$navCurrent   = $lpNavCurrent ?? '';
// The «درباره ما» submenu: the sections of public/about.php (keep in step with its $abSections).
$aboutMenu = [
    ['/about#intro', 'معرفی داتیس رایان', 'شرکت، رویکرد و مخاطبان ما',
        '<path d="M3 21h18M5 21V8l7-4.5L19 8v13"/><path d="M9 10h1.5m3.5 0H15M9 14h1.5m3.5 0H15M10 21v-3.5h4V21"/>'],
    ['/about#services', 'حوزه‌های تخصصی', 'پیامک، ابر، هوش مصنوعی، فناوری اطلاعات، تلفن',
        '<path class="lp-mi-spark" d="m12 3 1.9 4.6L18.5 9l-4.6 1.9L12 15.5l-1.9-4.6L5.5 9l4.6-1.5Z"/><path d="m19 15 .9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9Z"/>'],
    ['/about#trust', 'اعتماد سازمان‌ها', 'بانک‌ها، وزارتخانه‌ها و سوپراپلیکیشن‌ها',
        '<path d="m12 2.3 2.4 2.1 3.2-.3.9 3.1 2.8 1.6-1.1 3 1.1 3-2.8 1.6-.9 3.1-3.2-.3L12 21.7l-2.4-2.1-3.2.3-.9-3.1-2.8-1.6 1.1-3-1.1-3 2.8-1.6.9-3.1 3.2.3Z"/><path class="lp-mi-check" d="m8.5 12 2.4 2.4 4.6-4.8"/>'],
    ['/about#mission', 'مأموریت و چشم‌انداز', 'مسیری که برای آن کار می‌کنیم',
        '<circle cx="11" cy="13" r="8"/><circle cx="11" cy="13" r="4.5"/><circle cx="11" cy="13" r="1.2"/><g class="lp-mi-arrow"><path d="M11 13 19.5 4.5"/><path d="M16.5 3.5v4h4"/></g>'],
    ['/about#values', 'ارزش‌های بنیادین', 'اعتماد، امنیت، نوآوری، مشتری‌مداری، کیفیت',
        '<circle cx="12" cy="9" r="6.2"/><path d="m8.4 14-1.6 7.5 5.2-3 5.2 3-1.6-7.5"/><path class="lp-mi-star" d="m12 5.8 1 2 2.2.3-1.6 1.6.4 2.2-2-1-2 1 .4-2.2-1.6-1.6 2.2-.3Z"/>'],
];
// The «محصولات» submenu: the five product lines, sections of public/landing.php (which also draws its hero
// labels from this list; the keys are the ids of its cables in $hxScene).
$productsMenu = [
    'sms'   => ['/landing.php#product-sms', 'پیامک و بازاریابی', 'ارسال انبوه، پیامک هوشمند، منشی هوشمند', '<rect x="2.5" y="5" width="19" height="14.5" rx="2"/><path d="m3 6.5 9 7 9-7"/>'],
    'cloud' => ['/landing.php#product-cloud', 'خدمات ابری', 'سرور مجازی، هاست و دامنه، فضای ابری', '<path d="M7 19a5 5 0 0 1-.6-9.96A6.5 6.5 0 0 1 18.8 10.6 4.3 4.3 0 0 1 17.7 19Z"/>'],
    'ai'    => ['/landing.php#product-ai', 'هوش مصنوعی', 'تولید محتوا، اتوماسیون، چت‌بات', '<path class="lp-mi-spark" d="M12 2.5c1 5.7 3.8 8.5 9.5 9.5-5.7 1-8.5 3.8-9.5 9.5-1-5.7-3.8-8.5-9.5-9.5 5.7-1 8.5-3.8 9.5-9.5Z"/>'],
    'it'    => ['/landing.php#product-it', 'فناوری اطلاعات', 'شبکه، سرور، امنیت زیرساخت', '<ellipse cx="12" cy="5.5" rx="7.5" ry="3"/><path d="M4.5 5.5v13c0 1.7 3.4 3 7.5 3s7.5-1.3 7.5-3v-13"/><path d="M4.5 10c0 1.7 3.4 3 7.5 3s7.5-1.3 7.5-3M4.5 14.3c0 1.7 3.4 3 7.5 3s7.5-1.3 7.5-3"/>'],
    'voip'  => ['/landing.php#product-voip', 'تلفن سازمانی', 'سانترال تحت شبکه، منشی گویا، صف تماس', '<path d="M21.5 16.6v2.8a2 2 0 0 1-2.2 2A18.6 18.6 0 0 1 2.6 4.7a2 2 0 0 1 2-2.2h2.8a2 2 0 0 1 2 1.7c.1.9.3 1.8.6 2.6a2 2 0 0 1-.4 2.1L8.4 10a15 15 0 0 0 5.6 5.6l1.1-1.2a2 2 0 0 1 2.1-.4c.8.3 1.7.5 2.6.6a2 2 0 0 1 1.7 2Z"/>'],
];
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($pageTitle ?? 'داتیس رایان گستر ایرانیان') ?> — داتیس رایان گستر ایرانیان</title>
<?php if (!empty($metaDescription)): ?><meta name="description" content="<?= e($metaDescription) ?>"><?php endif; ?>
<link rel="icon" href="<?= e(asset_url('/assets/img/favicon.png')) ?>">
<?php // The public pages' type is Estedad (fonts.css): fetch its two main weights with the CSS, not after it. ?>
<?php if (!empty($landingTypography) || !empty($guideTypography)): ?>
<link rel="preload" href="/assets/fonts/Vazirmatn-Regular.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/assets/fonts/estedad/estedad-arabic-700-normal.woff2" as="font" type="font/woff2" crossorigin>
<?php else: ?>
<link rel="preload" href="/assets/fonts/estedad/estedad-arabic-400-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/assets/fonts/estedad/estedad-arabic-800-normal.woff2" as="font" type="font/woff2" crossorigin>
<?php endif; ?>
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/style.css')) ?>">
<?php foreach (($extraStyles ?? []) as $extraStyle): ?><link rel="stylesheet" href="<?= e(asset_url($extraStyle)) ?>">
<?php endforeach; ?>
</head>
<body class="lp-body<?= !empty($landingTypography) ? ' lp-home' : (!empty($guideTypography) ? ' lp-guide-page' : '') ?>">
<?php
// Animated page background (docs/landing.md#animated-background): two soft turquoise glows, two layers
// of thin wave lines that drift sideways at different speeds, and fine glowing light streaks gliding across. Layer a's lines use a repeating gradient (period 1600,
// like the waves) so they brighten and fade along their length.
// Each wave strip is 3200 units wide and repeats every 1600, so sliding it by −50% loops seamlessly.
// Fixed behind everything, decorative only, transform/opacity animation; still for reduced motion.
$lpBgWave = static function (float $y0, float $amp, float $wl, float $ph, float $amp2): string {
    $d = [];
    for ($x = 0; $x <= 3200; $x += 50) {
        $y = $y0 + $amp * sin(2 * M_PI * $x / $wl + $ph) + $amp2 * sin(2 * M_PI * $x / 1600 + $ph * 1.7);
        $d[] = $x . ' ' . round($y, 1);
    }
    return 'M' . implode(' L', $d);
};
$lpBgLayers = [
    'a' => [[150, 38, 1600, 0.0, 14], [260, 30, 800, 1.2, 18], [380, 46, 1600, 2.1, 10], [520, 34, 800, 0.6, 22], [650, 42, 1600, 3.0, 12], [780, 28, 800, 4.2, 16]],
    'b' => [[200, 60, 1600, 0.9, 0], [450, 52, 1600, 2.6, 0], [600, 64, 1600, 4.4, 0], [720, 48, 1600, 5.5, 0]],
];
?>
<div class="lp-bg" aria-hidden="true">
  <span class="lp-bg-glow is-a"></span><span class="lp-bg-glow is-b"></span>
  <?php foreach ($lpBgLayers as $layer => $waves): ?>
  <div class="lp-bg-waves is-<?= $layer ?>"><svg viewBox="0 0 3200 900" preserveAspectRatio="none" focusable="false"><?php if ($layer === 'a'): ?><defs><linearGradient id="lpBgShine" gradientUnits="userSpaceOnUse" x1="0" y1="0" x2="1600" y2="0" spreadMethod="repeat"><stop offset="0" stop-color="#11b8c5" stop-opacity=".06"/><stop offset=".3" stop-color="#11b8c5" stop-opacity=".26"/><stop offset=".5" stop-color="#087f8c" stop-opacity=".1"/><stop offset=".75" stop-color="#6fd6df" stop-opacity=".3"/><stop offset="1" stop-color="#11b8c5" stop-opacity=".06"/></linearGradient></defs><?php endif; ?><?php foreach ($waves as $w): ?><path d="<?= $lpBgWave(...$w) ?>"/><?php endforeach; ?></svg></div>
  <?php endforeach; ?>
  <?php for ($i = 0; $i < 10; $i++): ?><span class="lp-bg-streak" style="--n:<?= $i ?>"></span><?php endfor; ?>
</div>
<a class="skip-link" href="#main">پرش به محتوای اصلی</a>

<header class="lp-nav">
  <div class="lp-nav-inner">
    <a href="/landing.php" class="lp-brand" aria-label="داتیس رایان گستر ایرانیان — پنل هوشمند پیامک">
      <img class="lp-brand-mark" src="<?= e(asset_url('/assets/img/brand/mark.svg')) ?>" alt="" aria-hidden="true" width="321" height="204">
      <img class="lp-brand-logo" src="<?= e(asset_url('/assets/img/brand/logo.svg')) ?>" alt="" aria-hidden="true" width="1240" height="478" fetchpriority="high">
    </a>
    <nav class="lp-nav-links" id="lpNavLinks">
      <?php // «محصولات» and «درباره ما» open a submenu (hover, or the chevron button). ?>
      <div class="lp-nav-drop" data-lp-drop>
        <a href="/landing.php#product-sms">محصولات</a>
        <button type="button" class="lp-nav-drop-btn" aria-expanded="false" aria-controls="lpNavProducts" aria-label="زیرمنوی محصولات">
          <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m6 9 6 6 6-6"/></svg>
        </button>
        <div class="lp-nav-menu" id="lpNavProducts">
          <?php foreach (array_values($productsMenu) as $k => [$href, $title, $sub, $icon]): ?>
            <a href="<?= e($href) ?>" style="--i:<?= $k ?>">
              <span class="lp-nav-menu-ico" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><?= $icon ?></svg></span>
              <span class="lp-nav-menu-text"><b><?= e($title) ?></b><small><?= e($sub) ?></small></span>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
      <a href="/guide.php"<?= $navCurrent === 'guide' ? ' aria-current="page"' : '' ?>>راهنمای استفاده</a>
      <div class="lp-nav-drop" data-lp-drop>
        <a href="/about"<?= $navCurrent === 'about' ? ' aria-current="page"' : '' ?>>درباره ما</a>
        <button type="button" class="lp-nav-drop-btn" aria-expanded="false" aria-controls="lpNavAbout" aria-label="زیرمنوی درباره ما">
          <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m6 9 6 6 6-6"/></svg>
        </button>
        <div class="lp-nav-menu" id="lpNavAbout">
          <?php foreach ($aboutMenu as $k => [$href, $title, $sub, $icon]): ?>
            <a href="<?= e($href) ?>" style="--i:<?= $k ?>">
              <span class="lp-nav-menu-ico" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><?= $icon ?></svg></span>
              <span class="lp-nav-menu-text"><b><?= e($title) ?></b><small><?= e($sub) ?></small></span>
            </a>
          <?php endforeach; ?>
          <div class="lp-nav-menu-foot">
            <span>شریک فناورانه‌ی سازمان‌ها</span>
            <a href="/contact">گفت‌وگو با ما ←</a>
          </div>
        </div>
      </div>
      <a href="/contact.php"<?= $navCurrent === 'contact' ? ' aria-current="page"' : '' ?>>تماس با ما</a>
    </nav>
    <a href="<?= e($primaryHref) ?>" class="btn btn-primary lp-nav-cta"><?= e($primaryLabel) ?></a>
    <button type="button" class="lp-nav-toggle" id="lpNavToggle" aria-expanded="false" aria-controls="lpNavLinks" aria-label="باز کردن منو">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
    </button>
  </div>
</header>

<main id="main" tabindex="-1">
