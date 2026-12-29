<?php
/**
 * ELLSMS — the state of every background service, scheduled job and infrastructure check
 * (public/system-status.php, docs/system-status.md).
 *
 * The services report themselves (app/Support/ServiceReporter.php); service_status_evaluate() decides
 * from those rows whether each one is up. The health watchdog runs the same evaluation every minute and
 * alerts on Telegram, so the page and the alerts can never disagree.
 */
declare(strict_types=1);

const SERVICE_STATUS_DEAD_SECONDS = 180;   // silent this long (or three intervals) with no live connection: down
const SERVICE_STATUS_CRASH_LOOP = 3;       // restarts without a clean stop, within ten minutes of each other
const SERVICE_STATUS_FAILING_PASSES = 5;   // the same pass failed this many times in a row
const SERVICE_STATUS_FIRST_REPORT_SECONDS = 600; // after an upgrade, before a service that never reported is missed

/**
 * Every container that runs this code in the background. 'busy': seconds one pass may take before the
 * service counts as stuck; 'replicas': the .env variable holding how many copies should run (default
 * none); 'queues': rows of the queue monitor it works on.
 */
function service_status_catalog(): array {
    return [
        'worker' => ['label' => 'ورکر اصلی', 'severity' => 'critical', 'busy' => 1800, 'queues' => ['direct', 'schedule', 'bulk', 'autoreply'],
            'does' => 'ارسال فوری، زمان‌بندی‌شده و انبوه، منشی پیامک، هشدار اعتبار کم و تسویه‌ها'],
        'api-dispatch-worker' => ['label' => 'دیسپچر API', 'severity' => 'critical', 'busy' => 300, 'replicas' => 'API_DISPATCH_REPLICAS', 'queues' => ['api'],
            'does' => 'ارسال پیام‌هایی که مشتری با API می‌فرستد'],
        'bulk-worker' => ['label' => 'ورکر کمکی انبوه', 'severity' => 'critical', 'busy' => 1800, 'replicas' => 'BULK_WORKER_REPLICAS', 'queues' => ['bulk'],
            'does' => 'سرعت بیشتر برای کمپین‌های بزرگ'],
        'scheduler' => ['label' => 'زمان‌بند', 'severity' => 'critical', 'busy' => 1800, 'queues' => [],
            'does' => 'اجرای جاب‌های دوره‌ای: بکاپ، تطبیق پرداخت، گزارش روزانه و…'],
        'import-worker' => ['label' => 'واردسازی فایل', 'severity' => 'critical', 'busy' => 3600, 'queues' => ['import'],
            'does' => 'بررسی و آماده‌سازی فایل‌های بزرگ'],
        'status-worker' => ['label' => 'وضعیت تحویل و دریافت', 'severity' => 'critical', 'busy' => 1800, 'queues' => [],
            'does' => 'گرفتن گزارش تحویل و پیامک‌های دریافتی از درگاه‌ها'],
        'webhook-worker' => ['label' => 'وب‌هوک مشتریان', 'severity' => 'warning', 'busy' => 1800, 'queues' => ['webhook'],
            'does' => 'فرستادن رویدادها به آدرس مشتری'],
        'number-forward-worker' => ['label' => 'فوروارد پیامک به URL', 'severity' => 'warning', 'busy' => 1800, 'queues' => ['forward'],
            'does' => 'فرستادن پیامک دریافتی به آدرس مشتری'],
        'ai-worker' => ['label' => 'منشی هوش مصنوعی', 'severity' => 'warning', 'busy' => 1800, 'queues' => [],
            'does' => 'پاسخ هوشمند به پیامک‌ها و پیام‌های تلگرام'],
        'bale-worker' => ['label' => 'ارسال Bale', 'severity' => 'warning', 'busy' => 600, 'queues' => [],
            'does' => 'ارسال پیام‌های صف درگاه‌های Bale'],
        'provider-health-checker' => ['label' => 'پایش سلامت درگاه‌ها', 'severity' => 'warning', 'busy' => 900, 'queues' => [],
            'does' => 'بررسی در دسترس بودن درگاه‌های پیامک'],
        'report-summary-worker' => ['label' => 'خلاصه‌ی گزارش‌ها', 'severity' => 'warning', 'busy' => 7200, 'queues' => [],
            'does' => 'آماده کردن عددهای گزارش‌ها و داشبورد'],
        'export-worker' => ['label' => 'خروجی گزارش', 'severity' => 'warning', 'busy' => 3600, 'queues' => [],
            'does' => 'ساخت فایل‌های خروجی گزارش'],
        'remote-db-worker' => ['label' => 'اتصال به دیتابیس مشتری', 'severity' => 'warning', 'busy' => 1800, 'queues' => [],
            'does' => 'خواندن و نوشتن پیام در دیتابیس مشتری‌ها'],
    ];
}

/** Persian names of the periodic passes inside the services (Metrics::time() names). */
function service_status_pass_label(string $name): string {
    return [
        'worker.pass.schedules' => 'ارسال‌های زمان‌بندی‌شده', 'worker.pass.direct_send_queue' => 'صف ارسال فوری',
        'worker.pass.autoreply' => 'منشی پیامک', 'worker.pass.bulk' => 'ارسال انبوه',
        'worker.pass.low_credit_alerts' => 'هشدار اعتبار کم مشتری‌ها', 'worker.pass.subscription_reminders' => 'یادآوری اشتراک',
        'worker.pass.reseller_profit' => 'سود نماینده‌ها', 'worker.pass.aimed_bulk' => 'ارسال هدفمند',
        'worker.pass.aimed_bulk_count' => 'شمارش ارسال هدفمند', 'worker.pass.telegram_settle' => 'تسویه‌ی تلگرام', 'worker.pass.whatsapp_settle' => 'تسویه‌ی واتس‌اپ',
        'worker.pass.regional_bulk' => 'ارسال منطقه‌ای', 'import_worker.pass' => 'بررسی و ورود فایل',
        'gateway.status_worker.pass' => 'گزارش تحویل', 'gateway.receive_worker.pass' => 'پیامک‌های دریافتی',
        'gateway.smpp_events.pass' => 'رویدادهای SMPP', 'webhook_worker.pass' => 'ارسال وب‌هوک',
        'number_forward_worker.pass' => 'فوروارد پیامک', 'ai_worker.pass' => 'پاسخ هوش مصنوعی', 'bale_worker.pass' => 'ارسال Bale',
        'provider_health.active_check.pass' => 'بررسی درگاه‌ها', 'remote_db_worker.pass' => 'دیتابیس مشتری‌ها',
        'report_export.run' => 'ساخت فایل خروجی', 'reports.summary_worker.pass' => 'خلاصه‌ی گزارش‌ها',
        'reports.dimension_summary_worker.pass' => 'خلاصه‌ی خط و درگاه', 'reports.send_dimension_log_worker.pass' => 'خلاصه‌ی ارسال‌ها',
        'reports.operator_report_worker.pass' => 'گزارش اپراتورها',
    ][$name] ?? $name;
}

/** How many copies of a service should run: null = switched off on purpose. */
function service_status_expected(string $name, array $def): ?int {
    $ignored = array_map('trim', explode(',', (string)env('HEALTH_WATCHDOG_IGNORED_SERVICES', '')));
    if (in_array($name, $ignored, true)) {
        return null;
    }
    if (!isset($def['replicas'])) {
        return 1;
    }
    $n = max(0, (int)env($def['replicas'], '0'));
    return $n > 0 ? $n : null;
}

/**
 * All reported rows with their ages, by service. Null when the migration has not run.
 *
 * @return ?array<string, list<array>>
 */
function service_status_rows(PDO $pdo): ?array {
    try {
        $rows = $pdo->query('SELECT *, TIMESTAMPDIFF(SECOND, seen_at, UTC_TIMESTAMP()) age, TIMESTAMPDIFF(SECOND, started_at, UTC_TIMESTAMP()) uptime,
                                    TIMESTAMPDIFF(SECOND, crash_at, UTC_TIMESTAMP()) crash_age, TIMESTAMPDIFF(SECOND, last_error_at, UTC_TIMESTAMP()) error_age
                             FROM ellsms_service_status ORDER BY seen_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        return null;
    }
    $out = [];
    foreach ($rows as $r) {
        $r['passes'] = json_decode((string)$r['passes'], true) ?: [];
        $r['connected'] = null;
        $out[(string)$r['service']][] = $r;
    }
    // A service in the middle of a long pass is silent but still holds its connection; a dead one does
    // not. Trusted only when a service known to be alive is in the list (a proxy hides the real ids).
    try {
        $live = array_flip(array_map('intval', $pdo->query('SELECT ID FROM information_schema.PROCESSLIST')->fetchAll(PDO::FETCH_COLUMN)));
    } catch (PDOException) {
        $live = [];
    }
    $trusted = false;
    foreach ($rows as $r) {
        $trusted = $trusted || ($r['conn_id'] !== null && (int)$r['age'] < 30 && $r['stopped_at'] === null && isset($live[(int)$r['conn_id']]));
    }
    if ($trusted) {
        foreach ($out as &$list) {
            foreach ($list as &$r) {
                $r['connected'] = $r['conn_id'] === null ? null : isset($live[(int)$r['conn_id']]);
            }
        }
        unset($list, $r);
    }
    return $out;
}

/** Pure: one copy's state — 'ok', 'busy' (in a long pass), 'stuck', 'stopped' or 'dead'. */
function service_status_instance_state(array $row, array $def): string {
    if ($row['stopped_at'] !== null) {
        return 'stopped';
    }
    $age = (int)$row['age'];
    if ($age <= max(SERVICE_STATUS_DEAD_SECONDS, 3 * (int)$row['interval_s'])) {
        return 'ok';
    }
    // Without an answer about the connection only the age is known; one that reports without keeping a
    // connection (conn_id null) never goes silent while it works.
    if ($row['connected'] === false || $row['conn_id'] === null) {
        return 'dead';
    }
    return $age > (int)$def['busy'] ? 'stuck' : 'busy';
}

/**
 * Pure: one service's state from its rows. state: 'ok', 'busy', 'warn', 'down', 'off' (not meant to
 * run) or 'unknown' (never reported yet).
 *
 * @param list<array> $rows newest first
 * @return array{state: string, severity: string, reason: string, alive: int, expected: ?int, instances: list<array>}
 */
function service_status_evaluate(array $def, array $rows, ?int $expected): array {
    foreach ($rows as &$r) {
        $r['state'] = service_status_instance_state($r, $def);
    }
    unset($r);
    $alive = array_values(array_filter($rows, static fn($r) => in_array($r['state'], ['ok', 'busy'], true)));
    $stuck = array_values(array_filter($rows, static fn($r) => $r['state'] === 'stuck'));
    $fa = static fn(int $n): string => to_persian_digits((string)$n);
    $out = static fn(string $state, string $severity, string $reason, array $show): array =>
        ['state' => $state, 'severity' => $severity, 'reason' => $reason, 'alive' => count($alive), 'expected' => $expected, 'instances' => $show];

    if ($expected === null && $alive === [] && $stuck === []) {
        return $out('off', '', 'در تنظیمات خاموش است', []);
    }
    $want = $expected ?? 0;
    if ($rows === []) {
        return $out('unknown', '', 'هنوز گزارشی نداده است', []);
    }
    if ($stuck !== []) {
        return $out($alive === [] ? 'down' : 'warn', $alive === [] ? $def['severity'] : 'warning',
            'گیر کرده است: یک کار ' . $fa((int)floor($stuck[0]['age'] / 60)) . ' دقیقه است که تمام نشده', array_merge($stuck, $alive));
    }
    if ($alive === []) {
        return $out('down', $def['severity'], 'متوقف است؛ آخرین گزارش ' . ((int)$rows[0]['age'] < 60 ? 'کمتر از یک دقیقه' : $fa((int)floor($rows[0]['age'] / 60)) . ' دقیقه') . ' پیش بود', [$rows[0]]);
    }
    foreach ($alive as $r) {
        if ((int)$r['crashes'] >= SERVICE_STATUS_CRASH_LOOP && $r['crash_age'] !== null && (int)$r['crash_age'] < 900) {
            return $out('warn', $def['severity'], 'پشت سر هم از کار می‌افتد و دوباره بالا می‌آید (' . $fa((int)$r['crashes']) . ' بار)', $alive);
        }
    }
    if (count($alive) < $want) {
        return $out('warn', 'warning', $fa(count($alive)) . ' نسخه از ' . $fa($want) . ' نسخه کار می‌کند', $alive);
    }
    foreach ($alive as $r) {
        foreach ($r['passes'] as $name => $p) {
            if ((int)($p['fails'] ?? 0) >= SERVICE_STATUS_FAILING_PASSES) {
                return $out('warn', $def['severity'], '«' . service_status_pass_label((string)$name) . '» ' . $fa((int)$p['fails']) . ' بار پشت سر هم خطا داده است', $alive);
            }
        }
        if ($r['detail'] === 'refused') {
            return $out('warn', $def['severity'], 'بالا است ولی کار نمی‌کند؛ تنظیم درگاه کامل نیست', $alive);
        }
    }
    $busy = array_filter($alive, static fn($r) => $r['state'] === 'busy');
    return $busy !== []
        ? $out('busy', '', 'مشغول یک کار طولانی است', $alive)
        : $out('ok', '', '', $alive);
}

/** @return ?array<string, array> every service's evaluation, by name; null without the migration */
function service_status_all(PDO $pdo): ?array {
    $rows = service_status_rows($pdo);
    if ($rows === null) {
        return null;
    }
    $out = [];
    foreach (service_status_catalog() as $name => $def) {
        $out[$name] = service_status_evaluate($def, $rows[$name] ?? [], service_status_expected($name, $def)) + ['def' => $def];
    }
    $out['tg-worker'] = service_status_heartbeat($pdo, 'tg-worker', 'ellsms_tg_worker_status', 'api_configured',
        ['label' => 'سرویس تلگرام', 'severity' => 'warning', 'busy' => 0, 'queues' => [], 'does' => 'ارسال و بررسی با اکانت‌های تلگرام']);
    $out['wa-worker'] = service_status_heartbeat($pdo, 'wa-worker', 'ellsms_wa_worker_status', 'crypto_ready',
        ['label' => 'سرویس واتس‌اپ', 'severity' => 'warning', 'busy' => 0, 'queues' => [], 'does' => 'ارسال با شماره‌های واتس‌اپ مشتریان']);
    return $out;
}

/**
 * A messenger worker that is not a PHP container and keeps its own heartbeat row (tg-worker, wa-worker).
 * $readyColumn says whether its credentials or key are set; until then it counts as not set up.
 */
function service_status_heartbeat(PDO $pdo, string $name, string $table, string $readyColumn, array $def): array {
    $out = ['state' => 'off', 'severity' => '', 'reason' => 'راه‌اندازی نشده است', 'alive' => 0, 'expected' => null, 'instances' => [], 'def' => $def];
    try {
        $row = $pdo->query("SELECT last_seen_at, {$readyColumn} AS ready FROM {$table} WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        return $out;
    }
    if (!$row || (int)$row['ready'] !== 1 || service_status_expected($name, $def) === null) {
        return $out;
    }
    $age = max(0, time() - (int)strtotime((string)$row['last_seen_at']));
    $up = $age <= SERVICE_STATUS_DEAD_SECONDS;
    $instance = ['instance' => $name, 'state' => $up ? 'ok' : 'dead', 'age' => $age, 'uptime' => null, 'memory_mb' => 0, 'code_rev' => '',
        'detail' => '', 'passes' => [], 'errors' => 0, 'last_error' => '', 'error_age' => null, 'crashes' => 0, 'crash_age' => null];
    return ['state' => $up ? 'ok' : 'down', 'severity' => $up ? '' : 'warning', 'expected' => 1, 'alive' => $up ? 1 : 0, 'instances' => [$instance],
        'reason' => $up ? '' : 'متوقف است؛ آخرین گزارش ' . to_persian_digits((string)intdiv($age, 60)) . ' دقیقه پیش بود'] + $out;
}

/**
 * The watchdog's checks, one per service that should run. $firstSeenAt: when these checks first ran, so
 * an upgrade gives every service time to report before a missing one is an alert.
 */
function service_status_checks(PDO $pdo, int $firstSeenAt, int $now): array {
    $results = [];
    foreach (service_status_all($pdo) ?? [] as $name => $s) {
        $title = 'سرویس «' . $s['def']['label'] . '»';
        if ($s['state'] === 'off') { // passing, so an alert raised before it was switched off is closed
            $results[] = health_watchdog_ok("service:{$name}", $title);
            continue;
        }
        if ($s['state'] === 'unknown') {
            if ($now - $firstSeenAt < SERVICE_STATUS_FIRST_REPORT_SECONDS) {
                continue;
            }
            $s = ['state' => 'down', 'severity' => $s['def']['severity'], 'reason' => 'هیچ گزارشی از آن نرسیده است'] + $s;
        }
        if ($s['severity'] === '') {
            $results[] = health_watchdog_ok("service:{$name}", $title);
            continue;
        }
        $error = '';
        foreach ($s['instances'] as $i) {
            if ($i['last_error'] !== '' && $i['error_age'] !== null && (int)$i['error_age'] < 3600) {
                $error = "\nآخرین خطا: " . mb_substr((string)$i['last_error'], 0, 300);
                break;
            }
        }
        $results[] = health_watchdog_fail("service:{$name}", $s['severity'], $title . ($s['state'] === 'down' ? ' کار نمی‌کند' : ' مشکل دارد'),
            $s['reason'] . ".\nکار آن: " . $s['def']['does'] . $error . "\nبررسی: docker compose ps {$name} و docker compose logs --tail=100 {$name}");
    }
    return $results;
}

/** Saves a watchdog pass for the page, and forgets checks and service copies that no longer exist. */
function service_status_save_checks(PDO $pdo, array $results): void {
    try {
        $st = $pdo->prepare('INSERT INTO ellsms_health_checks (check_key, ok, severity, title, detail, since, checked_at)
                             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                             ON DUPLICATE KEY UPDATE since = IF(ok = VALUES(ok), since, VALUES(since)), ok = VALUES(ok), severity = VALUES(severity),
                               title = VALUES(title), detail = VALUES(detail), checked_at = VALUES(checked_at)');
        foreach ($results as $r) {
            $st->execute([mb_substr((string)$r['key'], 0, 120), $r['ok'] ? 1 : 0, (string)($r['severity'] ?? ''),
                mb_substr((string)$r['title'], 0, 255), mb_substr((string)($r['detail'] ?? ''), 0, 2000)]);
        }
        $pdo->exec('DELETE FROM ellsms_health_checks WHERE checked_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
        $pdo->exec('DELETE FROM ellsms_service_status WHERE seen_at < UTC_TIMESTAMP() - INTERVAL 7 DAY');
    } catch (PDOException $e) {
        Logger::info('health_watchdog.checks_not_saved', ['message' => $e->getMessage()]);
    }
}

/** The saved checks, failing first. A check not repeated for ten minutes is 'stale'. */
function service_status_saved_checks(PDO $pdo): array {
    try {
        return $pdo->query("SELECT *, TIMESTAMPDIFF(SECOND, checked_at, UTC_TIMESTAMP()) age, TIMESTAMPDIFF(SECOND, since, UTC_TIMESTAMP()) lasted
                            FROM ellsms_health_checks WHERE check_key NOT LIKE 'service:%'
                            ORDER BY ok, FIELD(severity, 'emergency', 'critical', 'warning'), check_key")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        return [];
    }
}

/** Seconds since the watchdog last wrote its heartbeat; null when it never did. */
function service_status_watchdog_age(PDO $pdo): ?int {
    try {
        $beat = $pdo->query("SELECT beat_at FROM ellsms_health_heartbeat WHERE name = 'health-watchdog'")->fetchColumn();
    } catch (PDOException) {
        return null;
    }
    return $beat ? max(0, time() - (int)strtotime((string)$beat)) : null;
}

/**
 * Every scheduled job with its state: 'ok', 'running', 'failed', 'late' or 'never'.
 *
 * @return array<string, array>
 */
function service_status_jobs(DateTimeImmutable $now): array {
    $runs = scheduler_runs();
    $out = [];
    foreach (scheduler_jobs() as $name => $job) {
        $r = $runs[$name] ?? null;
        $last = isset($r['last_started_at']) ? new DateTimeImmutable((string)$r['last_started_at']) : null;
        $running = $r !== null && $r['last_exit_code'] === null;
        // Late: due, and still not started well after its time (jobs run one after another).
        $grace = isset($job['every']) ? max(1800, 3 * (int)$job['every']) : 6 * 3600;
        $late = $last !== null && !$running && scheduler_job_due($job, $last, $now->modify('-' . $grace . ' seconds'));
        $out[$name] = $job + ['run' => $r, 'state' => match (true) {
            $r === null || $last === null => 'never',
            $running && $now->getTimestamp() - $last->getTimestamp() > (int)$job['timeout'] + 300 => 'late', // cut off mid-run
            $running => 'running',
            (int)$r['last_exit_code'] !== 0 => 'failed',
            $late => 'late',
            default => 'ok',
        }];
    }
    return $out;
}
