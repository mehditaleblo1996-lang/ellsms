<?php
/**
 * Telegram user-account service — «تعرفه‌ی تلگرام» (platform admin): the default price of a text
 * message, a message with a file and a number check, and customers' own prices over them. The only
 * place these prices are edited; activation and limits are on /telegram-admin.php.
 */
require_once __DIR__ . '/../app/bootstrap.php';
$me = require_admin();
$pageTitle = 'تعرفه‌ی تلگرام';
$active = 'telegram_tariffs';
tg_require_user($me); // 503 until the service's migration is applied

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'defaults') {
        $r = tg_prices_from_input($_POST);
        if ($r['ok']) $r = tg_tariff_save_defaults($r['prices'], (int)$me['id']);
        flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'تعرفه‌ی پیش‌فرض ذخیره شد و برای ارسال‌ها و بررسی‌های جدید اعمال می‌شود.' : $r['error']);
        redirect('/telegram-tariffs.php');
    }
    if ($action === 'user' || $action === 'reset') {
        $ref = trim(from_persian_digits((string)($_POST['user_ref'] ?? '')));
        $targetId = $action === 'reset' ? (int)($_POST['user_id'] ?? 0) : (backend_find_user_id_by_username($ref) ?? (ctype_digit($ref) ? (int)$ref : 0));
        if ($targetId <= 0 || backend_find_user_by_id($targetId) === null) {
            flash('error', 'کاربری با این نام کاربری یا شناسه پیدا نشد.');
            redirect('/telegram-tariffs.php#users');
        }
        $r = $action === 'reset' ? ['ok' => true, 'prices' => array_fill_keys(array_keys(TG_PRICE_FIELDS), null)] : tg_prices_from_input($_POST);
        if (!$r['ok']) {
            flash('error', $r['error']);
            redirect('/telegram-tariffs.php?user=' . $targetId . '#users');
        }
        tg_tariff_save_user($targetId, $r['prices'], (int)$me['id']);
        $on = (int)(tg_user_settings_row($targetId)['enabled'] ?? 0) === 1;
        flash('success', ($action === 'reset' ? 'تعرفه‌ی کاربر به پیش‌فرض برگشت.' : 'تعرفه‌ی کاربر ذخیره شد.')
            . ($on ? '' : ' سرویس تلگرام هنوز برای این کاربر فعال نیست؛ آن را در «سرویس تلگرام» فعال کنید.'));
        redirect('/telegram-tariffs.php#users');
    }
    redirect('/telegram-tariffs.php');
}

$defaults = tg_defaults();
$editUserId = (int)($_GET['user'] ?? 0);
$editRow = $editUserId > 0 ? tg_user_settings_row($editUserId) : null;
$rows = tg_tariff_custom_rows();
$usernames = backend_usernames_by_ids(array_values(array_unique(array_merge([$editUserId], array_column($rows, 'user_id')))));
$editUsername = $editUserId > 0 ? ($usernames[$editUserId] ?? (string)$editUserId) : '';
$num = static fn(int $n): string => to_persian_digits(number_format($n));

require __DIR__ . '/../app/views/header.php';
?>
<?= tg_unavailable_banner($me) ?>
<div class="card">
  <h2>تعرفه‌ی پیش‌فرض</h2>
  <p class="hint">این قیمت‌ها برای همه‌ی مشتریانی است که تعرفه‌ی اختصاصی ندارند. هزینه فقط بابت پیام ارسال‌شده و شماره‌ی بررسی‌شده کسر می‌شود و ارسال مدیران سامانه رایگان است.
    تغییر قیمت فقط روی ارسال‌ها و بررسی‌های جدید اثر دارد؛ موارد ثبت‌شده با قیمت زمان ثبت حساب می‌شوند.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="defaults">
    <div class="toolbar">
      <?php foreach (TG_PRICE_FIELDS as $field => $label): ?>
        <label><?= e($label) ?> (ریال) <input type="number" min="0" max="<?= TG_PRICE_MAX ?>" name="<?= $field ?>" class="ltr" required value="<?= $defaults[$field] ?>"></label>
      <?php endforeach; ?>
    </div>
    <button class="btn btn-primary">ذخیره</button>
  </form>
</div>

<div class="card" style="margin-top:18px" id="users">
  <h2><?= $editUserId > 0 ? 'تعرفه‌ی اختصاصی ' . e($editUsername) : 'تعرفه‌ی اختصاصی مشتری' ?></h2>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="user">
    <div class="toolbar">
      <label>نام کاربری یا شناسه <input type="text" name="user_ref" class="ltr" required value="<?= e($editUsername) ?>"<?= $editUserId > 0 ? ' readonly' : '' ?>></label>
      <?php foreach (TG_PRICE_FIELDS as $field => $label): ?>
        <label><?= e($label) ?> (ریال) <input type="number" min="0" max="<?= TG_PRICE_MAX ?>" name="<?= $field ?>" class="ltr" placeholder="<?= $defaults[$field] ?>" value="<?= $editRow !== null && $editRow[$field] !== null ? (int)$editRow[$field] : '' ?>"></label>
      <?php endforeach; ?>
    </div>
    <p class="hint">هر فیلد خالی یعنی «همان پیش‌فرض». فعال بودن سرویس و سقف‌های مشتری در <a href="/telegram-admin.php">سرویس تلگرام</a> تنظیم می‌شود.</p>
    <button class="btn btn-primary">ذخیره</button>
    <?php if ($editUserId > 0): ?><a class="btn" href="/telegram-tariffs.php#users">کاربر دیگر</a><?php endif; ?>
  </form>
  <div class="table-wrap" style="margin-top:12px">
  <table>
    <tr><th>کاربر</th><th>سرویس</th><?php foreach (TG_PRICE_FIELDS as $label): ?><th><?= e($label) ?></th><?php endforeach; ?><th>آخرین تغییر</th><th></th></tr>
    <?php foreach ($rows as $u): ?>
      <tr>
        <td><?= e($usernames[(int)$u['user_id']] ?? (string)$u['user_id']) ?></td>
        <td><?= (int)$u['enabled'] === 1 ? '<span class="badge badge-active">فعال</span>' : '<span class="badge badge-off">غیرفعال</span>' ?></td>
        <?php foreach (array_keys(TG_PRICE_FIELDS) as $field): ?>
          <td class="num"><?= $u[$field] !== null ? $num((int)$u[$field]) : '<span class="muted">' . $num($defaults[$field]) . ' (پیش‌فرض)</span>' ?></td>
        <?php endforeach; ?>
        <td class="num"><?= $u['updated_at'] ? jdate((string)$u['updated_at']) : '—' ?></td>
        <td>
          <a class="btn btn-sm" href="/telegram-tariffs.php?user=<?= (int)$u['user_id'] ?>#users">ویرایش</a>
          <form method="post" style="display:inline" onsubmit="return confirm('تعرفه‌ی اختصاصی این کاربر حذف شود و قیمت پیش‌فرض اعمال شود؟');"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>"><button class="btn btn-sm btn-danger">بازگشت به پیش‌فرض</button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="7" class="empty">هیچ مشتری‌ای تعرفه‌ی اختصاصی ندارد؛ همه با تعرفه‌ی پیش‌فرض حساب می‌شوند.</td></tr><?php endif; ?>
  </table>
  </div>
</div>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
