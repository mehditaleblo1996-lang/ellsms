<?php
/* Physical cloud infrastructure, two real documentary photographs with a conceptual
   service network overlaid. No live telemetry or ownership claim. */
$cloudServices = [
    ['server', 'سرور مجازی (VPS)', 'منابع پردازشی', 'M3 4h18v7H3zM6 7.5h.01M10 7.5h8M3 14h18v6H3zM6 17h.01M10 17h8'],
    ['web', 'هاست و دامنه', 'میزبانی وب', 'M12 2a10 10 0 1 0 0 20 10 10 0 1 0 0-20zM2 12h20M12 2c5 5 5 15 0 20-5-5-5-15 0-20z'],
    ['storage', 'فضای ذخیره‌سازی', 'نگهداری داده', 'M4 5c0-4 16-4 16 0s-16 4-16 0zM4 5v14c0 4 16 4 16 0V5M4 12c0 4 16 4 16 0'],
    ['backup', 'پایش و پشتیبان‌گیری', 'تداوم سرویس', 'M3 12h4l3-7 4 14 3-7h4'],
];
?>
<div class="dx-scene dx-cloud-photo" data-lp-prod-scene data-cloud-motion role="group" aria-label="نمایش مفهومی مسیر خدمات ابری">
  <img class="cloud-rack-img" src="<?= e(asset_url('/assets/img/home/cloud/racks-480.webp')) ?>"
    srcset="<?= e(asset_url('/assets/img/home/cloud/racks-480.webp')) ?> 480w, <?= e(asset_url('/assets/img/home/cloud/racks-960.webp')) ?> 960w"
    sizes="(max-width:640px) 90vw,(max-width:960px) 620px,530px"
    width="960" height="768" loading="lazy" decoding="async" alt="عکس نمونهٔ رک‌های واقعی مرکز پردازش داده؛ منبع CSIRO">
  <div class="cloud-photo-shade" aria-hidden="true"></div>
  <header class="cloud-scene-top">
    <span class="cloud-demo-label"><i aria-hidden="true"></i> نمایش مفهومی</span>
    <button class="cloud-motion-toggle" type="button" data-cloud-toggle aria-pressed="false" aria-label="توقف حرکت در نمایش خدمات ابری">
      <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path class="cloud-pause-icon" d="M7 5v10M13 5v10"/><path class="cloud-play-icon" d="m7 4 8 6-8 6z"/></svg><span data-cloud-toggle-label>توقف حرکت</span>
    </button>
  </header>
  <div class="cloud-physical-label"><span>زیرساخت واقعی</span><strong>رک‌های پردازش داده</strong></div>
  <div class="cloud-power-inset">
    <img src="<?= e(asset_url('/assets/img/home/cloud/power-200.webp')) ?>"
      srcset="<?= e(asset_url('/assets/img/home/cloud/power-200.webp')) ?> 200w, <?= e(asset_url('/assets/img/home/cloud/power-400.webp')) ?> 400w"
      sizes="(max-width:640px) 115px,165px" width="400" height="248" loading="lazy" decoding="async"
      alt="عکس نمونهٔ تجهیزات مدیریت برق مرکز دادهٔ NERSC">
    <span>نمونهٔ مدیریت برق</span>
  </div>
  <svg class="cloud-signal-map" viewBox="0 0 520 400" preserveAspectRatio="none" aria-hidden="true" focusable="false">
    <?php foreach ([
      'M124 129H174L217 172H260V246L136 265',
      'M124 129H174L217 172H260V246L384 265',
      'M431 162V189L260 215V326L136 340',
      'M431 162V189L260 215V326L384 340',
    ] as $i => $path): ?>
      <path d="<?= e($path) ?>" class="cloud-signal-base" pathLength="100"/>
      <path d="<?= e($path) ?>" class="cloud-signal-flow" pathLength="100" style="--n:<?= $i ?>"/>
    <?php endforeach; ?>
    <?php foreach ([[124,129],[260,215],[431,162]] as $i => [$cx,$cy]): ?>
      <circle cx="<?= $cx ?>" cy="<?= $cy ?>" r="4" class="cloud-signal-node"/>
      <circle cx="<?= $cx ?>" cy="<?= $cy ?>" r="7" class="cloud-signal-ring" style="--n:<?= $i ?>"/>
    <?php endforeach; ?>
  </svg>
  <div class="cloud-central-hub">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 19a5 5 0 0 1-.7-9.9A6.2 6.2 0 0 1 18 10.1 4.5 4.5 0 0 1 17.8 19z"/></svg>
    <div><small>Cloud platform</small><strong>توزیع منابع ابری</strong></div>
  </div>
  <ul class="cloud-service-nodes" aria-label="اجزای نمونه خدمات ابری">
    <?php foreach ($cloudServices as $i => [$key,$title,$sub,$d]): ?>
      <li class="cloud-service-node" style="--n:<?= $i ?>">
        <span class="cloud-service-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="<?= e($d) ?>"/></svg></span>
        <span><strong><?= e($title) ?></strong><small><?= e($sub) ?></small></span><i aria-hidden="true"></i>
      </li>
    <?php endforeach; ?>
  </ul>
</div>
<details class="dx-cloud-credits">
  <summary>تصاویر نمونه هستند؛ اعتبار عکس‌های واقعی</summary>
  <p>تصاویر برای نمایش مفهومی‌اند و به معنای مالکیت داتیس بر این تجهیزات نیستند. نسخه‌های وب برش، تغییر اندازه و فشرده شده‌اند.</p>
  <ul>
    <li>رک‌های سرور: <bdi dir="ltr">CSIRO</bdi> — <a href="https://commons.wikimedia.org/wiki/File:CSIRO_ScienceImage_2042_A_row_of_computer_servers_in_a_server_rack.jpg">عکس اصلی</a> | <a href="https://creativecommons.org/licenses/by/3.0/"><bdi dir="ltr">CC BY 3.0</bdi></a></li>
    <li>تجهیزات برق: <bdi dir="ltr">Derrick Coetzee</bdi> — <a href="https://commons.wikimedia.org/wiki/File:UPS_Power_Management_Module,_racks_with_network_cabling_in_NERSC_data_center.jpg">عکس اصلی</a> | <a href="https://creativecommons.org/publicdomain/zero/1.0/"><bdi dir="ltr">CC0 1.0</bdi></a></li>
  </ul>
</details>
