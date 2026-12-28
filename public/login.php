<?php
require_once __DIR__ . '/../app/backend.php';
require_once __DIR__ . '/../app/TotpMfa.php';

if (current_user()) redirect('/dashboard');
if (!ellsms_has_admin()) redirect('/admin/bootstrap');

$error = null;
// A session ended for a reason the user should know (the password was changed elsewhere).
$notice = null;
foreach (flashes() as $flashItem) {
    if (in_array($flashItem['type'], ['info', 'success'], true)) $notice = (string)$flashItem['msg'];
}
// On a reseller's own host (app/ResellerPanel.php) the page carries the reseller's brand and, by
// default, signs in only the reseller, its staff and its own customers.
$brand = current_brand();
$hostBrand = reseller_brand_for_host();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = trim($_POST['username'] ?? '');

    $loginMax    = rate_limit_config('RATE_LIMIT_LOGIN_MAX', 10);
    $loginWindow = rate_limit_config('RATE_LIMIT_LOGIN_WINDOW_SECONDS', 900);
    $ipOk        = rate_limit_hit(rate_limit_bucket('login', 'ip', client_ip()), $loginMax, $loginWindow);
    $usernameOk  = $username === '' || rate_limit_hit(rate_limit_bucket('login', 'username', mb_strtolower($username)), $loginMax, $loginWindow);

    if (!$ipOk || !$usernameOk) {
        Logger::warning('auth.login.rate_limited', ['username' => $username, 'ip' => client_ip()]);
        $error = 'تعداد تلاش‌های ورود بیش از حد مجاز بود. لطفاً چند دقیقه دیگر دوباره تلاش کنید.';
    } else {
        $u = backend_find_user_for_login($username);
        if (!$u || !$u['active'] || $u['deleted'] || !backend_verify_password_and_upgrade((int)$u['id'], $_POST['password'] ?? '', $u['password'])) {
            usleep(400000);
            Logger::warning('auth.login.failed', ['username' => $username]);
            $error = 'نام کاربری یا رمز عبور اشتباه است، یا حساب غیرفعال شده است.';
        } else {
            $m = db()->prepare('SELECT panel_access, twofa_enabled FROM ellsms_meta WHERE user_id = ?');
            $m->execute([$u['id']]);
            $meta = $m->fetch();
            if (!$meta || !$meta['panel_access']) {
                $error = 'این حساب وجود دارد، اما دسترسی به پنل داتیس رایان گستر ایرانیان برای آن فعال نشده است. از مدیر پنل بخواهید دسترسی بدهد.';
            } elseif (($hostRefusal = reseller_host_login_refusal((int)$u['id'], $hostBrand)) !== null) {
                Logger::warning('auth.login.wrong_host', ['user_id' => $u['id'], 'host' => request_host()]);
                $error = reseller_error_message($hostRefusal);
            } elseif (($blockReason = customer_account_block_reason((int)$u['id'])) !== null) {
                Logger::warning('auth.login.blocked', ['user_id' => $u['id'], 'reason' => $blockReason]);
                $error = customer_block_message($blockReason);
            } else {
                $smsEnabled = !empty($meta['twofa_enabled']);
                $totpEnabled = totp_enabled((int)$u['id']);

                if ($smsEnabled || $totpEnabled) {
                    session_regenerate_id(true);
                    $_SESSION['twofa_uid'] = $u['id'];
                    unset($_SESSION['twofa_sent_at']);

                    if ($smsEnabled && $totpEnabled) {
                        $_SESSION['twofa_method'] = 'choose';
                        Logger::info('auth.mfa.method_choice_started', ['user_id' => $u['id']]);
                        redirect('/login/verify-2fa');
                    }
                    if ($totpEnabled) {
                        $_SESSION['twofa_method'] = 'totp';
                        Logger::info('auth.totp.challenge_started', ['user_id' => $u['id']]);
                        redirect('/login/verify-2fa');
                    }

                    [$ok, $info] = send_2fa_code((int)$u['id'], (string)$u['mobile']);
                    if (!$ok) {
                        unset($_SESSION['twofa_uid'], $_SESSION['twofa_method']);
                        $error = 'ارسال کد تأیید ممکن نشد: ' . $info;
                    } else {
                        $_SESSION['twofa_method'] = 'sms';
                        $_SESSION['twofa_sent_at'] = time();
                        redirect('/login/verify-2fa');
                    }
                } else {
                    session_regenerate_id(true);
                    $_SESSION['uid'] = $u['id'];
                    session_mark_authenticated();
                    audit((int)$u['id'], 'login');
                    Logger::info('auth.login.success', ['user_id' => $u['id']]);
                    redirect('/dashboard');
                }
            }
        }
    }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ورود — <?= e($brand['name']) ?></title>
<link rel="icon" href="<?= e(asset_url('/assets/img/favicon.png')) ?>">
<?php /* The home page's two faces are preloaded so the first paint is already in them, never in a fallback. */ ?>
<link rel="preload" href="/assets/fonts/Vazirmatn-Regular.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/assets/fonts/estedad/estedad-arabic-700-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/style.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/login.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/login-slider.css')) ?>">
<script>document.documentElement.classList.add('js');</script>
<?= brand_color_style($brand) ?>
</head>
<body class="auth<?= $hostBrand !== null ? ' is-reseller' : '' ?>">
<?php /* The home page's look (docs/login.md): white bar, stone ground, graphite foot. The form stands in the
         start half; the photo slider fills the end half (a short banner above the form on narrow screens).
         A reseller's host has no slider: the form stands alone on a white card. */ ?>
  <header class="auth-top">
    <div class="auth-top-inner">
      <?php if ($hostBrand !== null): ?>
        <span class="auth-brand" aria-label="<?= e($brand['name']) ?>">
          <?php if ($brand['logo'] !== ''): ?><img class="auth-logo" src="<?= e($brand['logo']) ?>" alt="" aria-hidden="true"><?php else: ?><strong><?= e($brand['name']) ?></strong><?php endif; ?>
        </span>
        <?php if ($brand['support_phone'] !== ''): ?><span class="auth-support">پشتیبانی: <span class="ltr"><?= e($brand['support_phone']) ?></span></span><?php endif; ?>
      <?php else: ?>
      <a href="/landing.php" class="auth-brand" aria-label="داتیس رایان گستر ایرانیان — صفحه‌ی اصلی">
        <img class="auth-mark" src="<?= e(asset_url('/assets/img/brand/mark.svg')) ?>" alt="" width="64" height="41">
        <img class="auth-logo" src="<?= e(asset_url('/assets/img/brand/logo.svg')) ?>" alt="">
      </a>
      <nav class="auth-links" aria-label="پیوندهای سایت">
        <a href="/landing.php">صفحه‌ی اصلی</a>
        <a href="/guide.php">راهنمای استفاده</a>
        <a href="/contact.php">تماس با ما</a>
      </nav>
      <?php endif; ?>
    </div>
  </header>

    <main class="auth-main">
      <section class="auth-form-side rise" aria-labelledby="authTitle">
        <h1 class="auth-title" id="authTitle">ورود به <em>حساب کاربری<svg viewBox="0 0 220 12" preserveAspectRatio="none" aria-hidden="true"><path d="M3 9C60 3 150 2 217 6"/></svg></em></h1>
        <p class="auth-lede"><?= $hostBrand !== null && $brand['login_note'] !== '' ? e($brand['login_note']) : 'برای مدیریت ارسال‌ها، گزارش تحویل و اعتبار حساب وارد شوید.' ?></p>

        <?php if ($error): ?><div class="auth-error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <?php if ($notice && !$error): ?><div class="auth-error auth-notice" role="status"><?= e($notice) ?></div><?php endif; ?>

        <form method="post" class="auth-form">
          <?= csrf_field() ?>
          <div class="auth-field">
            <label for="authUsername">نام کاربری</label>
            <span class="auth-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/></svg></span>
            <input type="text" name="username" id="authUsername" autocomplete="username" required autofocus autocapitalize="off" spellcheck="false" dir="ltr" value="<?= e($_POST['username'] ?? '') ?>">
          </div>
          <div class="auth-field">
            <label for="authPassword">رمز عبور</label>
            <div class="auth-pass">
              <span class="auth-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="10.5" width="16" height="10.5" rx="2.5"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/><path d="M12 15v2"/></svg></span>
              <input type="password" name="password" id="authPassword" autocomplete="current-password" required dir="ltr">
              <button type="button" class="auth-reveal" id="authReveal" aria-controls="authPassword" aria-pressed="false" hidden>نمایش</button>
            </div>
            <p class="auth-caps" id="authCaps" role="status" hidden>کلید Caps Lock روشن است.</p>
          </div>
          <button type="submit" class="auth-submit" id="authSubmit"><span class="auth-submit-label">ورود</span><svg class="auth-submit-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><span class="auth-spinner" aria-hidden="true"></span></button>
        </form>
        <p class="auth-secure"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 5 6v5c0 4.6 3 8.4 7 10 4-1.6 7-5.4 7-10V6Z"/><path d="m9 12 2.2 2.2L15.5 10"/></svg>اگر ورود دومرحله‌ای برای حساب شما فعال باشد، در مرحله‌ی بعد کد تأیید خواسته می‌شود.</p>

        <?php if ($hostBrand !== null ? $hostBrand['signup_enabled'] : setting('registration_mode', 'approval') !== 'closed'): ?>
          <p class="auth-register">حساب کاربری ندارید؟ <a href="/register">ثبت‌نام کنید</a></p>
        <?php endif; ?>
      </section>

      <?php if ($hostBrand === null) require __DIR__ . '/../app/views/partials/login_slider.php'; ?>
    </main>

  <footer class="auth-bottom">
    <?php if ($hostBrand === null): /* The light streaks of the home page's graphite band. */ ?>
    <svg class="auth-streaks" viewBox="0 0 1440 110" preserveAspectRatio="none" aria-hidden="true">
      <path class="auth-streak" d="M0 96C420 104 820 88 1440 26"/><path class="auth-streak-run" pathLength="100" d="M0 96C420 104 820 88 1440 26"/>
    </svg>
    <?php endif; ?>
    <p>
      نسخه‌ی <span class="ltr"><?= e(app_version()) ?></span><?php if (app_env() !== 'production'): ?> · <span class="ltr"><?= e(strtoupper(app_env())) ?></span><?php endif; ?>
    </p>
  </footer>
<script src="<?= e(asset_url('/assets/js/login.js')) ?>"></script>
</body>
</html>
