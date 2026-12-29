<?php
/**
 * Platform admin -> «درگاه‌های Bale» (docs/bale-gateways.md): the gateways that carry copies of messages
 * to the Bale messenger — service address, token, senders, the approved file text messages carry, prices,
 * a connection check and a test send. Customers' own prices and gateway are on the «Bale» tab of
 * «تعرفه‌ی پیامک».
 *
 * The token is write-only: a blank field keeps the stored one, and it is never rendered back.
 */
require_once __DIR__ . '/../app/bootstrap.php';
$me = require_admin();
$pageTitle = 'درگاه‌های Bale';
$active = 'bale_gateways';

if (!balegw_ready()) {
    require __DIR__ . '/../app/views/header.php';
    echo '<div class="card"><p class="flash flash-error">جدول‌های درگاه Bale هنوز ساخته نشده‌اند: مایگریشن <span class="ltr">2027_01_10_bale_gateways.sql</span> را اجرا کنید (<span class="ltr">make db-migrations-apply</span>).</p></div>';
    require __DIR__ . '/../app/views/footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (impersonation_guard_post('gateway.config')) redirect('/bale-gateways.php');
    $do = (string)($_POST['do'] ?? '');
    $gid = (int)($_POST['gateway_id'] ?? 0);
    $g = balegw_get($gid);
    $back = '/bale-gateways.php' . ($gid > 0 ? '?edit=' . $gid : '');
    if ($do === 'save') {
        $r = balegw_save($_POST, (int)$me['id'], $gid > 0 ? $gid : null);
        if ($r['ok']) {
            flash('success', 'درگاه Bale ذخیره شد.');
            redirect('/bale-gateways.php?edit=' . $r['id']);
        }
        flash('error', $r['error']);
        $_SESSION['bale_gateway_form'] = array_diff_key($_POST, ['token' => 1, '_csrf' => 1]);
        redirect($gid > 0 ? $back : '/bale-gateways.php?new=1');
    }
    if ($g === null) {
        flash('error', 'درگاه پیدا نشد.');
        redirect('/bale-gateways.php');
    }
    switch ($do) {
        case 'test':
            $r = balegw_test($g, (int)$me['id']);
            flash($r['ok'] ? 'success' : 'error', $r['message']);
            break;
        case 'archive':
        case 'restore':
            balegw_set_archived($gid, $do === 'archive', (int)$me['id']);
            flash('success', $do === 'archive' ? 'درگاه بایگانی شد؛ پیام‌های در صف آن ناموفق می‌شوند و هزینه‌شان برمی‌گردد.' : 'درگاه از بایگانی خارج شد (برای استفاده دوباره فعالش کنید).');
            redirect('/bale-gateways.php');
        case 'upload':
            $r = balegw_file_upload($g, (string)($_POST['title'] ?? ''), $_FILES['file'] ?? []);
            if ($r['ok']) audit((int)$me['id'], 'bale_gateway.file_uploaded', "#{$gid} file={$r['id']}");
            flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'فایل با شناسه‌ی ' . $r['id'] . ' ثبت شد. برای تأیید آن با پشتیبانی سرویس‌دهنده تماس بگیرید.' : $r['error']);
            break;
        case 'use_file':
            $files = balegw_files($g);
            $states = array_column($files['files'], 'status', 'id');
            $fileId = (int)($_POST['file_id'] ?? 0);
            if (($states[$fileId] ?? 0) !== 2) {
                flash('error', $files['error'] ?? 'فقط فایل تأییدشده را می‌توان انتخاب کرد.');
                break;
            }
            db()->prepare('UPDATE ellsms_bale_gateways SET text_file_id = ? WHERE id = ?')->execute([$fileId, $gid]);
            audit((int)$me['id'], 'bale_gateway.text_file', "#{$gid} file={$fileId}");
            flash('success', 'این فایل همراه پیام‌های متنی ارسال می‌شود.');
            break;
        case 'delete_file':
            // The guide does not say whether the id goes in the query or the body: it is sent in both.
            $id = ['socialMediaFileId' => (int)($_POST['file_id'] ?? 0)];
            $r = balegw_call($g, 'DELETE', 'DeleteFile', ['query' => $id, 'json' => $id]);
            if ($r['ok'] && (int)$g['text_file_id'] === (int)$_POST['file_id']) db()->prepare('UPDATE ellsms_bale_gateways SET text_file_id = NULL WHERE id = ?')->execute([$gid]);
            if ($r['ok']) audit((int)$me['id'], 'bale_gateway.file_deleted', "#{$gid} file=" . (int)$_POST['file_id']);
            flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'فایل حذف شد.' : (string)$r['error']);
            break;
        case 'send_test':
            $kind = ($_POST['kind'] ?? '') === 'otp' ? 'otp' : 'text';
            $mobile = normalize_msisdn(from_persian_digits((string)($_POST['mobile'] ?? '')));
            $content = $kind === 'otp' ? balegw_code_normalize((string)($_POST['content'] ?? '')) : trim((string)($_POST['content'] ?? ''));
            $problem = balegw_problem($g, $kind);
            if ($problem !== null || $mobile === null || $content === null || $content === '') {
                flash('error', $problem ?? ($mobile === null ? 'شماره‌ی موبایل نامعتبر است.' : ($kind === 'otp' ? 'کد باید ۴ تا ۸ رقم باشد.' : 'متن پیام خالی است.')));
                break;
            }
            $call = balegw_message_call($g, ['kind' => $kind, 'content' => $content, 'destination' => $mobile]);
            $r = balegw_call($g, $call['method'], $call['path'], ['json' => $call['json']]);
            audit((int)$me['id'], 'bale_gateway.test_send', "#{$gid} {$kind} " . ($r['ok'] ? 'ok' : 'failed'));
            flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'سرویس‌دهنده پیام آزمایشی را پذیرفت (شناسه: ' . (balegw_provider_id($r['data']) ?? '—') . ').' : (string)$r['error']);
            break;
    }
    redirect($back);
}

$gateways = balegw_list();
$editing = balegw_get((int)($_GET['edit'] ?? 0));
$showForm = $editing !== null || isset($_GET['new']) || $gateways === [];
$form = $_SESSION['bale_gateway_form'] ?? null;
unset($_SESSION['bale_gateway_form']);
$fv = static fn(string $k, string $d = ''): string => (string)($form !== null ? ($form[$k] ?? '') : ($editing[$k] ?? $d));
$checked = static fn(string $k, bool $d = false): string => ($form !== null ? !empty($form[$k]) : ($editing !== null ? (int)$editing[$k] === 1 : $d)) ? ' checked' : '';
$tokenStored = $editing !== null && balegw_token_stored((int)$editing['id']);
// Read from the provider only when asked: a page view must not wait for it.
$files = $editing !== null && isset($_GET['files']) ? balegw_files($editing) : null;
$rial = static fn($v): string => $v === null ? '—' : to_persian_digits(number_format((int)$v));

require __DIR__ . '/../app/views/header.php';
?>
<div class="card">
  <h2>درگاه‌های Bale</h2>
  <p class="hint">
    از این درگاه‌ها نسخه‌ی پیام‌رسان Bale پیامک‌ها (تیک «به Bale هم ارسال شود» در صفحه‌های ارسال) و پیام‌های API مربوط به Bale می‌رود.
    درگاه «پیش‌فرض» برای همه‌ی مشتری‌هاست؛ درگاه و تعرفه‌ی اختصاصی هر مشتری در <a href="/sms-pricing.php?tab=bale">تعرفه‌ی پیامک › Bale</a> تعیین می‌شود
    و پیام‌ها در <a href="/bale-report.php">گزارش Bale</a> دیده می‌شوند.
  </p>
  <p class="hint">
    پیش‌نیاز پیشگام رایان: آی‌پی عمومی این سرور باید در <span class="ltr">sms.pishgamrayan.com</span> (کاربران ← آی‌پی‌های امن، با تیک «استفاده برای ساخت توکن») ثبت و تأیید شود،
    سپس در «تنظیمات ← توکن» توکنی با دسترسی «ارسال پیام» ساخته و تأیید شود. آی‌پی خارج از ایران و آی‌پی خصوصی پذیرفته نمی‌شود.
    <?php if (balegw_secret_key() === null): ?><br><b style="color:var(--danger,#b00)">SMS_GATEWAY_MASTER_KEY تنظیم نشده است؛ تا تنظیم نشود توکن ذخیره نمی‌شود.</b><?php endif; ?>
  </p>
  <div class="table-wrap">
  <table>
    <tr><th>شناسه</th><th>نام</th><th>کد تایید</th><th>پیام متنی</th><th>تعرفه (کد تایید / متنی)</th><th>آخرین بررسی اتصال</th><th></th></tr>
    <?php foreach ($gateways as $g): ?>
      <tr>
        <td class="ltr"><?= e($g['code']) ?></td>
        <td><?= e($g['name']) ?><?php if ((int)$g['is_default']): ?> <span class="badge badge-ok">پیش‌فرض</span><?php endif; ?></td>
        <?php foreach (['otp', 'text'] as $kind): $problem = balegw_problem($g, $kind); ?>
          <td><?= $problem === null ? '<span class="badge badge-ok">آماده</span>' : '<span class="muted">' . e($problem) . '</span>' ?></td>
        <?php endforeach; ?>
        <td class="num"><?= $rial($g['price_otp']) ?> / <?= $rial($g['price_text']) ?> ریال</td>
        <td><?php if ($g['last_test_at']): ?><?= (int)$g['last_test_ok'] ? '✓' : '✗' ?> <span class="muted"><?= jdate_from_utc((string)$g['last_test_at']) ?> — <?= e((string)$g['last_test_message']) ?></span><?php else: ?>—<?php endif; ?></td>
        <td style="white-space:nowrap">
          <a class="btn btn-sm" href="/bale-gateways.php?edit=<?= (int)$g['id'] ?>">ویرایش</a>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="gateway_id" value="<?= (int)$g['id'] ?>">
            <button class="btn btn-sm" name="do" value="test">بررسی اتصال</button>
            <?php if ($g['status'] === 'active'): ?>
              <button class="btn btn-sm btn-danger" name="do" value="archive" onclick="return confirm('درگاه بایگانی شود؟ پیام‌های در صف آن ارسال نمی‌شوند.')">بایگانی</button>
            <?php else: ?>
              <button class="btn btn-sm" name="do" value="restore">بازگردانی</button>
            <?php endif; ?>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$gateways): ?><tr><td colspan="7" class="empty">هنوز درگاه Bale تعریف نشده است.</td></tr><?php endif; ?>
  </table>
  </div>
  <?php if (!$showForm): ?><p><a class="btn btn-primary" href="/bale-gateways.php?new=1">افزودن درگاه Bale</a></p><?php endif; ?>
</div>

<?php if ($showForm): ?>
<div class="card" style="margin-top:18px">
  <h2><?= $editing ? 'ویرایش درگاه «' . e($editing['name']) . '»' : 'درگاه Bale جدید' ?></h2>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="save">
    <input type="hidden" name="gateway_id" value="<?= (int)($editing['id'] ?? 0) ?>">
    <div class="form-row">
      <label>نام <input type="text" name="name" required maxlength="120" value="<?= e($fv('name', 'Bale — پیشگام رایان')) ?>"></label>
      <label>شناسه (لاتین) <input type="text" name="code" class="ltr" <?= $editing ? 'disabled' : 'required' ?> pattern="[a-z0-9_]{2,40}" value="<?= e($editing['code'] ?? $fv('code', 'pishgam_bale')) ?>"></label>
      <label>سرویس‌دهنده <input type="text" value="پیشگام رایان" disabled></label>
    </div>
    <div class="form-row">
      <label>آدرس سرویس <input type="text" inputmode="url" name="base_url" class="ltr" value="<?= e($fv('base_url', BALEGW_PISHGAM_BASE_URL)) ?>"></label>
      <label>توکن (Authorization) <?= $tokenStored ? '<span class="muted">— ذخیره شده؛ خالی بگذارید تا تغییر نکند</span>' : '' ?>
        <input type="password" name="token" class="ltr" autocomplete="new-password" placeholder="<?= $tokenStored ? '••••••••' : '' ?>"></label>
    </div>
    <div class="form-row">
      <label>فرستنده‌ی کد تایید <input type="text" name="sender_otp" class="ltr" maxlength="60" placeholder="pishgamrayan-bale" value="<?= e($fv('sender_otp')) ?>"></label>
      <label>فرستنده‌ی پیام متنی <input type="text" name="sender_text" class="ltr" maxlength="60" placeholder="50003" value="<?= e($fv('sender_text')) ?>"></label>
      <label>شناسه‌ی فایل پیام متنی <input type="text" inputmode="numeric" name="text_file_id" class="ltr" value="<?= e($fv('text_file_id')) ?>"></label>
    </div>
    <p class="hint">پیشگام رایان هر پیام متنی Bale را فقط همراه یک فایل تأییدشده می‌پذیرد (مثلاً لوگوی شما). کد تایید فایل نمی‌خواهد. فرستنده‌های حساب را «بررسی اتصال» نشان می‌دهد.</p>
    <div class="form-row">
      <label>تعرفه‌ی هر کد تایید (ریال) <input type="text" inputmode="numeric" name="price_otp" class="ltr" value="<?= e($fv('price_otp')) ?>"></label>
      <label>تعرفه‌ی هر پیام متنی (ریال) <input type="text" inputmode="numeric" name="price_text" class="ltr" value="<?= e($fv('price_text')) ?>"></label>
      <label>سقف ارسال در ثانیه <input type="number" name="tps" class="ltr" min="1" max="200" value="<?= e($fv('tps', '10')) ?>"></label>
    </div>
    <p class="hint">هزینه به ازای هر گیرنده است، نه هر بخش پیامک. نوعی که تعرفه ندارد برای مشتری‌ها غیرفعال می‌ماند. مدیران سامانه هزینه‌ای نمی‌دهند.</p>
    <label class="check"><input type="checkbox" name="enabled" value="1"<?= $checked('enabled') ?>> فعال</label>
    <label class="check"><input type="checkbox" name="is_default" value="1"<?= $checked('is_default', $gateways === []) ?>> درگاه پیش‌فرض مشتری‌ها</label>
    <button class="btn btn-primary">ذخیره</button>
    <a class="btn" href="/bale-gateways.php">انصراف</a>
  </form>
</div>
<?php endif; ?>

<?php if ($editing !== null && $tokenStored): ?>
<div class="card" style="margin-top:18px" id="files">
  <h2>فایل‌های پیام متنی</h2>
  <?php if ($files === null): ?>
    <p><a class="btn" href="/bale-gateways.php?edit=<?= (int)$editing['id'] ?>&amp;files=1#files">دریافت فهرست فایل‌ها از سرویس‌دهنده</a></p>
  <?php elseif (!$files['ok']): ?>
    <div class="flash flash-error"><?= e((string)$files['error']) ?></div>
  <?php else: ?>
    <div class="table-wrap"><table>
      <tr><th>شناسه</th><th>عنوان</th><th>وضعیت</th><th></th></tr>
      <?php foreach ($files['files'] as $f): $current = (int)$editing['text_file_id'] === $f['id']; ?>
        <tr>
          <td class="ltr"><?= $f['id'] ?></td><td><?= e($f['title']) ?></td><td><?= e(BALEGW_FILE_STATES[$f['status']] ?? '—') ?></td>
          <td><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="gateway_id" value="<?= (int)$editing['id'] ?>"><input type="hidden" name="file_id" value="<?= $f['id'] ?>">
            <?php if ($current): ?><span class="badge badge-ok">در حال استفاده</span>
            <?php elseif ($f['status'] === 2): ?><button class="btn btn-sm" name="do" value="use_file">استفاده برای پیام متنی</button><?php endif; ?>
            <button class="btn btn-sm btn-danger" name="do" value="delete_file" onclick="return confirm('فایل از حساب سرویس‌دهنده حذف شود؟')">حذف</button>
          </form></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$files['files']): ?><tr><td colspan="4" class="empty">فایلی ثبت نشده است.</td></tr><?php endif; ?>
    </table></div>
  <?php endif; ?>
  <form method="post" enctype="multipart/form-data" class="toolbar">
    <?= csrf_field() ?><input type="hidden" name="gateway_id" value="<?= (int)$editing['id'] ?>">
    <label>عنوان <input type="text" name="title" required maxlength="100"></label>
    <label>فایل (<span class="ltr"><?= e(implode(', ', BALEGW_FILE_EXT)) ?></span>، تا ۱۰ مگابایت) <input type="file" name="file" required accept=".<?= e(implode(',.', BALEGW_FILE_EXT)) ?>"></label>
    <button class="btn" name="do" value="upload">بارگذاری</button>
  </form>
</div>

<div class="card" style="margin-top:18px">
  <h2>ارسال آزمایشی</h2>
  <p class="hint">یک پیام واقعی از حساب سرویس‌دهنده می‌فرستد (از اعتبار آن حساب کم می‌شود) و در گزارش ثبت نمی‌شود.</p>
  <form method="post" class="toolbar">
    <?= csrf_field() ?><input type="hidden" name="gateway_id" value="<?= (int)$editing['id'] ?>">
    <label>نوع <select name="kind"><?php foreach (BALEGW_KINDS as $k => $label): ?><option value="<?= $k ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
    <label>شماره <input type="text" name="mobile" class="ltr" required placeholder="0912…"></label>
    <label>کد یا متن <input type="text" name="content" required value="123456"></label>
    <button class="btn" name="do" value="send_test">ارسال آزمایشی</button>
  </form>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
