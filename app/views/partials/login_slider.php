<?php
/* The stage of the sign-in page: a slider of what the panel does, closing with how to start.
   Each slide is a real photograph (public/assets/img/login/, sources in docs/login.md) that drifts
   slowly like a camera move, with a small animated piece of the panel laid over it. The photographs and
   the pieces are decoration (aria-hidden); each slide's title and line are real text.
   Under 860px it becomes a short banner above the form (see login-slider.css).
   $registrationOpen decides whether the guide slide says "sign up" or "ask for an account". */
$registrationOpen = setting('registration_mode', 'approval') !== 'closed';
$slides = [
    ['photo' => 'template',  'tag' => 'پیامک هوشمند',   'title' => 'یک قالب، هزاران پیام شخصی',      'body' => 'فایل مخاطبین را بدهید؛ نام و کد هر نفر خودکار در متن پیام می‌نشیند.'],
    ['photo' => 'bulk',      'tag' => 'ارسال گروهی',    'title' => 'ارسال انبوه، یکجا یا تدریجی',     'body' => 'هزاران پیامک را در یک لحظه یا پلکانی و با فاصله‌ی کنترل‌شده بفرستید.'],
    ['photo' => 'report',    'tag' => 'گزارش لحظه‌ای',  'title' => 'وضعیت تحویل هر پیام، زنده',       'body' => 'نمودار ارسال و آمار به تفکیک شماره و اپراتور را همان لحظه ببینید.'],
    ['photo' => 'autoreply', 'tag' => 'منشی پیامک',     'title' => 'پاسخ خودکار، حتی نیمه‌شب',        'body' => 'برای پیامک‌های دریافتی قانون بگذارید تا پنل بدون دخالت شما جواب بدهد.'],
    ['photo' => 'start',     'tag' => 'راهنمای شروع',   'title' => 'سه قدم تا اولین ارسال',            'body' => $registrationOpen
        ? 'ثبت‌نام کنید، اعتبار حساب را شارژ کنید و اولین پیامک را بفرستید.'
        : 'حساب را از مدیر سامانه بگیرید، اعتبار را شارژ کنید و اولین پیامک را بفرستید.'],
];
$total = count($slides);
$fa = static fn (int $n): string => strtr((string)$n, ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹']);
?>
<section class="auth-stage ls" id="loginSlider" aria-roledescription="carousel" aria-label="امکانات داتیس رایان گستر ایرانیان">
  <div class="ls-track">
    <?php foreach ($slides as $i => $s): $src = '/assets/img/login/' . $s['photo']; ?>
    <article class="ls-slide<?= $i === 0 ? ' is-active' : '' ?>" id="lsSlide<?= $i ?>" role="tabpanel" aria-labelledby="lsTab<?= $i ?>" aria-roledescription="slide"<?= $i === 0 ? '' : ' aria-hidden="true"' ?>>
      <img class="ls-photo is-<?= e($s['photo']) ?>" src="<?= e(asset_url($src . '-1400.webp')) ?>" srcset="<?= e(asset_url($src . '-760.webp')) ?> 760w, <?= e(asset_url($src . '-1400.webp')) ?> 1400w" sizes="(max-width: 860px) 100vw, 60vw" width="1400" height="1272" alt="" decoding="async" fetchpriority="<?= $i === 0 ? 'high' : 'low' ?>">

      <div class="ls-over ls-over-<?= e($s['photo']) ?>" aria-hidden="true">
        <?php if ($s['photo'] === 'template'): /* One template, then a personalised message per contact. */ ?>
          <p class="sc-template">سلام <b>{نام}</b>، سفارش <b>{کد}</b> ارسال شد.</p>
          <p class="sc-bubble">سلام <b>سارا</b>، سفارش <b>۴۸۲۱</b> ارسال شد.</p>
          <p class="sc-bubble">سلام <b>علی</b>، سفارش <b>۴۸۲۲</b> ارسال شد.</p>
          <p class="sc-bubble">سلام <b>مریم</b>، سفارش <b>۴۸۲۳</b> ارسال شد.</p>

        <?php elseif ($s['photo'] === 'bulk'): /* Light runs from one point to phones across the city, like the home page's cables. */ ?>
          <svg class="sc-city" viewBox="0 0 1400 1272" preserveAspectRatio="xMidYMid slice">
            <?php
            $hub = [700, 640];
            $points = [[250, 470], [430, 330], [1010, 350], [1190, 520], [1130, 760], [300, 740]];
            foreach ($points as $k => [$x, $y]):
                $arc = sprintf('M%d %dQ%d %d %d %d', $hub[0], $hub[1], intdiv($hub[0] + $x, 2), min($hub[1], $y) - 130, $x, $y); ?>
              <g style="--k:<?= $k ?>">
                <path class="sc-arc" pathLength="100" d="<?= $arc ?>"/><path class="sc-arc-run" pathLength="100" d="<?= $arc ?>"/>
                <circle class="sc-ping" cx="<?= $x ?>" cy="<?= $y ?>" r="13"/><circle class="sc-point" cx="<?= $x ?>" cy="<?= $y ?>" r="9"/>
              </g>
            <?php endforeach; ?>
            <circle class="sc-ping is-hub" cx="<?= $hub[0] ?>" cy="<?= $hub[1] ?>" r="42"/>
            <circle class="sc-hub" cx="<?= $hub[0] ?>" cy="<?= $hub[1] ?>" r="42"/>
            <path class="sc-hub-ico" d="M<?= $hub[0] - 19 ?> <?= $hub[1] - 13 ?>h38v27h-38Zm0 1 19 15 19-15"/>
          </svg>

        <?php elseif ($s['photo'] === 'report'): /* Rows flip from queued to delivered, one after another. */ ?>
          <ul class="sc-status">
            <li class="sc-status-head"><b>گزارش تحویل</b><small>نمونه</small></li>
            <?php foreach (['0912 ••• 4417', '0935 ••• 0821', '0901 ••• 7350'] as $k => $number): ?>
            <li style="--k:<?= $k ?>"><span dir="ltr"><?= $number ?></span><em><s>در صف</s><b>تحویل شد</b></em></li>
            <?php endforeach; ?>
          </ul>

        <?php elseif ($s['photo'] === 'autoreply'): /* Late at night a customer asks and the rule answers. */ ?>
          <time class="sc-clock" dir="ltr">۰۲:۱۴</time>
          <p class="sc-bubble">سلام، ساعت کاری تا کیه؟</p>
          <div class="sc-replyslot">
            <p class="sc-typing"><i></i><i></i><i></i></p>
            <p class="sc-bubble is-auto">سلام! هر روز ۹ تا ۲۱ در خدمتیم.</p>
          </div>

        <?php else: /* Three steps; the line between them fills with light. */ ?>
          <ol class="sc-steps">
            <li style="--k:0"><span><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/></svg></span><b><?= $registrationOpen ? 'ثبت‌نام' : 'دریافت حساب' ?></b></li>
            <li style="--k:1"><span><svg viewBox="0 0 24 24"><rect x="3" y="6" width="18" height="13" rx="3"/><path d="M3 10h18M7 15h4"/></svg></span><b>شارژ اعتبار</b></li>
            <li style="--k:2"><span><svg viewBox="0 0 24 24"><path d="M21 3 10 14M21 3l-7 18-4-7-7-4Z"/></svg></span><b>ارسال پیامک</b></li>
          </ol>
        <?php endif; ?>
      </div>

      <div class="ls-caption">
        <h2 class="ls-title"><?= e($s['title']) ?></h2>
        <p class="ls-body"><?= e($s['body']) ?><?php if ($i === $total - 1): ?> <a class="ls-cta" href="/guide">راهنمای کامل</a><?php endif; ?></p>
      </div>
    </article>
    <?php endforeach; ?>
  </div>

  <div class="ls-controls">
    <div class="ls-progress" role="tablist" aria-label="انتخاب اسلاید">
      <?php foreach ($slides as $i => $s): ?>
        <button type="button" role="tab" class="ls-tick<?= $i === 0 ? ' is-active' : '' ?>" id="lsTab<?= $i ?>" aria-controls="lsSlide<?= $i ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" tabindex="<?= $i === 0 ? '0' : '-1' ?>" aria-label="<?= e($s['tag']) ?>، <?= $fa($i + 1) ?> از <?= $fa($total) ?>"><i></i></button>
      <?php endforeach; ?>
    </div>
    <div class="ls-buttons">
      <button type="button" class="ls-btn" id="lsPrev" aria-label="اسلاید قبلی"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
      <button type="button" class="ls-btn" id="lsPlay" aria-label="توقف نمایش خودکار" aria-pressed="false" hidden>
        <svg viewBox="0 0 24 24" aria-hidden="true" class="ls-ico-pause"><path d="M9 6v12M15 6v12"/></svg>
        <svg viewBox="0 0 24 24" aria-hidden="true" class="ls-ico-play"><path d="M8 5.5v13l10-6.5Z"/></svg>
      </button>
      <button type="button" class="ls-btn" id="lsNext" aria-label="اسلاید بعدی"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg></button>
    </div>
  </div>
</section>
