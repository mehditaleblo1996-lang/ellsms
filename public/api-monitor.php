<?php
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/Observability/ApiMonitor.php';
$me = require_admin();
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $raw = $_POST['filters'] ?? '';
    $filters = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true) : null;
    if (!is_array($filters)) { http_response_code(400); exit; }
    $export = ($_POST['do'] ?? '') === 'csv';
    $private = ($filters['reveal'] ?? false) === true;
    foreach (['ip','ip_hash','organization_id','api_key_id','user_id','authenticated_user_id'] as $k) {
        $private = $private || !empty($filters[$k]);
    }
    if ($private || $export) {
        audit_mongo_event('api_monitor.private_query', ['admin_id' => (int)$me['id'], 'exact_ip_reveal' => ($filters['reveal'] ?? false) === true, 'private_filter' => $private, 'export' => $export], true);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $data = api_monitor_fetch($filters);
    header('X-Content-Type-Options: nosniff');
    if ($export && ($data['state'] ?? '') === 'ok' && ($data['top']['state'] ?? '') === 'ok') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="ellsms-api-monitor-60s.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['IP / network','IP pseudonym','Route','Method','Requests (60s)','429','5xx','Authenticated user filter'], ',', '"', '');
        foreach (array_slice($data['top']['by_ip_route'] ?? [], 0, 40) as $row) {
            $cells = array_map(static function ($val) {
                $v = (string)$val;
                return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
            }, [$row['ip_label'],$row['ip_hash'],$row['route'],$row['method'],$row['n'],$row['s429'],$row['s5'],$data['filter']['authenticated_user_id'] ?? '']);
            fputcsv($out, $cells, ',', '"', '');
        }
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
$pageTitle = 'مرکز پایش API'; $active = 'api_monitor';
$routes = json_decode(file_get_contents(__DIR__ . '/../ops/api-monitor/routes.json'), true) ?? [];
require __DIR__ . '/../app/views/header.php';
?>
<link rel="stylesheet" href="/assets/css/api-monitor.css">
<section class="am" id="am" data-csrf="<?= e(csrf_token()) ?>">
<div class="am-hero"><div><p class="am-eyebrow"><span class="am-dot"></span> ELLSMS / API OBSERVABILITY</p><h1>مرکز پایش API</h1><p>از درخواست لبه تا عملکرد سرویس، بدون فشار روی پایگاه داده پیامک.</p></div><div class="am-health"><span id="am-state" aria-live="polite">در حال اتصال...</span><b id="am-stamp">—</b><small>آخرین دریافت از لبه</small></div></div>
<div class="am-bar"><div class="am-actions"><button class="btn btn-primary" id="am-pause" type="button">توقف زنده</button><button class="btn" id="am-export" type="button">CSV · ۶۰ ثانیه</button></div><span id="am-note" role="status">داده زنده در حال دریافت است.</span></div>
<form id="am-filters" class="am-filters">
<label>بازه<select name="range"><option value="1h">۱ ساعت</option><option value="24h">۲۴ ساعت</option><option value="7d">۷ روز</option><option value="30d">۳۰ روز</option></select></label>
<label>مسیر<select name="route" dir="ltr"><option value="all">All routes</option><?php foreach (array_merge($routes,['/api/other']) as $r): ?><option><?= e($r) ?></option><?php endforeach; ?></select></label>
<label>متد<select name="method" dir="ltr"><option value="all">All</option><?php foreach(['GET','POST','PUT','PATCH','DELETE','HEAD','OPTIONS','OTHER'] as $m): ?><option><?= $m ?></option><?php endforeach; ?></select></label>
<label>وضعیت<select name="status" dir="ltr"><option value="all">All</option><?php foreach(['2xx','3xx','4xx','429','499','5xx','502','504'] as $st): ?><option><?= $st ?></option><?php endforeach; ?></select></label>
<button class="btn btn-primary" type="submit">اعمال فیلتر</button>
<details class="am-private"><summary>جستجوی پیشرفته و شناسه‌ها</summary><div class="am-filters"><label>IP دقیق<input name="ip" dir="ltr" autocomplete="off" placeholder="192.0.2.1"></label><label>نام مستعار IP<input name="ip_hash" dir="ltr" autocomplete="off" placeholder="20 hex"></label><label>شناسه سازمان<input name="organization_id" dir="ltr" inputmode="numeric"></label><label>شناسه داخلی کلید<input name="api_key_id" dir="ltr" inputmode="numeric"></label><label>شناسه کاربر احرازشده (legacy / موبایل)<input name="authenticated_user_id" dir="ltr" inputmode="numeric"></label><label>شناسه سازنده کلید<input name="user_id" dir="ltr" inputmode="numeric"></label><label class="am-check"><input name="reveal" type="checkbox">نمایش IP کامل (ثبت در ممیزی)</label></div><p>IP و شناسه‌ها فقط در بازه ۷ روزه، با دسترسی مدیر و ثبت ممیزی. سازندهٔ کلید لزوماً درخواست‌دهنده نیست. شناسه کاربر احرازشده فقط پس از احراز هویت معتبر legacy یا موبایل ثبت می‌شود؛ پیش از ارتقا یا در صورت نبود احراز هویت، ناشناخته است. فیلتر خصوصی به‌صورت دستی به‌روزرسانی می‌شود.</p></details>
</form>
<div class="am-kpis">
<?php foreach(['rps'=>'درخواست HTTP تکمیل‌شده / ثانیه','n'=>'کل درخواست‌های HTTP','s2'=>'HTTP · 2xx','s3'=>'تغییر مسیر · 3xx','s4'=>'خطای درخواست · 4xx','s429'=>'محدود شده · 429','s499'=>'قطع توسط کاربر · 499','s5'=>'خطای سرور · 5xx','s502'=>'Bad Gateway · 502','s504'=>'Timeout · 504','avg_ms'=>'میانگین زمان کل (ms)','avg_upstream_ms'=>'میانگین Upstream (ms)','p50'=>'P50 (ms)','p95'=>'P95 (ms)','p99'=>'P99 (ms)'] as $k=>$label): ?><div class="am-kpi" data-kind="<?= e($k) ?>"><span><?= e($label) ?></span><strong dir="ltr" data-kpi="<?= e($k) ?>">—</strong></div><?php endforeach; ?>
</div>
<p class="am-hint" id="am-coverage">پوشش: نامشخص. صدک‌ها برآورد کران بالای هیستوگرام هستند، نه زمان دقیق تک‌درخواست.</p>
<div class="am-charts">
<div class="am-card"><div class="am-card-head"><h2>نبض درخواست‌های HTTP تکمیل‌شده</h2><span>۶۰ ثانیه · بازه ۱ ثانیه</span></div><div class="am-legend"><i></i> کل <i></i> 429 <i></i> 5xx</div><svg id="am-live" viewBox="0 0 640 185" role="img" aria-label="نمودار درخواست‌های زنده"></svg></div>
<div class="am-card"><div class="am-card-head"><h2>روند ترافیک</h2><span id="am-period">سابقه</span></div><div class="am-legend"><i></i> کل <i></i> 429 <i></i> 5xx</div><svg id="am-history" viewBox="0 0 640 185" role="img" aria-label="نمودار سابقه ترافیک"></svg></div>
</div>
<div class="am-card am-collector"><h2>سلامت گردآورنده</h2><div class="am-health-grid"><?php foreach(['lag_seconds'=>'تأخیر (ثانیه)','pending'=>'در انتظار ثبت','gaps'=>'شکاف جمع‌آوری','dropped'=>'رکورد حذف‌شده','parse_errors'=>'خطای پردازش','expired'=>'منقضی شده','ingested'=>'ثبت شده','identity_unpersisted'=>'هویت ثبت‌نشده (بدون ارتقا)'] as $k=>$label): ?><div><span><?= e($label) ?></span><b dir="ltr" data-health="<?= e($k) ?>">—</b></div><?php endforeach; ?></div><p class="am-hint">وضعیت ناپایدار با خط فاصله مشخص می‌شود؛ صفر به معنای پوشش تأییدشده است، نه قطع اتصال.</p></div>
<div class="am-card"><div class="am-card-head"><h2>ترافیک زنده · IP و مسیر</h2><span>۴۰ ردیف برتر</span></div><div class="am-mode" role="group" aria-label="بازه جدول زنده"><button type="button" class="btn btn-primary" id="am-mode-second" aria-pressed="true">آخرین ثانیه کامل</button><button type="button" class="btn" id="am-mode-minute" aria-pressed="false">۶۰ ثانیه اخیر</button><span id="am-second-status" role="status">منتظر پوشش معتبر</span></div><div class="am-scroll" id="am-second-panel"><table class="am-table"><thead><tr><th>زمان (ثانیه)</th><th>IP / شبکه</th><th>مسیر</th><th>متد</th><th>تعداد / RPS</th><th>2xx</th><th>429</th><th>5xx</th><th>میانگین ms</th></tr></thead><tbody id="am-second"></tbody></table></div><div class="am-scroll" id="am-minute-panel" hidden><table class="am-table"><thead><tr><th>IP / شبکه</th><th>مسیر</th><th>متد</th><th>تعداد</th><th>RPS متوسط</th><th>429</th><th>5xx</th></tr></thead><tbody id="am-by_ip_route"></tbody></table></div></div>
<div class="am-tops">
<?php foreach(['routes'=>['مسیرهای پرترافیک',['مسیر','متد','درخواست','429','5xx']], 'ips'=>['مبدأهای پرترافیک',['IP / شبکه','نام مستعار','درخواست','429','5xx']], 'accounts'=>['سازمان و کلید',['سازمان','کلید','سازنده کلید','درخواست','429','5xx']], 'actors'=>['کاربران احرازشده',['شناسه کاربر','نوع احراز','سازمان','درخواست','429','5xx']]] as $k=>$def): ?><div class="am-card"><div class="am-card-head"><h2><?= e($def[0]) ?></h2><span>۱ ساعت اخیر</span></div><div class="am-scroll"><table class="am-table"><thead><tr><?php foreach($def[1] as $h): ?><th><?= e($h) ?></th><?php endforeach; ?></tr></thead><tbody id="am-<?= $k ?>"></tbody></table></div></div><?php endforeach; ?>
</div>
<div class="am-card" id="am-detail" hidden><div class="am-card-head"><h2>درخواست‌های اخیر فیلترشده</h2><span>حداکثر ۱۰۰ ردیف · UTC</span></div><div class="am-scroll"><table class="am-table"><thead><tr><th>زمان</th><th>مسیر</th><th>وضعیت</th><th>زمان کل ms</th><th>Upstream ms</th><th>IP</th><th>سازمان</th><th>کلید</th><th>کاربر احرازشده</th><th>نوع احراز</th></tr></thead><tbody id="am-events"></tbody></table></div></div>
<p class="am-hint">هر رخداد نماینده یک درخواست HTTP تکمیل‌شده در لبه است، نه تعداد پیامک یا وضعیت تحویل. تاریخچه تجمیعی ۹۰ روز · رخداد خام و IP حداکثر ۷ روز · اطلاعات بدنه، متن پیامک، شماره مخاطب و کلید API جمع‌آوری نمی‌شوند.</p>
</section>
<script src="/assets/js/api-monitor.js" defer></script>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
