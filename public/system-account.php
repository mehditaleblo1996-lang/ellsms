<?php
/**
 * ELLSMS — Platform Admin -> the system account («حساب پیامک سامانه»): the credit and the line of the
 * account that sends sign-in codes and low-credit alerts (app/SystemAccount.php, docs/system-account.md).
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/FinancialLog.php';
$me = require_admin();
$pageTitle = 'حساب پیامک سامانه';
$active = 'system_account';
const SYSTEM_ACCOUNT_PAGE = '/admin/system-account';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');

    if ($do === 'line') {
        $raw = trim(from_persian_digits((string)($_POST['line'] ?? '')));
        $line = normalize_originator($raw);
        if ($raw !== '' && $line === null) {
            flash('error', 'شماره‌ی خط معتبر نیست؛ فقط رقم وارد کنید.');
        } elseif ($line !== null && ($error = system_account_line_error($line)) !== null) {
            flash('error', $error);
        } else {
            set_setting('system_sms_originator', $line ?? '');
            audit((int)$me['id'], 'system_account.line', $line ?? 'default');
            flash('success', $line !== null ? "کد ورود و هشدار اعتبار از این پس از خط {$line} ارسال می‌شود." : 'خط جداگانه حذف شد؛ از خط پیش‌فرض سامانه ارسال می‌شود.');
        }
    }

    // Same rules as the credit dialog of /financial-log.php: a repeated submit changes the credit once.
    if ($do === 'credit') {
        $amount = (int)preg_replace('/\D/', '', from_persian_digits((string)($_POST['amount'] ?? '')));
        $direction = (string)($_POST['direction'] ?? '');
        $token = (string)($_POST['token'] ?? '');
        if ($amount <= 0 || $amount > 1_000_000_000_000 || !in_array($direction, ['in', 'out'], true) || !preg_match('/^[0-9a-f]{32}$/', $token)) {
            flash('error', 'مبلغ معتبر (ریال) وارد کنید و «افزایش» یا «کاهش» را انتخاب کنید.');
            redirect(SYSTEM_ACCOUNT_PAGE);
        }
        $signed = $direction === 'in' ? $amount : -$amount;
        $reason = mb_substr(trim((string)($_POST['reason'] ?? '')) ?: ($direction === 'in' ? 'شارژ حساب سامانه' : 'کاهش اعتبار حساب سامانه'), 0, 190);
        try {
            $adj = wallet_manual_adjustment(SYSTEM_ACCOUNT_ID, $signed, (int)$me['id'], $reason, 'credit_dialog:' . SYSTEM_ACCOUNT_ID . ':' . $token);
        } catch (Throwable $e) {
            Logger::error('system_account.credit_adjust_failed', ['error' => $e->getMessage()]);
            $adj = ['ok' => false];
        }
        if (empty($adj['ok'])) {
            flash('error', 'تغییر اعتبار انجام نشد؛ دوباره تلاش کنید.');
        } else {
            if (empty($adj['replayed'])) {
                audit((int)$me['id'], 'system_account.credit', ($signed >= 0 ? '+' : '') . $signed . ' — ' . $reason);
            }
            flash('success', ($direction === 'in' ? 'اعتبار افزایش یافت' : 'اعتبار کاهش یافت (تا صفر)') . '. اعتبار جدید: '
                . to_persian_digits(number_format(wallet_balance(SYSTEM_ACCOUNT_ID)['available'])) . ' ریال.');
        }
    }
    redirect(SYSTEM_ACCOUNT_PAGE);
}

$money = static fn(int $v): string => to_persian_digits(number_format($v));
$balance = wallet_balance(SYSTEM_ACCOUNT_ID);
$dedicated = normalize_originator((string)setting_fresh('system_sms_originator', ''));
$line = system_account_line();
$loginPrice = $line === null ? null : system_account_price($line, '989120000000', LOGIN_CODE_TEXT_PREFIX . "123456\n" . login_code_validity_text(), 'otp');
$alertPrice = $line === null ? null : system_account_price($line, '989120000000', low_credit_alert_text('', 1000000, 1000000), 'transactional');

$tehran = new DateTimeZone('Asia/Tehran');
$today = new DateTimeImmutable('now', $tehran);
[$jy, $jm] = gregorian_to_jalali((int)$today->format('Y'), (int)$today->format('n'), (int)$today->format('j'));
$monthStart = vsprintf('%04d-%02d-%02d', jalali_to_gregorian($jy, $jm, 1));
[$monthUtc] = local_day_range_to_utc($monthStart, $today->format('Y-m-d'));
$spend = system_account_spend($monthUtc);
$reportQuery = '/reports.php?' . http_build_query(['type' => 'system', 'from_y' => $jy, 'from_m' => $jm, 'from_d' => 1]);

[$ledgerWhere, $ledgerParams] = financial_log_where(financial_log_filters([], null), SYSTEM_ACCOUNT_ID);
$ledger = financial_log_rows($ledgerWhere, $ledgerParams, 15, 0);
$names = system_account_names(backend_usernames_by_ids(financial_log_user_ids($ledger)));
$ledgerUrl = '/financial-log.php?username=' . SYSTEM_ACCOUNT_USERNAME;

require __DIR__ . '/../app/views/header.php';
?>
<?php if ($line === null): ?>
  <div class="flash flash-error">هیچ خطی تعیین نشده است؛ کد ورود و پیامک هشدار اعتبار ارسال نمی‌شوند. در فرم «خط ارسال» یک خط وارد کنید.</div>
<?php elseif ($loginPrice === null || $alertPrice === null): ?>
  <div class="flash flash-error">برای این خط تعرفه‌ای پیدا نشد؛ تا وقتی تعرفه‌ی عمومی تعریف نشود کد ورود بدون کسر هزینه می‌رود و پیامک هشدار اعتبار ارسال نمی‌شود.</div>
<?php elseif ($balance['available'] < max($loginPrice, $alertPrice)): ?>
  <div class="flash flash-error"><strong>اعتبار این حساب کافی نیست.</strong> پیامک هشدار اعتبار به مشتری‌ها ارسال نمی‌شود (اعلان پنل و ایمیل می‌روند)؛ کد ورود همچنان، بدون کسر هزینه، ارسال می‌شود.</div>
<?php endif; ?>

<div class="grid grid-4 system-account-stats" style="margin-bottom:16px">
  <style>.panel .system-account-stats .stat-value { font-size: clamp(17px, 2vw, 28px) }</style>
  <div class="stat stat-accent"><div class="stat-label">اعتبار (ریال)</div><div class="stat-value"><?= $money($balance['available']) ?></div><?php if ($balance['reserved'] > 0): ?><div class="stat-meta">در رزرو: <?= $money($balance['reserved']) ?></div><?php endif; ?></div>
  <div class="stat"><div class="stat-label">خط ارسال</div><div class="stat-value ltr"><?= e($line ?? '—') ?></div><div class="stat-meta"><?= $dedicated !== null ? 'خط اختصاصی این حساب' : 'خط پیش‌فرض سامانه' ?></div></div>
  <div class="stat"><div class="stat-label">کد ورود، این ماه</div><div class="stat-value"><?= $money($spend['login_code']['amount']) ?></div><div class="stat-meta"><?= $money($spend['login_code']['count']) ?> پیامک · ریال</div></div>
  <div class="stat"><div class="stat-label">هشدار اعتبار، این ماه</div><div class="stat-value"><?= $money($spend['low_credit_alert']['amount']) ?></div><div class="stat-meta"><?= $money($spend['low_credit_alert']['count']) ?> پیامک · ریال</div></div>
</div>

<div class="card">
  <h2>حساب سامانه <span class="hint ltr"><?= e(SYSTEM_ACCOUNT_USERNAME) ?></span></h2>
  <p class="hint">کد ورود به پنل و هشدار اعتبار کم از این حساب (شناسه‌ی <?= to_persian_digits((string)SYSTEM_ACCOUNT_ID) ?>) ارسال و هزینه‌شان از اعتبار همین حساب کسر می‌شود، نه از مشتری. هزینه با تعرفه‌ی عمومی حساب می‌شود<?php if ($loginPrice !== null && $alertPrice !== null): ?>: هر کد ورود حدود <?= $money($loginPrice) ?> و هر هشدار حدود <?= $money($alertPrice) ?> ریال<?php endif; ?>.</p>
  <div class="toolbar" style="margin:0">
    <a class="btn btn-sm" href="<?= e($reportQuery) ?>">پیامک‌های سامانه در گزارش ارسال</a>
    <a class="btn btn-sm" href="<?= e($ledgerUrl) ?>">تاریخچه‌ی مالی این حساب</a>
  </div>
</div>

<div class="grid grid-2">
  <form method="post" class="card" data-credit="<?= $balance['available'] ?>">
    <h2>شارژ حساب</h2>
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="credit">
    <input type="hidden" name="token" value="<?= bin2hex(random_bytes(16)) ?>">
    <div class="credit-amount">
      <label>مبلغ (ریال)
        <input type="text" name="amount" inputmode="numeric" autocomplete="off" class="ltr" required>
      </label>
      <div class="credit-direction" role="radiogroup" aria-label="نوع تغییر">
        <label><input type="radio" name="direction" value="in" checked> افزایش</label>
        <label><input type="radio" name="direction" value="out"> کاهش</label>
      </div>
    </div>
    <label>توضیحات <input type="text" name="reason" maxlength="190" placeholder="مثلاً: شارژ ماهانه"></label>
    <button class="btn btn-primary">ثبت</button>
  </form>

  <form method="post" class="card">
    <h2>خط ارسال</h2>
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="line">
    <label>خط اختصاصی این حساب
      <input type="text" name="line" value="<?= e($dedicated ?? '') ?>" class="ltr" inputmode="numeric" maxlength="20" autocomplete="off" placeholder="<?= e(setting_fresh('default_originator', '') ?? '') ?>">
      <span class="hint">خالی = همان «خط ارسال‌کننده‌ی پیش‌فرض» در تنظیمات. خطی که اینجا تعیین شود به هیچ مشتری داده نمی‌شود.</span>
    </label>
    <button class="btn btn-primary">ذخیره‌ی خط</button>
  </form>
</div>

<div class="card">
  <h2>آخرین گردش‌های حساب</h2>
  <div class="table-wrap"><table data-cards>
    <thead><tr><th>تاریخ</th><th>نوع</th><th>مبلغ (ریال)</th><th>مانده بعد</th><th>شرح</th></tr></thead>
    <tbody>
    <?php foreach ($ledger as $r): $amount = (int)$r['amount']; ?>
      <tr>
        <td class="num"><?= e(jdate_from_utc((string)$r['created_at'])) ?></td>
        <td><span class="badge <?= $amount > 0 ? 'badge-ok' : ($amount < 0 ? 'badge-off' : '') ?>"><?= e(financial_log_row_label($r)) ?></span></td>
        <td class="num"><?= $amount < 0 ? '−' . $money(-$amount) : '+' . $money($amount) ?></td>
        <td class="num"><?= $money((int)$r['balance_after']) ?></td>
        <td><?= e(financial_log_description($r, $names)) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($ledger === []): ?><tr><td colspan="5" class="empty-cell">هنوز گردشی ثبت نشده است.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>
<?php require __DIR__ . '/../app/views/footer.php';
