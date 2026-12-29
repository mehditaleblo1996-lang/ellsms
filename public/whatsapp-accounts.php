<?php
/**
 * WhatsApp service — link / unlink the customer's own WhatsApp numbers. The connection itself lives in the
 * wa-worker container (app/WhatsApp.php); this page creates a linking request and shows the QR codes the
 * worker writes to it until the phone scans one.
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/TotpMfa.php'; // totp_qr_svg_data_uri(): QR codes drawn locally
$me = require_login();
wa_require_user($me);
$pageTitle = 'شماره‌های واتس‌اپ';
$active = 'whatsapp';
$userId = (int)$me['id'];

// Polled by the page while linking. The QR changes every 20 seconds or so.
if (isset($_GET['link'], $_GET['poll'])) {
    $link = wa_link_find($userId, (int)$_GET['link']);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['state' => $link['state'] ?? 'missing', 'qr' => !empty($link['qr']) ? totp_qr_svg_data_uri((string)$link['qr']) : null]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $accountId = (int)($_POST['account_id'] ?? 0);
    if ($action === 'start') {
        $r = empty($_POST['consent']) ? ['ok' => false, 'error' => 'برای اتصال شماره باید شرایط استفاده را تأیید کنید.'] : wa_link_start($me);
        if ($r['ok']) redirect('/whatsapp-accounts.php?link=' . $r['id']);
        flash('error', $r['error']);
    } elseif ($action === 'cancel_link') {
        wa_link_cancel($userId, (int)($_POST['link_id'] ?? 0));
    } elseif ($action === 'disconnect') {
        if (wa_account_disconnect($userId, $accountId, $userId)) {
            flash('success', 'درخواست قطع اتصال ثبت شد؛ تا چند ثانیه‌ی دیگر این دستگاه از واتس‌اپ شما حذف و نشست آن پاک می‌شود.');
        }
    } elseif ($action === 'forget') {
        wa_account_forget($userId, $accountId, $userId);
    }
    redirect('/whatsapp-accounts.php');
}

$config = wa_user_config($me);
$accounts = wa_accounts_for_user($userId);
$link = isset($_GET['link']) ? wa_link_find($userId, (int)$_GET['link']) : null;
$linking = $link !== null && in_array($link['state'], ['requested', 'qr', 'pairing'], true);

require __DIR__ . '/../app/views/header.php';
?>
<?= wa_status_banner($me) ?>

<?php if ($link): ?>
<div class="card" id="linkCard" data-link="<?= (int)$link['id'] ?>" data-state="<?= e((string)$link['state']) ?>">
  <h2>اتصال شماره‌ی واتس‌اپ</h2>
  <?php if ($linking): ?>
    <div id="linkQr"<?= $link['state'] === 'qr' ? '' : ' hidden' ?>>
      <ol>
        <li>در گوشی، واتس‌اپ شماره‌ای را که می‌خواهید پیام‌ها از آن ارسال شود باز کنید.</li>
        <li>به <b>تنظیمات › دستگاه‌های متصل</b> (<span class="ltr">Settings › Linked devices</span>) بروید و <b>اتصال دستگاه</b> را بزنید.</li>
        <li>دوربین را روی این کد بگیرید.</li>
      </ol>
      <?php $qr = $link['state'] === 'qr' ? totp_qr_svg_data_uri((string)$link['qr']) : null; ?>
      <img id="linkQrImage" src="<?= e((string)$qr) ?>" alt="کد QR اتصال واتس‌اپ" width="280" height="280" style="background:#fff;padding:8px;border-radius:8px;max-width:100%;height:auto">
      <p class="hint">کد هر چند ثانیه خودکار عوض می‌شود. آن را برای کسی نفرستید.</p>
    </div>
    <p id="linkWait"<?= $link['state'] === 'qr' ? ' hidden' : '' ?>><span class="badge badge-processing">در حال انجام</span>
      <?= $link['state'] === 'pairing' ? 'کد اسکن شد؛ در حال اتصال…' : 'در حال آماده کردن کد QR…' ?></p>
    <form method="post" style="margin-top:12px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="cancel_link">
      <input type="hidden" name="link_id" value="<?= (int)$link['id'] ?>">
      <button class="btn btn-sm">انصراف</button>
    </form>
    <script>
    (function () {
      var card = document.getElementById('linkCard'), image = document.getElementById('linkQrImage');
      var id = card.getAttribute('data-link'), state = card.getAttribute('data-state');
      function poll() {
        fetch('/whatsapp/accounts?poll=1&link=' + encodeURIComponent(id), {credentials: 'same-origin'})
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (d.state === 'qr' && d.qr) {
              if (image.getAttribute('src') !== d.qr) image.src = d.qr;
              document.getElementById('linkQr').hidden = false;
              document.getElementById('linkWait').hidden = true;
              state = 'qr';
            } else if (d.state !== state) { location.reload(); return; }
            setTimeout(poll, 2000);
          })
          .catch(function () { setTimeout(poll, 4000); });
      }
      setTimeout(poll, 1000);
    })();
    </script>
  <?php elseif ($link['state'] === 'done'): ?>
    <div class="flash flash-success"><span class="flash-text">شماره با موفقیت متصل شد. از «<a href="/whatsapp-send.php">ارسال با واتس‌اپ</a>» یا با تیک «به واتس‌اپ گیرندگان هم بفرست» در ارسال پیامک استفاده کنید.</span></div>
  <?php else: ?>
    <div class="flash flash-error"><span class="flash-text"><?= $link['state'] === 'expired' ? 'مهلت این اتصال تمام شد یا لغو شد.' : 'اتصال ناموفق بود: ' . e((string)($link['error'] ?: 'خطای نامشخص')) ?></span></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="card"<?= $link ? ' style="margin-top:18px"' : '' ?>>
  <h2>شماره‌های متصل</h2>
  <p class="hint">
    سقف شما: <b><?= to_persian_digits((string)$config['max_accounts']) ?></b> شماره ·
    هر شماره روزانه حداکثر <b><?= to_persian_digits((string)$config['daily_send_limit']) ?></b> پیام ·
    فاصله‌ی بین دو پیام <b><?= to_persian_digits((string)$config['min_interval_seconds']) ?></b> ثانیه (کد تایید زودتر ارسال می‌شود).
  </p>
  <div class="table-wrap">
  <table>
    <tr><th>شماره</th><th>نام در واتس‌اپ</th><th>وضعیت</th><th>ارسال امروز</th><th>آخرین ارسال</th><th></th></tr>
    <?php foreach ($accounts as $a): $linked = in_array($a['status'], ['active', 'limited'], true); ?>
      <tr>
        <td class="msisdn ltr"><?= e('+' . $a['phone']) ?></td>
        <td><?= e((string)($a['display_name'] ?? '')) ?></td>
        <td>
          <?php if ((int)$a['logout_requested'] === 1): ?><span class="badge badge-processing">در حال قطع اتصال</span>
          <?php elseif ($a['status'] === 'active' && (int)$a['connected'] === 0): ?><span class="badge badge-processing">در حال اتصال</span>
          <?php else: ?><?= wa_status_badge((string)$a['status']) ?><?php endif; ?>
          <?php if ($a['status'] === 'limited' && $a['limited_until']): ?><div class="muted">تا <?= jdate((string)$a['limited_until']) ?></div><?php endif; ?>
          <?php if ($a['last_error']): ?><div class="muted"><?= e((string)$a['last_error']) ?></div><?php endif; ?>
        </td>
        <td class="num"><?= to_persian_digits((string)$a['sent_today']) ?> / <?= to_persian_digits((string)$config['daily_send_limit']) ?></td>
        <td class="num"><?= $a['last_action_at'] ? jdate((string)$a['last_action_at']) : '—' ?></td>
        <td>
          <?php if ($linked && (int)$a['logout_requested'] === 0): ?>
            <form method="post" onsubmit="return confirm('اتصال این شماره قطع شود؟ پیام‌های در صف آن ارسال نمی‌شوند.');">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="disconnect">
              <input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
              <button class="btn btn-sm btn-danger">قطع اتصال</button>
            </form>
          <?php elseif (!$linked): ?>
            <form method="post">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="forget">
              <input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
              <button class="btn btn-sm">حذف از فهرست</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$accounts): ?><tr><td colspan="6" class="empty">هنوز شماره‌ای متصل نشده است.</td></tr><?php endif; ?>
  </table>
  </div>
</div>

<?php if ($linking): // one at a time ?>
<?php elseif (count(wa_accounts_for_user($userId, true)) < $config['max_accounts']): ?>
<div class="card" style="margin-top:18px">
  <h2>اتصال شماره‌ی جدید</h2>
  <p>پیام‌ها از طرف شماره‌ی واتس‌اپ خودتان ارسال می‌شود. برای اتصال، یک کد QR را با واتس‌اپ گوشی اسکن می‌کنید؛ مثل واتس‌اپ وب.</p>
  <ul class="hint">
    <li>این سامانه به‌عنوان یک «دستگاه متصل» به واتس‌اپ شما اضافه می‌شود و فقط برای ارسال پیام و دیدن وضعیت تحویل و خواندن از آن استفاده می‌کند؛ گفتگوهای شما ذخیره یا نمایش داده نمی‌شود.</li>
    <li>نشست رمزنگاری‌شده نگه داشته می‌شود. هر وقت بخواهید با «قطع اتصال» در همین صفحه، یا از «دستگاه‌های متصل» در گوشی، آن را پایان دهید.</li>
    <li>گوشی لازم نیست همیشه روشن باشد، ولی اگر حدود دو هفته واتس‌اپ آن باز نشود، واتس‌اپ اتصال را قطع می‌کند.</li>
    <li><b>هشدار:</b> این روش اتصال رسمی واتس‌اپ برای کسب‌وکارها نیست. ارسال انبوه، تبلیغاتی یا به افرادی که شما را نمی‌شناسند ممکن است باعث مسدود شدن شماره‌ی شما شود. مسئولیت محتوا و گیرندگان با شماست؛ بهتر است شماره‌ی اصلی خود را وصل نکنید.</li>
  </ul>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="start">
    <p><label><input type="checkbox" name="consent" value="1" required> شرایط بالا را خواندم و می‌پذیرم.</label></p>
    <button class="btn btn-primary">نمایش کد QR</button>
  </form>
</div>
<?php else: ?>
<p class="hint" style="margin-top:12px">به سقف تعداد شماره‌ی مجاز رسیده‌اید؛ برای شماره‌ی بیشتر با پشتیبانی تماس بگیرید.</p>
<?php endif; ?>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
