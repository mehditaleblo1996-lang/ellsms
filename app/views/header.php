<?php
/** expects: $pageTitle (string), $active (string nav key), $me (user array) */
$me = $me ?? require_login();
require_once __DIR__ . '/panel-icons.php';
require_once __DIR__ . '/panel_theme.php';
require_once __DIR__ . '/../NotificationCenter.php';
require_once __DIR__ . '/../PanelNav.php';
require_once __DIR__ . '/../MobileApp.php';
['nav' => $nav, 'groups' => $sidebarGroups, 'org' => $navOrg] = panel_nav($me);
// On a reseller's own host the panel carries the reseller's brand (app/ResellerPanel.php).
$brand = current_brand();
$notificationUnread = notification_unread_count((int)$me['id']);
try {
    $notificationPreview = notification_list((int)$me['id'], 0, 5);
} catch (Throwable) {
    $notificationPreview = [];
}
$creditLevel = profile_credit_level_for((int)$me['credit'], $navOrg ? (int)$navOrg['organization_id'] : 0);
$supportHref = isset($nav['tickets']) ? $nav['tickets'][0] : null;
$nowTehran = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
$todayLabel = JALALI_WEEKDAYS[((int)$nowTehran->format('w') + 1) % 7] . ' ' . jdate_long($nowTehran->format('Y-m-d'));
$userLabel = $me['full_name'] ?: $me['username'];
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($pageTitle ?? $brand['name']) ?> — <?= e($brand['name']) ?></title>
<link rel="icon" href="<?= e(asset_url('/assets/img/favicon.png')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/style.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/panel-layout-fixes.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/panel.css')) ?>">
<?php foreach (($extraStyles ?? []) as $extraStyle): ?><link rel="stylesheet" href="<?= e(asset_url((string)$extraStyle)) ?>">
<?php endforeach; ?>
<script src="<?= e(asset_url('/assets/js/panel.js')) ?>" defer></script>
<?= brand_color_style($brand) ?>
<?php /* Inside the Android app's web view the app has its own menu and top bar (docs/mobile-app.md). */
$inMobileApp = mobile_app_request(); ?>
<?= panel_theme_head($inMobileApp) ?>
<?php if ($inMobileApp): ?>
<style>
  .panel.in-app .sidebar, .panel.in-app .sidebar-backdrop, .panel.in-app .topbar, .panel.in-app .skip-link, .panel.in-app .page-title { display: none !important; }
  .panel.in-app .shell { padding: 0 !important; gap: 0 !important; }
  .panel.in-app .main { width: 100% !important; margin: 0 !important; }
  .panel.in-app .content { padding: 12px !important; }
</style>
<?php endif; ?>
</head>
<body class="panel<?= $inMobileApp ? ' in-app' : '' ?>">
<a class="skip-link" href="#main">پرش به محتوای اصلی</a>
<?php /* Phones only: the everyday pages that are open for this account, and the full menu. */
$bottomNav = array_filter([
    'dashboard' => ['/index.php', 'داشبورد'],
    'reports'   => isset($nav['reports']) ? [$nav['reports'][0], 'گزارش'] : null,
    'new_send'  => isset($nav['new_send']) ? [$nav['new_send'][0], 'ارسال'] : null,
    'contacts'  => isset($nav['contacts']) ? [$nav['contacts'][0], 'مخاطبین'] : null,
]); ?>
<?php if (!$inMobileApp): ?>
<nav class="bottom-nav" aria-label="دسترسی سریع">
  <?php foreach ($bottomNav as $key => [$href, $label]): ?>
  <a href="<?= e($href) ?>"<?= $key === 'new_send' ? ' class="is-main"' : '' ?><?= ($active ?? '') === $key ? ' aria-current="page"' : '' ?>><?= panel_icon($key === 'new_send' ? 'send' : $key) ?><span><?= $label ?></span></a>
  <?php endforeach; ?>
  <button type="button" data-open-menu aria-controls="sidebar"><?= panel_icon('menu') ?><span>منو</span></button>
</nav>
<?php endif; ?>
<div class="shell">
  <div class="sidebar-backdrop" id="sidebarBackdrop"></div>
  <aside class="sidebar" id="sidebar" aria-label="منوی پنل">
    <div class="sidebar-head">
    <a class="brand" href="/index.php">
      <?php if ($brand['logo'] !== ''): ?><img src="<?= e($brand['logo']) ?>" alt="<?= e($brand['name']) ?>"><?php else: ?><strong><?= e($brand['name']) ?></strong><?php endif; ?>
    </a>
    <button type="button" class="sidebar-close icon-button" id="sidebarClose" aria-label="بستن منو"><?= panel_icon('close') ?></button>
    </div>
    <div class="sidebar-workspace"><?= $me['role'] === 'admin' ? 'فضای مدیریت' : 'فضای کار شما' ?></div>
    <div class="nav-search" hidden>
      <?= panel_icon('search') ?>
      <label class="sr-only" for="navSearch">جست‌وجو در منوها</label>
      <input id="navSearch" type="search" placeholder="جست‌وجو در منوها…" autocomplete="off" aria-controls="panelNav">
    </div>
    <nav id="panelNav" aria-label="بخش‌های پنل">
      <?php foreach ($sidebarGroups as $groupId => [$groupLabel, $groupItems]): ?>
        <?php $groupActive = array_key_exists($active ?? '', $groupItems); ?>
        <details class="nav-group<?= $groupActive ? ' has-active' : '' ?>" data-group="<?= e($groupId) ?>"<?= $groupActive ? ' open' : '' ?>>
          <summary class="nav-label"><span class="nav-group-icon" aria-hidden="true"><?= panel_icon('group_' . $groupId) ?></span><span><?= e($groupLabel) ?></span><span class="nav-group-count" aria-hidden="true"><?= to_persian_digits((string)count($groupItems)) ?></span><span class="nav-chevron" aria-hidden="true"></span></summary>
          <div class="nav-group-items">
          <?php foreach ($groupItems as $key => [$href, $label, $icon]): ?>
            <a href="<?= $href ?>" class="nav-item<?= ($active ?? '') === $key ? ' is-active' : '' ?>"<?= ($active ?? '') === $key ? ' aria-current="page"' : '' ?>>
              <span class="nav-icon"><?= panel_icon($key) ?></span><span class="nav-text"><?= e($label) ?></span>
              <?php if ($key === 'notifications' && $notificationUnread > 0): ?><span class="badge badge-pending" style="margin-inline-start:auto"><?= to_persian_digits((string)min(99,$notificationUnread)) ?><?= $notificationUnread > 99 ? '+' : '' ?></span><?php endif; ?>
            </a>
          <?php endforeach; ?>
          </div>
        </details>
      <?php endforeach; ?>
    </nav>
    <p class="nav-search-empty" id="navSearchEmpty" hidden role="status">منویی پیدا نشد؛ عبارت دیگری بنویسید.</p>
    <div class="sidebar-foot">Datis Rayan Gostar Iranian v<?= e(app_version()) ?><?php if (app_env() !== 'production'): ?> · <?= e(strtoupper(app_env())) ?><?php endif; ?></div>
  </aside>

  <div class="main">
    <header class="topbar" data-scope="<?= (int)$me['id'] ?>">
      <div class="topbar-row">
        <button class="menu-toggle" type="button" id="menuToggle" aria-label="باز و بسته کردن منو" title="باز و بسته کردن منو" aria-controls="sidebar" aria-expanded="false">
          <span></span><span></span><span></span>
        </button>
        <div class="topbar-status">
          <div class="topbar-credit<?= $creditLevel !== '' ? ' is-' . $creditLevel : '' ?>" id="topbarCredit" title="<?= $creditLevel === 'low' ? 'اعتبار شما کم است' : 'اعتبار باقی‌مانده' ?>">
            <span class="topbar-credit-icon" aria-hidden="true"><?= panel_icon('wallet') ?></span>
            <span class="topbar-credit-amount">
              <span class="sr-only">اعتبار باقی‌مانده:</span>
              <strong id="topbarCreditValue"><?= to_persian_digits(number_format((int)$me['credit'])) ?></strong> <small>ریال</small>
              <span class="sr-only" id="topbarCreditLow"<?= $creditLevel === 'low' ? '' : ' hidden' ?>>(اعتبار کم است)</span>
            </span>
            <button type="button" class="topbar-mini" id="topbarCreditRefresh" title="به‌روزرسانی اعتبار" aria-label="به‌روزرسانی اعتبار" hidden><?= panel_icon('refresh') ?></button>
            <?php if (isset($nav['buy_credit'])): ?>
              <a class="topbar-mini topbar-mini-primary" href="<?= e($nav['buy_credit'][0]) ?>" title="خرید اعتبار" aria-label="خرید اعتبار"><?= panel_icon('plus') ?></a>
            <?php endif; ?>
          </div>
          <div class="topbar-clock" id="topbarClock" data-now="<?= $nowTehran->getTimestamp() * 1000 ?>">
            <span class="topbar-clock-icon" aria-hidden="true"><?= panel_icon('calendar') ?></span>
            <span id="topbarToday"><?= e($todayLabel) ?></span>
            <time class="topbar-time" id="topbarTime"><?= to_persian_digits($nowTehran->format('H:i:s')) ?></time>
          </div>
        </div>

        <?= panel_search_button() ?>

        <div class="topbar-actions">
          <?= panel_theme_button() ?>

          <details class="topbar-menu" id="bookmarksMenu" hidden>
            <summary class="icon-button" title="نشانک‌ها" aria-label="نشانک‌ها"><?= panel_icon('bookmark') ?></summary>
            <div class="topbar-pop">
              <div class="topbar-pop-head">
                <strong>نشانک‌ها</strong>
                <button type="button" class="btn btn-sm btn-ghost" id="bookmarkToggle" aria-pressed="false">نشانک کردن این صفحه</button>
              </div>
              <ul class="topbar-pop-list" id="bookmarkList"></ul>
              <p class="topbar-pop-empty" id="bookmarkEmpty">هنوز نشانکی ندارید. صفحه‌هایی را که زیاد سر می‌زنید نشانک کنید تا از اینجا سریع بازشان کنید.</p>
            </div>
          </details>

          <?php if ($supportHref !== null): ?>
            <a class="icon-button topbar-support" href="<?= e($supportHref) ?>" title="پشتیبانی" aria-label="پشتیبانی"><?= panel_icon('headset') ?></a>
          <?php endif; ?>

          <details class="topbar-menu" id="notificationsMenu">
            <summary class="icon-button notification-button" title="اعلان‌ها" aria-label="اعلان‌ها<?= $notificationUnread > 0 ? '، ' . to_persian_digits((string)$notificationUnread) . ' خوانده‌نشده' : '' ?>">
              <?= panel_icon('bell') ?><?php if ($notificationUnread > 0): ?><strong><?= to_persian_digits((string)min(99,$notificationUnread)) ?><?= $notificationUnread > 99 ? '+' : '' ?></strong><?php endif; ?>
            </summary>
            <div class="topbar-pop topbar-pop-wide">
              <div class="topbar-pop-head">
                <strong>اعلان‌ها</strong>
                <?php if ($notificationUnread > 0): ?>
                  <form method="post" action="/notifications.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="do" value="read_all">
                    <input type="hidden" name="back" value="<?= e((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
                    <button type="submit" class="btn btn-sm btn-ghost">خواندن همه</button>
                  </form>
                <?php endif; ?>
              </div>
              <?php if ($notificationPreview): ?>
                <ul class="topbar-pop-list">
                  <?php foreach ($notificationPreview as $note): ?>
                    <li>
                      <a class="topbar-note<?= $note['read_at'] ? '' : ' is-unread' ?>" href="<?= e((string)$note['action_url'] !== '' ? (string)$note['action_url'] : '/notifications.php') ?>">
                        <strong><?= e($note['title']) ?></strong>
                        <?php if ((string)$note['body'] !== ''): ?><span class="topbar-note-body"><?= e(mb_strimwidth((string)$note['body'], 0, 110, '…')) ?></span><?php endif; ?>
                        <span class="topbar-note-time"><?= jdate_from_utc((string)$note['created_at']) ?></span>
                      </a>
                    </li>
                  <?php endforeach; ?>
                </ul>
              <?php else: ?>
                <p class="topbar-pop-empty">هنوز اعلانی ندارید.</p>
              <?php endif; ?>
              <a class="topbar-pop-foot" href="/notifications.php">مشاهده‌ی همه‌ی اعلان‌ها ←</a>
            </div>
          </details>

          <details class="topbar-menu topbar-user" id="userMenu">
            <summary class="user-chip" title="حساب کاربری" aria-label="حساب کاربری: <?= e($userLabel) ?>">
              <span class="user-avatar" aria-hidden="true"><?= e(mb_substr($userLabel, 0, 1)) ?></span><span class="user-name"><?= e($userLabel) ?></span><span class="user-chevron" aria-hidden="true"><?= panel_icon('chevron-down') ?></span>
            </summary>
            <div class="topbar-pop topbar-pop-user">
              <dl class="topbar-user-info">
                <div><dt>نام کاربری</dt><dd class="ltr"><?= e($me['username']) ?></dd></div>
                <div><dt>ایمیل</dt><dd class="ltr"><?= e((string)($me['email'] ?? '') !== '' ? (string)$me['email'] : '—') ?></dd></div>
              </dl>
              <a class="topbar-pop-item" href="/profile.php"><?= panel_icon('user') ?><span>پروفایل کاربری</span></a>
              <a class="topbar-pop-item" href="/profile.php#security"><?= panel_icon('lock') ?><span>تغییر کلمه‌ی عبور</span></a>
              <a class="topbar-pop-item" id="accountSecurityShortcut" href="/account/security/"><?= panel_icon('shield') ?><span>امنیت حساب و MFA</span></a>
              <?php if ($navOrg): ?>
                <a class="topbar-pop-item" href="/profile.php#alerts"><?= panel_icon('bell') ?><span>هشدار اعتبار کم</span></a>
              <?php endif; ?>
              <?= panel_theme_switch() ?>

              <form method="post" action="/logout.php">
                <?= csrf_field() ?>
                <button type="submit" class="topbar-logout"><?= panel_icon('logout') ?><span>خروج از حساب</span></button>
              </form>
            </div>
          </details>
        </div>
      </div>

      <div class="page-tabs" id="pageTabs" hidden>
        <ul class="page-tabs-list" id="pageTabsList" aria-label="صفحه‌های باز"></ul>
        <details class="topbar-menu page-tabs-more">
          <summary class="icon-button" title="مدیریت تب‌ها" aria-label="مدیریت تب‌ها"><?= panel_icon('more') ?></summary>
          <div class="topbar-pop">
            <button type="button" class="topbar-pop-item" data-tabs-close="others"><?= panel_icon('close') ?><span>بستن سایر تب‌ها</span></button>
            <button type="button" class="topbar-pop-item" data-tabs-close="all"><?= panel_icon('close') ?><span>بستن همه‌ی تب‌ها</span></button>
          </div>
        </details>
        <template id="topbarIcons"><span data-icon="refresh"><?= panel_icon('refresh') ?></span><span data-icon="close"><?= panel_icon('close') ?></span></template>
      </div>
    </header>

    <main id="main" tabindex="-1" class="content content-<?= e($active ?? 'page') ?>">
      <h1 class="page-title"><?= e($pageTitle ?? '') ?></h1>
      <?php
      $impersonationBanner = is_impersonating() ? impersonation_banner_context() : null;
      ?>
      <?php if ($impersonationBanner): ?>
        <div class="flash flash-error" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between">
          <span>
            <strong>حالت پشتیبانی فعال است</strong> — شما در حال مشاهده حساب
            «<?= e(trim(($impersonationBanner['organization_name'] !== '' ? $impersonationBanner['organization_name'] . ' / ' : '') . $impersonationBanner['target_username'])) ?>»
            هستید. <?= $impersonationBanner['actor_is_admin'] ? 'همه‌ی امکانات پنل فعال است' : 'عملیات حساس غیرفعال است' ?> و این نشست ممیزی می‌شود.
            <span class="hint" style="display:inline">(<?= to_persian_digits((string)(int)ceil($impersonationBanner['expires_in'] / 60)) ?> دقیقه باقی‌مانده)</span>
          </span>
          <form method="post" action="/impersonate.php" style="margin:0">
            <?= csrf_field() ?>
            <input type="hidden" name="do" value="exit">
            <button type="submit" class="btn btn-sm btn-primary"><?= $impersonationBanner['actor_is_admin'] ? 'بازگشت به پنل مدیریت' : 'بازگشت به پنل خودم' ?></button>
          </form>
        </div>
      <?php endif; ?>
      <?php foreach (flashes() as $flashItem): ?>
        <div class="flash flash-<?= e($flashItem['type']) ?>" data-flash="<?= e($flashItem['type']) ?>"><span class="flash-text"><?= e($flashItem['msg']) ?></span></div>
      <?php endforeach; ?>
