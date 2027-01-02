<?php
/**
 * ELLSMS — Platform Admin -> alerts/incidents (issue #15).
 *
 * PLATFORM ADMIN ONLY, via require_admin() — same guard sms-gateways.php/queue-cancellation.php
 * use. Shows every open/acknowledged incident from the one shared incident model
 * (app/Alerting/AlertManager.php) any alert source in this codebase raises through, plus recent
 * resolved history for audit. The only mutation here is acknowledgement (stops repeat
 * notifications, leaves the incident open) -- there is no "delete"/"dismiss": an incident only
 * ever closes via AlertManager::recover(), called by whatever originally raised it once the
 * underlying condition actually clears.
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/Scheduler.php';
require_once __DIR__ . '/../app/DailyReport.php';
require_once __DIR__ . '/../app/LoginAlerts.php';
$me = require_admin();
$pageTitle = 'هشدارها';
$active = 'alerts';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');

    if ($do === 'acknowledge') {
        $incidentId = (int)($_POST['incident_id'] ?? 0);
        $ok = AlertManager::acknowledge($incidentId, (int)$me['id']);
        flash($ok ? 'success' : 'error', $ok ? "هشدار #{$incidentId} تأیید شد؛ دیگر تکرار نمی‌شود." : 'این هشدار قابل تأیید نیست (یافت نشد یا قبلاً تأیید/برطرف شده).');
    }

    // Admin-configurable repeat intervals + email recipient (issue #15's own acceptance criterion:
    // env-only configuration does not satisfy "admin configurable" -- this form writes the same
    // ellsms_settings keys AlertManager::repeatIntervalSeconds() / the email dispatch path read,
    // exactly the same precedence app/telegram.php's own admin-editable settings already use).
    if ($do === 'save_alert_settings') {
        $fields = ['ALERT_REPEAT_SECONDS_WARNING', 'ALERT_REPEAT_SECONDS_CRITICAL', 'ALERT_REPEAT_SECONDS_EMERGENCY'];
        $invalid = [];
        foreach ($fields as $field) {
            $raw = trim((string)($_POST[$field] ?? ''));
            if ($raw === '') {
                set_setting($field, '');
                continue;
            }
            if (!ctype_digit($raw)) {
                $invalid[] = $field;
                continue;
            }
            set_setting($field, $raw);
        }
        $recipient = trim((string)($_POST['alert_email_recipient'] ?? ''));
        if ($recipient !== '' && filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            $invalid[] = 'alert_email_recipient';
        } else {
            set_setting('alert_email_recipient', $recipient);
        }
        flash($invalid === [] ? 'success' : 'error', $invalid === []
            ? 'تنظیمات هشدار ذخیره شد.'
            : ('مقدار نامعتبر برای: ' . implode(', ', $invalid)));
    }
    // The admin's daily Telegram report (app/DailyReport.php): on/off and the chat it goes to.
    if ($do === 'save_daily_report') {
        $chat = trim((string)($_POST['daily_report_telegram_chat_id'] ?? ''));
        if ($chat !== '' && !preg_match('/^(-?\d{1,20}|@[A-Za-z0-9_]{4,64})$/', $chat)) {
            flash('error', 'شناسه‌ی گفت‌وگوی تلگرام باید عدد (گروه‌ها منفی) یا ‎@نام‌کانال باشد.');
        } else {
            set_setting('daily_report_enabled', !empty($_POST['daily_report_enabled']) ? '1' : '0');
            set_setting('daily_report_telegram_chat_id', $chat);
            audit((int)$me['id'], 'daily_report.settings', 'enabled=' . (!empty($_POST['daily_report_enabled']) ? '1' : '0') . ' chat=' . ($chat !== '' ? 'own' : 'contact'));
            flash('success', 'تنظیمات گزارش روزانه ذخیره شد.');
        }
    }
    // A Telegram message for every panel sign-in (app/LoginAlerts.php).
    if ($do === 'save_login_alerts') {
        $on = !empty($_POST['login_alerts_enabled']) ? '1' : '0';
        set_setting('login_alerts_enabled', $on);
        audit((int)$me['id'], 'login_alerts.settings', "enabled={$on}");
        flash('success', $on === '1' ? 'اعلان ورود روشن شد.' : 'اعلان ورود خاموش شد.');
    }
    // Sends yesterday's report now, as a test; the scheduled one still goes out at its own time.
    if ($do === 'send_daily_report') {
        $day = daily_report_day_for(new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')));
        $sent = daily_report_send($day);
        audit((int)$me['id'], 'daily_report.test_send', "day={$day} ok=" . ($sent['ok'] ? '1' : '0'));
        flash($sent['ok'] ? 'success' : 'error', $sent['ok'] ? 'گزارش دیروز به تلگرام فرستاده شد.' : 'ارسال گزارش انجام نشد: ' . $sent['message']);
    }
    // The low-credit alert every customer gets unless it has its own (app/LowCreditAlerts.php).
    if ($do === 'save_low_credit_default') {
        $ok = low_credit_default_save(
            !empty($_POST['low_credit_default_enabled']), (string)($_POST['low_credit_default_threshold'] ?? ''),
            !empty($_POST['low_credit_default_sms']), !empty($_POST['low_credit_default_email']), (int)$me['id'], $_POST
        );
        flash($ok ? 'success' : 'error', $ok ? 'حد پیش‌فرض هشدار اعتبار ذخیره شد.' : 'ذخیره نشد: حد هشدار باید بیشتر از صفر (ریال) باشد. فاصله‌ی هشدارها هم باید کمتر از حد باشد و بیش از ' . to_persian_digits((string)LOW_CREDIT_MAX_LEVELS) . ' هشدار نسازد، یا درصدی بین ' . to_persian_digits((string)LOW_CREDIT_MIN_STEP_PERCENT) . ' تا ۹۹ باشد.');
        redirect('/admin/alerts#low-credit');
    }
    redirect('/admin/alerts');
}

$active_incidents = AlertManager::activeIncidents();
$resolved = AlertManager::recentResolvedIncidents(30);

$severityFa = ['warning' => 'هشدار', 'critical' => 'بحرانی', 'emergency' => 'اضطراری'];
$severityColor = ['warning' => 'var(--warn)', 'critical' => 'var(--err)', 'emergency' => 'var(--err)'];
$statusFa = ['open' => 'باز', 'acknowledged' => 'تأییدشده', 'resolved' => 'برطرف‌شده'];
$currentRepeat = [
    'warning' => AlertManager::repeatIntervalSeconds(AlertManager::SEVERITY_WARNING),
    'critical' => AlertManager::repeatIntervalSeconds(AlertManager::SEVERITY_CRITICAL),
    'emergency' => AlertManager::repeatIntervalSeconds(AlertManager::SEVERITY_EMERGENCY),
];
$currentRecipient = (string)(setting('alert_email_recipient', env('ALERT_EMAIL_RECIPIENT', '')) ?? '');
$dailyReportChat = (string)(setting('daily_report_telegram_chat_id', '') ?? '');
$dailyReportLast = setting('daily_report_last_day');
// The preview is built only on request: it reads a whole day of sends and ledger rows.
$dailyReportPreview = !empty($_GET['daily_preview'])
    ? daily_report_format(daily_report_collect(daily_report_day_for(new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))), (string)(current_brand()['name'] ?? ''))
    : null;

$lowCreditDefault = low_credit_default();
$lowCreditModes = low_credit_mode_counts(db());
// Who the default covers and who is below it now, even while it is still switched off.
$lowCreditCovered = array_filter(low_credit_alert_candidates(db(), ['enabled' => true] + $lowCreditDefault), fn($r) => (int)$r['low_credit_use_default'] === 1);
$lowCreditBelow = array_filter($lowCreditCovered, fn($r) => (int)$r['balance'] < (int)$r['low_credit_threshold']);

require __DIR__ . '/../app/views/header.php';
?>

<div class="card">
  <h2>هشدارهای فعال</h2>
  <p class="muted">هر هشدار از یک منبع واحد (مثلاً قطعی ارائه‌دهنده) می‌آید و در صورت عدم تأیید، طبق فاصله‌ی زمانی هر سطح تکرار می‌شود. تأیید، تکرار را متوقف می‌کند اما هشدار باز می‌ماند تا شرایط واقعاً برطرف شود.</p>
  <div class="table-wrap"><table>
    <tr><th>سطح</th><th>عنوان</th><th>وضعیت</th><th>اولین بار</th><th>آخرین بار</th><th>تعداد تکرار</th><th></th></tr>
    <?php foreach ($active_incidents as $incident): ?>
    <tr>
      <td><strong style="color:<?= e($severityColor[$incident['severity']] ?? 'inherit') ?>"><?= e($severityFa[$incident['severity']] ?? $incident['severity']) ?></strong></td>
      <td><?= e($incident['title']) ?><div class="muted" style="font-size:.85em"><?= e($incident['message']) ?></div></td>
      <td><?= e($statusFa[$incident['status']] ?? $incident['status']) ?></td>
      <td class="ltr"><?= jdate($incident['first_fired_at']) ?></td>
      <td class="ltr"><?= jdate($incident['last_fired_at']) ?></td>
      <td class="ltr"><?= (int)$incident['fire_count'] ?></td>
      <td>
        <?php if ($incident['status'] === 'open'): ?>
        <form method="post" style="display:inline">
          <?= csrf_field() ?><input type="hidden" name="do" value="acknowledge">
          <input type="hidden" name="incident_id" value="<?= (int)$incident['id'] ?>">
          <button class="btn btn-primary" onclick="return confirm('این هشدار تأیید شود؟ دیگر یادآوری نمی‌شود تا زمانی که شرایط برطرف شود.')">تأیید</button>
        </form>
        <?php else: ?>
          <span class="muted">تأییدشده</span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if ($active_incidents === []): ?>
      <tr><td colspan="7" class="muted">در حال حاضر هشدار فعالی وجود ندارد.</td></tr>
    <?php endif; ?>
  </table></div>
</div>

<div class="card">
  <h2>تاریخچه‌ی هشدارهای برطرف‌شده</h2>
  <div class="table-wrap"><table>
    <tr><th>سطح</th><th>عنوان</th><th>اولین بار</th><th>برطرف‌شده در</th><th>تعداد تکرار</th></tr>
    <?php foreach ($resolved as $incident): ?>
    <tr>
      <td><?= e($severityFa[$incident['severity']] ?? $incident['severity']) ?></td>
      <td><?= e($incident['title']) ?></td>
      <td class="ltr"><?= jdate($incident['first_fired_at']) ?></td>
      <td class="ltr"><?= jdate($incident['resolved_at']) ?></td>
      <td class="ltr"><?= (int)$incident['fire_count'] ?></td>
    </tr>
    <?php endforeach; ?>
    <?php if ($resolved === []): ?>
      <tr><td colspan="5" class="muted">هنوز هشداری برطرف نشده است.</td></tr>
    <?php endif; ?>
  </table></div>
</div>

<div class="card">
  <h2>تنظیمات هشدار</h2>
  <p class="muted">فاصله‌ی تکرار یادآوری برای هر سطح (ثانیه) و آدرس ایمیل دریافت‌کننده‌ی هشدارها — بدون نیاز به تغییر کد یا دیپلوی مجدد.</p>
  <form method="post" class="toolbar">
    <?= csrf_field() ?><input type="hidden" name="do" value="save_alert_settings">
    <label>هشدار (پیش‌فرض ۱۸۰۰) <input type="number" name="ALERT_REPEAT_SECONDS_WARNING" min="0" value="<?= (int)$currentRepeat['warning'] ?>"></label>
    <label>بحرانی (پیش‌فرض ۳۰۰) <input type="number" name="ALERT_REPEAT_SECONDS_CRITICAL" min="0" value="<?= (int)$currentRepeat['critical'] ?>"></label>
    <label>اضطراری (پیش‌فرض ۱۲۰) <input type="number" name="ALERT_REPEAT_SECONDS_EMERGENCY" min="0" value="<?= (int)$currentRepeat['emergency'] ?>"></label>
    <label>ایمیل دریافت‌کننده <input type="email" name="alert_email_recipient" value="<?= e($currentRecipient) ?>" size="30"></label>
    <button class="btn btn-primary">ذخیره</button>
  </form>
</div>

<div class="card" id="low-credit">
  <h2>هشدار اعتبار کم مشتری‌ها</h2>
  <p class="muted">
    وقتی اعتبار یک مشتری از این حد کمتر شود به او خبر داده می‌شود. با «تکرار هشدار» می‌توانید تعیین کنید بعد از آن با هر چه‌قدر کاهش اعتبار یک هشدار دیگر برود؛ مثلاً زیر ۲۰ میلیون ریال، هر ۵ میلیون ریال یا هر ۲۵ درصد.
    پیامک هشدار از <a href="/admin/system-account">حساب پیامک سامانه</a> می‌رود و هزینه‌اش از اعتبار همان حساب کسر می‌شود، نه مشتری؛ تا وقتی آن حساب اعتبار نداشته باشد پیامک هشدار نمی‌رود (اعلان پنل و ایمیل می‌روند). در گزارش ارسال فقط مدیر آن را در زبانه‌ی «پیامک‌های سامانه» می‌بیند. هم‌زمان به گفت‌وگوی تلگرام هشدارها هم خبر داده می‌شود.
    این حد فقط برای مشتری‌هایی است که در <?= to_persian_digits((string)LOW_CREDIT_DEFAULT_ACTIVE_DAYS) ?> روز اخیر گردش اعتبار داشته‌اند. برای تعیین حد جدا برای هر مشتری (یا خاموش کردن آن)، در «کاربران» همان مشتری را باز کنید و به زبانه‌ی هشدار اعتبار بروید.
  </p>
  <p class="muted">
    مشتری‌ها: پیش‌فرض <strong><?= to_persian_digits((string)$lowCreditModes['default']) ?></strong>،
    آستانه‌ی اختصاصی <strong><?= to_persian_digits((string)$lowCreditModes['custom']) ?></strong>،
    خاموش <strong><?= to_persian_digits((string)$lowCreditModes['off']) ?></strong>.
    با حد ذخیره‌شده، الان <strong><?= to_persian_digits((string)count($lowCreditBelow)) ?></strong> مشتری از <?= to_persian_digits((string)count($lowCreditCovered)) ?> مشتری فعالِ پیش‌فرض زیر حد هستند<?= $lowCreditDefault['enabled'] ? '' : ' و با روشن کردن هشدار، پیام می‌گیرند' ?>.
  </p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="do" value="save_low_credit_default">
    <div class="form-grid">
    <label class="check span-full"><input type="checkbox" name="low_credit_default_enabled" value="1"<?= $lowCreditDefault['enabled'] ? ' checked' : '' ?>> هشدار پیش‌فرض روشن باشد</label>
    <label>حد پیش‌فرض (ریال) <input type="text" name="low_credit_default_threshold" class="ltr" inputmode="numeric" value="<?= $lowCreditDefault['threshold'] ?>"></label>
    <?php
    [$lcsPrefix, $lcsType, $lcsValue, $lcsDisabled, $lcsAttr] = ['low_credit_default_', $lowCreditDefault['step_type'], $lowCreditDefault['step_value'], '', ''];
    require __DIR__ . '/../app/views/low_credit_step_fields.php';
    ?>
    <label class="check"><input type="checkbox" name="low_credit_default_sms" value="1"<?= $lowCreditDefault['sms'] ? ' checked' : '' ?>> پیامک</label>
    <label class="check"><input type="checkbox" name="low_credit_default_email" value="1"<?= $lowCreditDefault['email'] ? ' checked' : '' ?>> ایمیل</label>
    </div>
    <div class="form-actions"><button class="btn btn-primary">ذخیره</button></div>
  </form>
</div>

<div class="card" id="login-alerts">
  <h2>اعلان ورود به پنل</h2>
  <p class="muted">هر بار کسی وارد پنل یا اپ موبایل شود، نام کاربری، IP و ساعت ورود حداکثر حدود یک دقیقه بعد به گفت‌وگوی تلگرام هشدارها فرستاده می‌شود.</p>
  <?php if (!telegram_configured()): ?>
    <div class="flash flash-error">ربات تلگرام تنظیم نشده است؛ توکن و شناسه‌ی گفت‌وگو را در «تنظیمات ← تماس با ما» وارد کنید.</div>
  <?php endif; ?>
  <form method="post" class="toolbar">
    <?= csrf_field() ?><input type="hidden" name="do" value="save_login_alerts">
    <label><input type="checkbox" name="login_alerts_enabled" value="1"<?= login_alerts_enabled() ? ' checked' : '' ?>> ارسال اعلان ورود</label>
    <button class="btn btn-primary">ذخیره</button>
  </form>
</div>

<div class="card" id="daily-report">
  <h2>گزارش روزانه‌ی تلگرام</h2>
  <p class="muted">
    هر روز ساعت <span class="ltr"><?= e(to_persian_digits(daily_report_time())) ?></span> (به وقت تهران) خلاصه‌ی روز قبل به تلگرام فرستاده می‌شود:
    تعداد پیام و پارت به تفکیک وضعیت، مبلغ کسرشده و برگشتی، خرید اعتبار، خطاها، مشتری‌های جدید و هشدارهای باز.
    اگر تلگرام در دسترس نباشد، هر ۱۰ دقیقه دوباره تلاش می‌شود. ساعت ارسال با متغیر <span class="ltr">DAILY_REPORT_AT</span> عوض می‌شود.
    <?php if ($dailyReportLast): ?>آخرین گزارش فرستاده‌شده: <strong><?= e(jdate($dailyReportLast, false)) ?></strong>.<?php endif; ?>
  </p>
  <?php if (!telegram_bot_token()): ?>
    <div class="flash flash-error">ربات تلگرام تنظیم نشده است؛ توکن ربات را در «تنظیمات ← تماس با ما» وارد کنید.</div>
  <?php endif; ?>
  <form method="post" class="toolbar">
    <?= csrf_field() ?><input type="hidden" name="do" value="save_daily_report">
    <label><input type="checkbox" name="daily_report_enabled" value="1"<?= daily_report_enabled() ? ' checked' : '' ?>> ارسال گزارش روزانه</label>
    <label>شناسه‌ی گفت‌وگوی تلگرام <input type="text" name="daily_report_telegram_chat_id" class="ltr" value="<?= e($dailyReportChat) ?>" placeholder="<?= e(telegram_chat_id() !== '' ? telegram_chat_id() : '-100…') ?>" size="22"></label>
    <span class="hint">خالی = همان گفت‌وگوی «تماس با ما»</span>
    <button class="btn btn-primary">ذخیره</button>
  </form>
  <div class="toolbar">
    <a class="btn" href="/admin/alerts?daily_preview=1#daily-report">پیش‌نمایش گزارش دیروز</a>
    <form method="post" style="display:inline">
      <?= csrf_field() ?><input type="hidden" name="do" value="send_daily_report">
      <button class="btn" onclick="return confirm('گزارش دیروز همین حالا به تلگرام فرستاده شود؟')">ارسال آزمایشی گزارش دیروز</button>
    </form>
  </div>
  <?php if ($dailyReportPreview !== null): ?>
    <pre class="daily-report-preview" dir="rtl" style="direction:rtl;unicode-bidi:plaintext;text-align:right;white-space:pre-wrap;line-height:1.9;padding:12px;border-radius:8px;background:var(--surface-2, rgba(127,127,127,.08));font-family:inherit"><?= e($dailyReportPreview) ?></pre>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/../app/views/footer.php'; ?>
