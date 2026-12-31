<?php
/**
 * ELLSMS — infrastructure watchdog (docs/health-watchdog.md).
 *
 * A separate, always-on process (cron/health-watchdog.php --loop, the `health-watchdog` container)
 * that checks the things everything else silently depends on — the database (reachable, answering,
 * still writable, not out of connections, not logging «disk full»), disk space (this server's and,
 * through node-exporter, the database server's), the network (the app, smpp-bridge,
 * any extra host:port), whether the scheduler and the send queues are still moving, and the pressure
 * on the servers (CPU, memory, MySQL's running queries, API speed and errors) — and posts
 * a Telegram alert to the same chat as every other alert (telegram_chat_id) when one breaks, then a
 * ✅ recovery message when it is fixed.
 *
 * Deliberately NOT built on AlertManager: AlertManager keeps its incidents in MySQL and reads the
 * bot token from ellsms_settings, so it goes silent exactly when the database is the problem. The
 * watchdog keeps its incident state in memory (mirrored to storage/health-watchdog/state.json for
 * restarts), opens its own short-timeout database connection, remembers the last Telegram token and
 * chat it read from the settings (falling back to TELEGRAM_BOT_TOKEN / TELEGRAM_CHAT_ID), and posts
 * without reading the settings again (telegram_post_html()). A message Telegram did not take stays in
 * an outbox and is retried every pass, so an outage of the network itself is reported as soon as the network is back.
 *
 * The check functions return result rows; health_watchdog_evaluate() is the pure state machine that
 * turns them into messages (confirmation, repeat, escalation, recovery) and is what the unit tests
 * exercise.
 */

declare(strict_types=1);

require_once __DIR__ . '/TelegramCards.php';

require_once __DIR__ . '/ServiceStatus.php';
require_once __DIR__ . '/FileIntegrity.php';
require_once __DIR__ . '/ServerErrors.php';

const HEALTH_WATCHDOG_SEVERITIES = ['warning' => 1, 'critical' => 2, 'emergency' => 3];
const HEALTH_WATCHDOG_OUTBOX_MAX = 30;

/* ---------------------------------------------------------------- configuration */

function health_watchdog_env_int(string $key, int $default, int $min = 0): int {
    $raw = env($key, null);
    if ($raw === null || !preg_match('/^\d+$/', trim($raw))) {
        return $default;
    }
    return max($min, (int)$raw);
}

/** @return list<string> comma-separated env list, trimmed, empties dropped. */
function health_watchdog_env_list(string $key, string $default = ''): array {
    return array_values(array_filter(array_map('trim', explode(',', (string)env($key, $default))), static fn($v) => $v !== ''));
}

/**
 * `name=value` pairs from a comma-separated env var (HEALTH_WATCHDOG_TCP_TARGETS, ..._HTTP_TARGETS,
 * ..._NODE_EXPORTERS). A value without a name is named after itself.
 *
 * @return array<string,string>
 */
function health_watchdog_named_list(string $raw): array {
    $out = [];
    foreach (array_filter(array_map('trim', explode(',', $raw))) as $item) {
        $eq = strpos($item, '=');
        $name = $eq === false ? $item : trim(substr($item, 0, $eq));
        $value = $eq === false ? $item : trim(substr($item, $eq + 1));
        if ($name !== '' && $value !== '') {
            $out[$name] = $value;
        }
    }
    return $out;
}

function health_watchdog_config(): array {
    $warn = health_watchdog_env_int('HEALTH_WATCHDOG_DISK_WARN_PERCENT', 80, 1);
    $crit = health_watchdog_env_int('HEALTH_WATCHDOG_DISK_CRITICAL_PERCENT', 90, 1);
    return [
        'interval' => health_watchdog_env_int('HEALTH_WATCHDOG_INTERVAL_SECONDS', 60, 10),
        'confirm' => health_watchdog_env_int('HEALTH_WATCHDOG_CONFIRM_FAILURES', 2, 1),
        'disabled' => health_watchdog_env_list('HEALTH_WATCHDOG_DISABLED_CHECKS'),
        'repeat' => [
            'warning' => health_watchdog_env_int('ALERT_REPEAT_SECONDS_WARNING', 1800),
            'critical' => health_watchdog_env_int('ALERT_REPEAT_SECONDS_CRITICAL', 300),
            'emergency' => health_watchdog_env_int('ALERT_REPEAT_SECONDS_EMERGENCY', 120),
        ],
        'db_connect_timeout' => health_watchdog_env_int('HEALTH_WATCHDOG_DB_TIMEOUT_SECONDS', 5, 1),
        'db_slow_ms' => health_watchdog_env_int('HEALTH_WATCHDOG_DB_SLOW_MS', 2000, 1),
        'db_connections_warn' => health_watchdog_env_int('HEALTH_WATCHDOG_DB_CONNECTIONS_WARN_PERCENT', 80, 1),
        'db_connections_critical' => health_watchdog_env_int('HEALTH_WATCHDOG_DB_CONNECTIONS_CRITICAL_PERCENT', 95, 1),
        'disk_warn' => min($warn, $crit),
        'disk_critical' => max($warn, $crit),
        'disk_paths' => health_watchdog_named_list((string)env('HEALTH_WATCHDOG_DISK_PATHS', 'app=/var/www/html,server=/hostfs')),
        'node_exporters' => health_watchdog_named_list((string)env('HEALTH_WATCHDOG_NODE_EXPORTERS', '')),
        'tcp_targets' => health_watchdog_named_list((string)env('HEALTH_WATCHDOG_TCP_TARGETS', '')),
        'http_targets' => health_watchdog_named_list((string)env('HEALTH_WATCHDOG_HTTP_TARGETS', 'app=http://app/health,app2=http://app2/health,smpp-bridge=http://smpp-bridge:8090/health')),
        'network_timeout' => health_watchdog_env_int('HEALTH_WATCHDOG_NETWORK_TIMEOUT_SECONDS', 5, 1),
        'scheduler_stale_minutes' => health_watchdog_env_int('HEALTH_WATCHDOG_SCHEDULER_STALE_MINUTES', 10, 2),
        'queue_stale_minutes' => health_watchdog_env_int('HEALTH_WATCHDOG_QUEUE_STALE_MINUTES', 15, 1),
        'api_queue_stale_seconds' => health_watchdog_env_int('HEALTH_WATCHDOG_API_QUEUE_STALE_SECONDS', 120, 30),
        // Clock check: public NTP servers (first answer wins; empty = off) and the tolerated drift.
        'ntp_servers' => health_watchdog_env_list('HEALTH_WATCHDOG_NTP_SERVERS', 'pool.ntp.org,time.google.com,time.cloudflare.com'),
        'clock_warn_seconds' => health_watchdog_env_int('HEALTH_WATCHDOG_CLOCK_WARN_SECONDS', 2, 1),
        'clock_critical_seconds' => health_watchdog_env_int('HEALTH_WATCHDOG_CLOCK_CRITICAL_SECONDS', 30, 1),
        // Pressure («فشار»): load average per CPU core, memory in use, MySQL's running queries, the
        // app's answer time and the public API's average time / 5xx share since the last pass.
        'load_warn' => health_watchdog_env_int('HEALTH_WATCHDOG_LOAD_WARN_PERCENT', 90, 1),
        'load_critical' => health_watchdog_env_int('HEALTH_WATCHDOG_LOAD_CRITICAL_PERCENT', 200, 1),
        'memory_warn' => health_watchdog_env_int('HEALTH_WATCHDOG_MEMORY_WARN_PERCENT', 90, 1),
        'memory_critical' => health_watchdog_env_int('HEALTH_WATCHDOG_MEMORY_CRITICAL_PERCENT', 95, 1),
        'db_running_warn' => health_watchdog_env_int('HEALTH_WATCHDOG_DB_RUNNING_WARN', 40, 1),
        'db_running_critical' => health_watchdog_env_int('HEALTH_WATCHDOG_DB_RUNNING_CRITICAL', 100, 1),
        // One customer's API requests per minute above which the admin is told (0 = never).
        'traffic_warn' => health_watchdog_env_int('HEALTH_WATCHDOG_TRAFFIC_WARN_PER_MINUTE', 600),
        // One customer's message API calls as nginx saw them (docs/customer-latency-alerts.md); 0 ms = off.
        'customer_slow' => [
            'read_ms' => health_watchdog_env_int('HEALTH_WATCHDOG_CUSTOMER_READ_SLOW_MS', 1000),
            'send_ms' => health_watchdog_env_int('HEALTH_WATCHDOG_CUSTOMER_SEND_SLOW_MS', 3000),
            'percent' => min(100, health_watchdog_env_int('HEALTH_WATCHDOG_CUSTOMER_SLOW_PERCENT', 20, 1)),
            'min_slow' => health_watchdog_env_int('HEALTH_WATCHDOG_CUSTOMER_SLOW_MIN_REQUESTS', 5, 1),
            'window' => 300,
        ],
        'app_slow_ms' => health_watchdog_env_int('HEALTH_WATCHDOG_APP_SLOW_MS', 2000, 1),
        'api_slow_ms' => health_watchdog_env_int('HEALTH_WATCHDOG_API_SLOW_MS', 3000, 1),
        'api_error_warn' => health_watchdog_env_int('HEALTH_WATCHDOG_API_ERROR_WARN_PERCENT', 5, 1),
        'api_error_critical' => health_watchdog_env_int('HEALTH_WATCHDOG_API_ERROR_CRITICAL_PERCENT', 20, 1),
        // Fetch «دیدم» presses with getUpdates when the bot has no webhook (0 = never poll).
        'telegram_poll' => health_watchdog_env_int('HEALTH_WATCHDOG_TELEGRAM_POLL', 1) === 1,
        // At least this long between two summaries of 500 errors (docs/server-error-alerts.md).
        'server_errors_interval' => health_watchdog_env_int('SERVER_ERRORS_SUMMARY_SECONDS', 600, 60),
        'heartbeat_stale_minutes' => health_watchdog_env_int('HEALTH_WATCHDOG_HEARTBEAT_STALE_MINUTES', 10, 2),
    ];
}

function health_watchdog_storage_dir(): string {
    return (string)env('HEALTH_WATCHDOG_STATE_DIR', APP_ROOT . '/storage/health-watchdog');
}

/* ---------------------------------------------------------------- result rows */

/** A failing check. $key is stable (it is the incident's identity); $title is the Persian headline. */
function health_watchdog_fail(string $key, string $severity, string $title, string $detail): array {
    return ['key' => $key, 'ok' => false, 'severity' => $severity, 'title' => $title, 'detail' => $detail];
}

function health_watchdog_ok(string $key, string $title, string $detail = ''): array {
    return ['key' => $key, 'ok' => true, 'severity' => null, 'title' => $title, 'detail' => $detail];
}

/* ---------------------------------------------------------------- database */

/**
 * Opens a fresh connection with a short timeout (db() has none and caches its connection forever).
 * Throws PDOException.
 */
function health_watchdog_db_connect(int $timeout): PDO {
    $host = (string)env('BACKEND_DB_HOST', 'localhost');
    $port = (string)env('BACKEND_DB_PORT', '3306');
    $name = (string)env('BACKEND_DB_NAME', '');
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => $timeout,
    ];
    if ((env('BACKEND_DB_SSL_VERIFY', '0') ?? '0') === '1') {
        $options[Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
        if (($ca = (string)env('BACKEND_DB_SSL_CA', '')) !== '') {
            $options[Pdo\Mysql::ATTR_SSL_CA] = $ca;
        }
    } else {
        $options[Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = false;
    }
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", (string)env('BACKEND_DB_USER', ''), (string)env('BACKEND_DB_PASS', ''), $options);
    // A query must never hang the watchdog: MySQL 5.7+/MariaDB ignore the variable they do not know.
    foreach (['SET SESSION max_execution_time = 10000', 'SET SESSION max_statement_time = 10'] as $sql) {
        try { $pdo->exec($sql); } catch (Throwable) {}
    }
    return $pdo;
}

/**
 * What kind of database failure an error message is. 'disk_full' covers MySQL's 1114 (table is
 * full), 1021 (disk full), 3/28 (error writing / no space left) and InnoDB's own wording.
 */
function health_watchdog_db_error_kind(string $message): string {
    $m = strtolower($message);
    return match (true) {
        str_contains($m, 'no space left') || str_contains($m, 'disk full') || str_contains($m, 'disk is full')
            || (bool)preg_match('/\b(1114|1021)\b/', $m) || str_contains($m, 'is full') || str_contains($m, 'errcode: 28')
            || str_contains($m, 'error writing file') => 'disk_full',
        str_contains($m, 'read-only') || str_contains($m, 'read only') || (bool)preg_match('/\b(1290|1836)\b/', $m) => 'read_only',
        str_contains($m, 'too many connections') || (bool)preg_match('/\b1040\b/', $m) => 'too_many_connections',
        str_contains($m, 'access denied') || (bool)preg_match('/\b1045\b/', $m) => 'access_denied',
        str_contains($m, 'getaddrinfo') || str_contains($m, 'name or service not known') || str_contains($m, 'name resolution') => 'dns',
        str_contains($m, 'connection refused') => 'refused',
        str_contains($m, 'timed out') || str_contains($m, 'timeout') || str_contains($m, 'gone away') || str_contains($m, 'lost connection') => 'timeout',
        default => 'other',
    };
}

function health_watchdog_db_error_label(string $kind): string {
    return match ($kind) {
        'disk_full' => 'دیسک سرور دیتابیس پر است و MySQL نمی‌تواند بنویسد',
        'read_only' => 'دیتابیس فقط‌خواندنی (read-only) شده است',
        'too_many_connections' => 'ظرفیت اتصال‌های MySQL پر است (Too many connections)',
        'access_denied' => 'نام کاربری یا رمز دیتابیس پذیرفته نشد',
        'dns' => 'نام سرور دیتابیس پیدا نشد (DNS)',
        'refused' => 'سرور دیتابیس اتصال را رد کرد (MySQL بالا نیست یا پورت بسته است)',
        'timeout' => 'سرور دیتابیس در زمان مقرر پاسخ نداد (شبکه یا بار زیاد)',
        default => 'خطای دیتابیس',
    };
}

/** Plain TCP reachability, to tell "the network to the DB server is down" from "MySQL itself is". */
function health_watchdog_tcp_open(string $host, int $port, int $timeout): array {
    $started = microtime(true);
    $errno = 0;
    $errstr = '';
    $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
    $ms = (int)round((microtime(true) - $started) * 1000);
    if ($fp === false) {
        return [false, $ms, trim($errstr) !== '' ? trim($errstr) : "errno {$errno}"];
    }
    fclose($fp);
    return [true, $ms, ''];
}

/** Keeps passwords and long stack text out of a Telegram message. */
function health_watchdog_short_error(string $message): string {
    $message = preg_replace('/password[^\s,)]*\s*[:=]\s*\S+/i', 'password=***', $message) ?? $message;
    $message = trim(preg_replace('/\s+/', ' ', $message) ?? $message);
    return mb_substr($message, 0, 220);
}

/**
 * Every database check. Returns [results, ?PDO]: the connection is handed to the later checks
 * (settings, scheduler, queues) so a pass opens one connection, not five.
 *
 * @return array{0: list<array>, 1: ?PDO}
 */
function health_watchdog_check_database(array $cfg): array {
    $results = [];
    $host = (string)env('BACKEND_DB_HOST', 'localhost');
    $port = (int)env('BACKEND_DB_PORT', '3306');
    try {
        $pdo = health_watchdog_db_connect((int)$cfg['db_connect_timeout']);
    } catch (Throwable $e) {
        $kind = health_watchdog_db_error_kind($e->getMessage());
        $detail = health_watchdog_db_error_label($kind) . ".\nخطا: " . health_watchdog_short_error($e->getMessage());
        if (!in_array($kind, ['dns', 'access_denied'], true)) {
            [$tcpOk, , $tcpErr] = health_watchdog_tcp_open($host, $port, (int)$cfg['db_connect_timeout']);
            $detail .= $tcpOk
                ? "\nپورت {$port} سرور دیتابیس باز است؛ پس شبکه برقرار است و مشکل از خود MySQL است."
                : "\nپورت {$port} سرور دیتابیس هم در دسترس نیست ({$tcpErr}): مشکل شبکه یا خاموش بودن سرور دیتابیس.";
        }
        $severity = $kind === 'disk_full' ? 'emergency' : 'critical';
        $results[] = health_watchdog_fail('db_connect', $severity, 'اتصال به دیتابیس برقرار نیست', $detail);
        return [$results, null];
    }
    $results[] = health_watchdog_ok('db_connect', 'اتصال به دیتابیس');

    // Latency.
    $started = microtime(true);
    try {
        $pdo->query('SELECT 1')->fetchColumn();
        $ms = (int)round((microtime(true) - $started) * 1000);
        $results[] = $ms > (int)$cfg['db_slow_ms']
            ? health_watchdog_fail('db_latency', 'warning', 'دیتابیس کند پاسخ می‌دهد', "پاسخ یک کوئری ساده {$ms} میلی‌ثانیه طول کشید (حد: {$cfg['db_slow_ms']}).")
            : health_watchdog_ok('db_latency', 'سرعت پاسخ دیتابیس');
    } catch (Throwable $e) {
        $results[] = health_watchdog_fail('db_latency', 'critical', 'دیتابیس به کوئری پاسخ نمی‌دهد', health_watchdog_short_error($e->getMessage()));
    }

    // Write probe: the one check that sees a full disk on a database server we cannot log in to.
    try {
        $pdo->prepare('INSERT INTO ellsms_health_heartbeat (name, beat_at) VALUES (?, ?) ON DUPLICATE KEY UPDATE beat_at = VALUES(beat_at)')
            ->execute(['health-watchdog', date('Y-m-d H:i:s')]);
        $results[] = health_watchdog_ok('db_write', 'نوشتن در دیتابیس');
    } catch (Throwable $e) {
        if (str_contains($e->getMessage(), '42S02') || str_contains($e->getMessage(), "doesn't exist")) {
            Logger::warning('health_watchdog.heartbeat_table_missing', ['migration' => '2026_12_19_health_watchdog.sql']);
        } else {
            $kind = health_watchdog_db_error_kind($e->getMessage());
            $results[] = health_watchdog_fail('db_write', in_array($kind, ['disk_full', 'read_only'], true) ? 'emergency' : 'critical',
                'دیتابیس نمی‌تواند بنویسد', ($kind === 'other' ? 'نوشتن آزمایشی در دیتابیس شکست خورد' : health_watchdog_db_error_label($kind))
                . ".\nارسال پیامک، پرداخت و ثبت گزارش‌ها کار نمی‌کند.\nخطا: " . health_watchdog_short_error($e->getMessage()));
        }
    }

    // Connections in use vs max_connections.
    try {
        $connected = (int)($pdo->query("SHOW GLOBAL STATUS LIKE 'Threads_connected'")->fetch()['Value'] ?? 0);
        $max = (int)($pdo->query("SHOW VARIABLES LIKE 'max_connections'")->fetch()['Value'] ?? 0);
        if ($max > 0) {
            $pct = (int)floor($connected * 100 / $max);
            $sev = $pct >= (int)$cfg['db_connections_critical'] ? 'critical' : ($pct >= (int)$cfg['db_connections_warn'] ? 'warning' : null);
            $results[] = $sev !== null
                ? health_watchdog_fail('db_connections', $sev, 'اتصال‌های دیتابیس نزدیک سقف است', "{$connected} از {$max} اتصال در حال استفاده است ({$pct}٪).")
                : health_watchdog_ok('db_connections', 'تعداد اتصال‌های دیتابیس');
        }
    } catch (Throwable $e) {
        Logger::info('health_watchdog.db_connections_unavailable', ['message' => $e->getMessage()]);
    }

    // MySQL 8.0.22+: the server's own error log, readable over SQL when the user may read
    // performance_schema. Best effort — a missing privilege only means this check is skipped.
    try {
        $rows = $pdo->query("SELECT DATA FROM performance_schema.error_log
                              WHERE LOGGED >= NOW() - INTERVAL 10 MINUTE AND PRIO IN ('Error','Warning','System')
                                AND (DATA LIKE '%No space left%' OR DATA LIKE '%Disk is full%' OR DATA LIKE '%disk full%' OR DATA LIKE '%is full%')
                              ORDER BY LOGGED DESC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
        $results[] = $rows
            ? health_watchdog_fail('db_error_log', 'emergency', 'MySQL در لاگ خود «دیسک پر است» ثبت کرده', 'در ۱۰ دقیقه‌ی گذشته: ' . health_watchdog_short_error((string)$rows[0]))
            : health_watchdog_ok('db_error_log', 'لاگ خطای MySQL');
    } catch (Throwable) {
        // performance_schema.error_log absent (MySQL < 8.0.22, MariaDB) or not granted.
    }

    return [$results, $pdo];
}

/* ---------------------------------------------------------------- disk */

/** Severity for a used percentage, or null when it is below the warning line. */
function health_watchdog_disk_severity(float $usedPercent, array $cfg): ?string {
    if ($usedPercent >= (float)$cfg['disk_critical']) {
        return 'critical';
    }
    return $usedPercent >= (float)$cfg['disk_warn'] ? 'warning' : null;
}

function health_watchdog_bytes(float $bytes): string {
    foreach (['TB' => 1e12, 'GB' => 1e9, 'MB' => 1e6] as $unit => $size) {
        if ($bytes >= $size) {
            return round($bytes / $size, 1) . ' ' . $unit;
        }
    }
    return (int)$bytes . ' B';
}

function health_watchdog_disk_result(string $key, string $where, float $total, float $free, array $cfg): array {
    $used = $total > 0 ? ($total - $free) * 100 / $total : 0.0;
    $sev = health_watchdog_disk_severity($used, $cfg);
    $title = "فضای دیسک {$where}";
    if ($sev === null) {
        return health_watchdog_ok($key, $title);
    }
    $detail = sprintf("%d٪ پر است؛ فقط %s از %s آزاد مانده (هشدار از %d٪، بحرانی از %d٪).",
        (int)floor($used), health_watchdog_bytes($free), health_watchdog_bytes($total), $cfg['disk_warn'], $cfg['disk_critical']);
    return health_watchdog_fail($key, $sev, $title . ' رو به اتمام است', $detail);
}

/** This server's own disks: paths visible inside the container (the host root is mounted at /hostfs). */
function health_watchdog_check_local_disks(array $cfg): array {
    $results = [];
    foreach ($cfg['disk_paths'] as $name => $path) {
        if (!is_dir($path)) {
            continue; // /hostfs is optional
        }
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        if ($total === false || $free === false || $total <= 0) {
            continue;
        }
        $results[] = health_watchdog_disk_result("disk:{$name}", "سرور ELLSMS ({$name}: {$path})", (float)$total, (float)$free, $cfg);
    }
    return $results;
}

/**
 * node_filesystem_size_bytes / node_filesystem_avail_bytes per real mount point, from node-exporter's
 * text format. Pseudo and container filesystems are skipped.
 *
 * @return array<string, array{total: float, free: float, fstype: string}>
 */
function health_watchdog_parse_node_filesystems(string $metrics): array {
    $skipTypes = ['tmpfs', 'devtmpfs', 'overlay', 'squashfs', 'nsfs', 'ramfs', 'autofs', 'proc', 'sysfs', 'fuse.lxcfs', 'aufs'];
    $out = [];
    foreach (preg_split('/\R/', $metrics) ?: [] as $line) {
        if (!preg_match('/^node_filesystem_(size|avail)_bytes\{([^}]*)\}\s+([0-9.eE+-]+)/', $line, $m)) {
            continue;
        }
        preg_match_all('/(\w+)="((?:[^"\\\\]|\\\\.)*)"/', $m[2], $labels, PREG_SET_ORDER);
        $l = [];
        foreach ($labels as $pair) {
            $l[$pair[1]] = stripcslashes($pair[2]);
        }
        $mount = $l['mountpoint'] ?? '';
        $fstype = $l['fstype'] ?? '';
        if ($mount === '' || in_array($fstype, $skipTypes, true) || preg_match('#^/(run|var/lib/docker|snap|sys|proc|dev)(/|$)#', $mount)) {
            continue;
        }
        $out[$mount] ??= ['total' => 0.0, 'free' => 0.0, 'fstype' => $fstype];
        $out[$mount][$m[1] === 'size' ? 'total' : 'free'] = (float)$m[3];
    }
    return array_filter($out, static fn($fs) => $fs['total'] > 0);
}

/** Simple HTTP GET. @return array{status: int, body: string, error: string} */
function health_watchdog_http_get(string $url, int $timeout): array {
    if (isset($GLOBALS['__health_watchdog_http'])) {
        return ($GLOBALS['__health_watchdog_http'])($url, $timeout);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => $timeout, CURLOPT_TIMEOUT => $timeout * 2,
        CURLOPT_FOLLOWLOCATION => false]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    return ['status' => $status, 'body' => is_string($body) ? $body : '', 'error' => $error];
}

/**
 * Other servers' disks (the database server first of all), read from their node-exporter. Each
 * answer is left in $metrics (name => text) so the pressure checks need no second request.
 */
function health_watchdog_check_remote_disks(array $cfg, array &$metrics = []): array {
    $results = [];
    foreach ($cfg['node_exporters'] as $name => $url) {
        $r = health_watchdog_http_get($url, (int)$cfg['network_timeout']);
        if ($r['status'] !== 200) {
            $results[] = health_watchdog_fail("node_exporter:{$name}", 'critical', "سرور «{$name}» در دسترس نیست",
                "node-exporter روی {$url} پاسخ نداد (" . ($r['error'] !== '' ? health_watchdog_short_error($r['error']) : "HTTP {$r['status']}")
                . "). یا سرور/شبکه قطع است یا node-exporter روی آن متوقف شده؛ فضای دیسکش دیگر پایش نمی‌شود.");
            continue;
        }
        $results[] = health_watchdog_ok("node_exporter:{$name}", "دسترسی به سرور «{$name}»");
        $metrics[$name] = $r['body'];
        foreach (health_watchdog_parse_node_filesystems($r['body']) as $mount => $fs) {
            $results[] = health_watchdog_disk_result("disk:{$name}:{$mount}", "سرور «{$name}» ({$mount})", $fs['total'], $fs['free'], $cfg);
        }
    }
    return $results;
}

/* ---------------------------------------------------------------- network */

function health_watchdog_check_tcp_targets(array $cfg): array {
    $results = [];
    foreach ($cfg['tcp_targets'] as $name => $target) {
        if (!preg_match('/^(.+):(\d+)$/', $target, $m)) {
            continue;
        }
        [$ok, $ms, $err] = health_watchdog_tcp_open($m[1], (int)$m[2], (int)$cfg['network_timeout']);
        $results[] = $ok
            ? health_watchdog_ok("net:{$name}", "دسترسی به «{$name}»")
            : health_watchdog_fail("net:{$name}", 'critical', "«{$name}» در دسترس نیست", "اتصال TCP به {$target} برقرار نشد: " . health_watchdog_short_error($err));
    }
    return $results;
}

/** The app target's answer time is left in $appMs for the pressure checks. */
function health_watchdog_check_http_targets(array $cfg, ?int &$appMs = null): array {
    $results = [];
    foreach ($cfg['http_targets'] as $name => $url) {
        $started = microtime(true);
        $r = health_watchdog_http_get($url, (int)$cfg['network_timeout']);
        if ($name === 'app' && $r['status'] > 0) {
            $appMs = (int)round((microtime(true) - $started) * 1000);
        }
        // The app's /health answers 503 with its JSON when only the database is down: the app is
        // up, and the database already has its own alert.
        $alive = ($r['status'] >= 200 && $r['status'] < 300)
            || ($r['status'] === 503 && is_array($json = json_decode($r['body'], true)) && isset($json['checks']));
        $results[] = $alive
            ? health_watchdog_ok("http:{$name}", "سرویس «{$name}»")
            : health_watchdog_fail("http:{$name}", $name === 'app2' ? 'warning' : 'critical', "سرویس «{$name}» پاسخ نمی‌دهد",
                "{$url} → " . ($r['status'] === 0 ? health_watchdog_short_error($r['error']) : "HTTP {$r['status']}")
                . ($name === 'app' ? "\nپنل و API مشتری‌ها احتمالاً از دسترس خارج است." : '')
                . ($name === 'app2' ? "\nکانتینر دوم وب است؛ سایت با app کار می‌کند، ولی تا درست نشود دیپلوی و خرابی app قطعی دارد." : ''));
    }
    return $results;
}

/* ---------------------------------------------------------------- scheduler and queues */

function health_watchdog_check_workers(PDO $pdo, array $cfg): array {
    $results = [];
    try {
        $last = $pdo->query('SELECT MAX(last_started_at) FROM ellsms_scheduler_runs')->fetchColumn();
        if ($last !== false && $last !== null) {
            $age = time() - (int)strtotime((string)$last);
            $results[] = $age > (int)$cfg['scheduler_stale_minutes'] * 60
                ? health_watchdog_fail('scheduler', 'critical', 'زمان‌بند (scheduler) متوقف شده است',
                    'آخرین کار زمان‌بندی‌شده ' . (int)floor($age / 60) . " دقیقه پیش شروع شده؛ بکاپ، تطبیق پرداخت‌ها و کارهای دوره‌ای اجرا نمی‌شوند.\nبررسی: docker compose ps scheduler")
                : health_watchdog_ok('scheduler', 'زمان‌بند (scheduler)');
        }
    } catch (Throwable $e) {
        Logger::info('health_watchdog.scheduler_check_skipped', ['message' => $e->getMessage()]);
    }

    $queues = [
        // Only what the worker would actually claim now (run_bulk_send_pass()): items of a job that is
        // waiting to start or running — never the leftover 'pending' rows of a job that is already
        // done or cancelled, which nothing will ever send — and, for a gradual («ارسال تدریجی») job,
        // counted from when its next batch window opened, not from when the row was created.
        'queue:bulk' => ['صف ارسال انبوه', "SELECT MAX(TIMESTAMPDIFF(SECOND, GREATEST(IFNULL(i.next_attempt_at, i.created_at),
                                                  IFNULL(DATE_ADD(j.last_throttle_at, INTERVAL j.throttle_minutes MINUTE), '1970-01-01')), NOW()))
                                              FROM ellsms_bulk_jobs j
                                              JOIN ellsms_bulk_items i ON i.job_id = j.id AND i.status = 'pending'
                                              WHERE j.status IN ('pending', 'processing')
                                                AND IFNULL(i.next_attempt_at, i.created_at) <= NOW()"],
        'queue:schedule' => ['صف ارسال‌های زمان‌بندی‌شده', "SELECT TIMESTAMPDIFF(SECOND, MIN(IFNULL(next_attempt_at, run_at)), NOW()) FROM ellsms_schedule
                                              WHERE status = 'active' AND IFNULL(next_attempt_at, run_at) <= NOW()"],
    ];
    foreach ($queues as $key => [$label, $sql]) {
        try {
            $age = $pdo->query($sql)->fetchColumn();
            $age = $age === null || $age === false ? 0 : (int)$age;
            $results[] = $age > (int)$cfg['queue_stale_minutes'] * 60
                ? health_watchdog_fail($key, 'critical', "{$label} جلو نمی‌رود",
                    'قدیمی‌ترین مورد آماده‌ی ارسال ' . (int)floor($age / 60) . " دقیقه است که منتظر مانده؛ ورکر ارسال (worker) متوقف یا گیر کرده است.\nبررسی: docker compose ps worker و make jobs-status")
                : health_watchdog_ok($key, $label);
        } catch (Throwable $e) {
            Logger::info('health_watchdog.queue_check_skipped', ['queue' => $key, 'message' => $e->getMessage()]);
        }
    }
    try {
        $results = array_merge($results, health_watchdog_check_api_queue($pdo, $cfg));
    } catch (Throwable $e) {
        Logger::info('health_watchdog.queue_check_skipped', ['queue' => 'queue:api', 'message' => $e->getMessage()]);
    }
    return $results;
}

/**
 * The POST /messages queue (docs/api-async-send.fa.md). The customer was already told «ارسال شد», so a
 * queue that stops is announced within minutes; so are messages whose outcome the gateway never told.
 */
function health_watchdog_check_api_queue(PDO $pdo, array $cfg): array {
    // available_at: when a waiting job became due, or when a claimed one's lease ran out.
    $q = $pdo->query("SELECT COUNT(*) jobs, TIMESTAMPDIFF(SECOND, MIN(available_at), UTC_TIMESTAMP()) age FROM ellsms_api_dispatch
                      WHERE phase IN ('ready','claimed','sending','received') AND available_at <= UTC_TIMESTAMP()")->fetch();
    $age = (int)($q['age'] ?? 0);
    if ($age > (int)$cfg['api_queue_stale_seconds']) {
        $moving = (int)$pdo->query("SELECT EXISTS (SELECT 1 FROM ellsms_api_dispatch
                                    WHERE phase IN ('claimed','sending') AND available_at > UTC_TIMESTAMP())")->fetchColumn() === 1;
        $results[] = health_watchdog_fail('queue:api', 'critical', $moving ? 'صف ارسال API عقب افتاده است' : 'صف ارسال API جلو نمی‌رود',
            (int)$q['jobs'] . ' درخواست منتظر است و قدیمی‌ترین آن‌ها ' . (int)floor($age / 60) . " دقیقه مانده؛ مشتری برای این پیام‌ها پاسخ «ارسال شد» گرفته است.\n"
            . ($moving ? 'ورکر کار می‌کند ولی نمی‌رسد: سرعت درگاه یا کارت «سرعت ارسال صف API» در صفحه‌ی درگاه را بررسی کنید.'
                       : 'بررسی: docker compose ps api-dispatch-worker و docker compose logs --tail=100 api-dispatch-worker'));
    } else {
        $results[] = health_watchdog_ok('queue:api', 'صف ارسال API');
    }
    $unknown = (int)$pdo->query("SELECT COUNT(*) FROM ellsms_api_dispatch
                                 WHERE phase = 'review' AND finished_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY")->fetchColumn();
    $results[] = $unknown > 0
        ? health_watchdog_fail('api_unknown', 'warning', 'نتیجه‌ی بعضی پیام‌های API نامشخص است',
            "در ۲۴ ساعت گذشته درگاه برای {$unknown} درخواست پاسخ روشنی نداد (قطعی یا خطای ۵xx). مبلغ آن‌ها از مشتری کسر شده و دوباره ارسال نمی‌شوند.\n"
            . 'اگر درگاه تأیید کرد که پیامی ارسال نشده، با دستور تطبیق (docs/api-async-send.fa.md) مبلغ را برگردانید.')
        : health_watchdog_ok('api_unknown', 'نتیجه‌ی پیام‌های API');
    return $results;
}

/* ---------------------------------------------------------------- clock */

/** This server's clock minus the NTP server's, in seconds; null when it did not answer (SNTP, RFC 4330). */
function health_watchdog_ntp_offset(string $server, int $timeout): ?float {
    [$host, $port] = array_pad(explode(':', $server, 2), 2, '123');
    $socket = @stream_socket_client("udp://{$host}:{$port}", $errno, $error, $timeout);
    if ($socket === false) return null;
    try {
        stream_set_timeout($socket, $timeout);
        // The server echoes these 8 bytes, so a stray or forged datagram is not taken for its answer.
        $nonce = random_bytes(8);
        $sent = microtime(true);
        if (@fwrite($socket, "\x23" . str_repeat("\0", 39) . $nonce) !== 48) return null;
        $reply = (string)@fread($socket, 48);
        $received = microtime(true);
    } finally {
        fclose($socket);
    }
    return health_watchdog_ntp_parse($reply, $nonce, $sent, $received);
}

/** Pure: the offset in one SNTP reply, or null when it is not a usable answer to $nonce. */
function health_watchdog_ntp_parse(string $reply, string $nonce, float $sent, float $received): ?float {
    if (strlen($reply) < 48 || substr($reply, 24, 8) !== $nonce) return null;
    $flags = ord($reply[0]);
    $stratum = ord($reply[1]);
    // Mode 4 = server; leap 3 = its own clock is not synchronized; stratum 0 = «kiss of death».
    if (($flags & 7) !== 4 || ($flags >> 6) === 3 || $stratum < 1 || $stratum > 15) return null;
    $stamp = static function (int $at) use ($reply): float {
        $p = unpack('Ns/Nf', $reply, $at);
        // Seconds since 1900; a value below 2^31 belongs to the era that starts in 2036.
        return $p['s'] + ($p['s'] < 2147483648 ? 4294967296 : 0) - 2208988800 + $p['f'] / 4294967296;
    };
    return (($sent - $stamp(32)) + ($received - $stamp(40))) / 2;
}

/**
 * The server clock against a public time server, and the database's clock against this server's.
 * Containers share the host's clock, so drift is fixed on the host: ops/time-sync.sh.
 */
function health_watchdog_check_clock(?PDO $pdo, array $cfg): array {
    $results = [];
    $judge = static function (string $key, string $title, float $offset, string $detail) use ($cfg): array {
        $size = abs($offset);
        if ($size < (float)$cfg['clock_warn_seconds']) return health_watchdog_ok($key, $title);
        return health_watchdog_fail($key, $size >= (float)$cfg['clock_critical_seconds'] ? 'critical' : 'warning', $title,
            sprintf($detail, number_format($size, 1), $offset > 0 ? 'جلو' : 'عقب'));
    };
    $offset = null;
    foreach ($cfg['ntp_servers'] as $server) {
        $offset = ($GLOBALS['__health_watchdog_ntp'] ?? 'health_watchdog_ntp_offset')($server, (int)$cfg['network_timeout']);
        if ($offset !== null) break;
    }
    if ($offset !== null) {
        $results[] = $judge('clock:server', 'ساعت سرور دقیق نیست', $offset,
            "ساعت سرور %s ثانیه از ساعت جهانی %s است؛ زمان گزارش‌ها و ارسال‌های زمان‌بندی‌شده جابه‌جا می‌شود.\nروی خود سرور: sudo ./ops/time-sync.sh");
    } elseif ($cfg['ntp_servers'] !== []) {
        // Not an alert: UDP 123 is often closed. The state of an open incident is kept.
        Logger::warning('health_watchdog.ntp_unreachable', ['servers' => implode(',', $cfg['ntp_servers'])]);
    }
    if ($pdo !== null) {
        try {
            $before = microtime(true);
            $db = (float)$pdo->query('SELECT UNIX_TIMESTAMP(NOW(6))')->fetchColumn();
            $results[] = $judge('clock:database', 'ساعت سرور دیتابیس با این سرور یکی نیست', $db - ($before + microtime(true)) / 2,
                "ساعت دیتابیس %s ثانیه از این سرور %s است.\nروی سرور دیتابیس هم اجرا کنید: sudo ./ops/time-sync.sh");
        } catch (Throwable $e) {
            Logger::info('health_watchdog.clock_check_skipped', ['message' => $e->getMessage()]);
        }
    }
    return $results;
}

/* ---------------------------------------------------------------- pressure */

/** 'critical', 'warning' or null for a value against its two limits. */
function health_watchdog_level(float $value, int $warn, int $critical): ?string {
    return $value >= $critical ? 'critical' : ($value >= $warn ? 'warning' : null);
}

/**
 * CPU load and memory of one server. $load1 is the 1-minute load average: processes running or
 * waiting for a CPU (or the disk), so 100% of the core count means every core is busy.
 */
function health_watchdog_server_load_results(string $name, string $where, ?float $load1, int $cores, ?float $memTotal, ?float $memAvailable, array $cfg): array {
    $results = [];
    if ($load1 !== null && $cores > 0) {
        $pct = $load1 * 100 / $cores;
        $sev = health_watchdog_level($pct, (int)$cfg['load_warn'], (int)$cfg['load_critical']);
        $results[] = $sev !== null
            ? health_watchdog_fail("load:cpu:{$name}", $sev, "فشار پردازنده روی {$where}",
                sprintf('بار سرور %.1f روی %d هسته است (%d٪؛ هشدار از %d٪، بحرانی از %d٪).', $load1, $cores, (int)$pct, $cfg['load_warn'], $cfg['load_critical']))
            : health_watchdog_ok("load:cpu:{$name}", "بار پردازنده {$where}");
    }
    if ($memTotal !== null && $memTotal > 0 && $memAvailable !== null) {
        $pct = ($memTotal - $memAvailable) * 100 / $memTotal;
        $sev = health_watchdog_level($pct, (int)$cfg['memory_warn'], (int)$cfg['memory_critical']);
        $results[] = $sev !== null
            ? health_watchdog_fail("load:memory:{$name}", $sev, "حافظه‌ی {$where} رو به اتمام است",
                sprintf('%d٪ حافظه پر است؛ %s از %s آزاد مانده (هشدار از %d٪، بحرانی از %d٪).', (int)$pct,
                    health_watchdog_bytes($memAvailable), health_watchdog_bytes($memTotal), $cfg['memory_warn'], $cfg['memory_critical']))
            : health_watchdog_ok("load:memory:{$name}", "حافظه‌ی {$where}");
    }
    return $results;
}

/** This server: /proc of a container shows the host's own load, cores and memory. */
function health_watchdog_check_local_load(array $cfg, string $proc = '/proc'): array {
    $load = @file_get_contents($proc . '/loadavg');
    $cores = preg_match_all('/^processor\s*:/m', (string)@file_get_contents($proc . '/cpuinfo'));
    $mem = (string)@file_get_contents($proc . '/meminfo');
    $kb = static fn(string $field): ?float => preg_match('/^' . $field . ':\s+(\d+) kB/m', $mem, $m) ? (float)$m[1] * 1024 : null;
    return health_watchdog_server_load_results('server', 'سرور ELLSMS', is_string($load) ? (float)$load : null, (int)$cores,
        $kb('MemTotal'), $kb('MemAvailable'), $cfg);
}

/** Another server (the database's first of all), from its node-exporter text. */
function health_watchdog_remote_load(string $name, string $metrics, array $cfg): array {
    $value = static fn(string $metric): ?float => preg_match('/^' . $metric . '\s+([0-9.eE+-]+)/m', $metrics, $m) ? (float)$m[1] : null;
    $cores = preg_match_all('/^node_cpu_seconds_total\{[^}]*mode="idle"[^}]*\}/m', $metrics);
    return health_watchdog_server_load_results($name, "سرور «{$name}»", $value('node_load1'), (int)$cores,
        $value('node_memory_MemTotal_bytes'), $value('node_memory_MemAvailable_bytes'), $cfg);
}

/** Queries MySQL is executing at this moment: the sign of a busy database that needs no access to its server. */
function health_watchdog_check_db_running(PDO $pdo, array $cfg): array {
    try {
        $running = (int)($pdo->query("SHOW GLOBAL STATUS LIKE 'Threads_running'")->fetch()['Value'] ?? 0);
    } catch (Throwable $e) {
        Logger::info('health_watchdog.db_running_unavailable', ['message' => $e->getMessage()]);
        return [];
    }
    $sev = health_watchdog_level($running, (int)$cfg['db_running_warn'], (int)$cfg['db_running_critical']);
    return [$sev !== null
        ? health_watchdog_fail('load:db', $sev, 'فشار روی دیتابیس', "{$running} کوئری هم‌زمان در حال اجراست (هشدار از {$cfg['db_running_warn']}، بحرانی از {$cfg['db_running_critical']}).")
        : health_watchdog_ok('load:db', 'فشار روی دیتابیس')];
}

/**
 * The public API since the previous pass, from the running totals of ellsms_api_request_metrics.
 * $previous is the last snapshot (kept in the watchdog's state) and is replaced by the new one.
 */
function health_watchdog_check_api_load(PDO $pdo, ?array &$previous, int $now, array $cfg): array {
    try {
        $row = $pdo->query("SELECT COALESCE(SUM(request_count), 0) n, COALESCE(SUM(total_duration_ms), 0) ms,
                                   COALESCE(SUM(IF(status_bucket = '5xx', request_count, 0)), 0) e
                            FROM ellsms_api_request_metrics")->fetch();
    } catch (Throwable $e) {
        Logger::info('health_watchdog.api_load_skipped', ['message' => $e->getMessage()]);
        return [];
    }
    $current = ['at' => $now, 'n' => (int)$row['n'], 'ms' => (int)$row['ms'], 'e' => (int)$row['e']];
    $last = $previous;
    $previous = $current;
    // No snapshot, one from before a long stop, or totals that were reset: nothing to compare with.
    if ($last === null || $now - (int)$last['at'] > 900 || $now <= (int)$last['at'] || $current['n'] < (int)$last['n']) {
        return [];
    }
    $n = $current['n'] - (int)$last['n'];
    $avg = $n > 0 ? (int)round(($current['ms'] - (int)$last['ms']) / $n) : 0;
    $errors = $current['e'] - (int)$last['e'];
    $errorPct = $n > 0 ? $errors * 100 / $n : 0.0;
    // A handful of requests says nothing about load: one slow call would be the average.
    $enough = $n >= 20;
    $slow = $enough ? health_watchdog_level($avg, (int)$cfg['api_slow_ms'], (int)$cfg['api_slow_ms'] * 3) : null;
    $failing = $enough ? health_watchdog_level($errorPct, (int)$cfg['api_error_warn'], (int)$cfg['api_error_critical']) : null;
    return [
        $slow !== null
            ? health_watchdog_fail('load:api_latency', $slow, 'API کند پاسخ می‌دهد',
                "میانگین پاسخ {$n} درخواست اخیر {$avg} میلی‌ثانیه بود (حد: {$cfg['api_slow_ms']}). پاسخ ارسال شامل زمان پاسخ درگاه پیامک هم هست؛ اگر پردازنده و دیتابیس آرام‌اند، درگاه را بررسی کنید.")
            : health_watchdog_ok('load:api_latency', 'سرعت پاسخ API'),
        $failing !== null
            ? health_watchdog_fail('load:api_errors', $failing, 'API خطای سرور (5xx) می‌دهد', sprintf('%d از %d درخواست اخیر با خطای 5xx تمام شد (%d٪).', $errors, $n, (int)$errorPct))
            : health_watchdog_ok('load:api_errors', 'خطاهای API'),
    ];
}

/** «webone (کلید 11، mainKey)», or «webone (url_send)» for the legacy URL API. */
function health_watchdog_traffic_sender(array $row): string {
    return ($row['username'] ?? '؟') . ((int)$row['api_key_id'] === 0 ? ' (url_send)'
        : ' (کلید ' . $row['api_key_id'] . '، ' . mb_substr((string)$row['name'], 0, 40) . ')');
}

/**
 * One warning per customer that sent more than HEALTH_WATCHDOG_TRAFFIC_WARN_PER_MINUTE requests in the
 * last full minute. Only tells the admin: the requests themselves are served. $incidents are the open
 * ones: a customer that is back under the limit gets its passing result, i.e. the ✅ message.
 */
function health_watchdog_check_heavy_senders(PDO $pdo, array $incidents, int $now, array $cfg): array {
    $results = [];
    if ((int)$cfg['traffic_warn'] > 0) {
        try {
            $st = $pdo->prepare('SELECT t.api_key_id, t.user_id, t.requests, k.name, u.username FROM ellsms_api_traffic t
                                 LEFT JOIN ellsms_api_keys k ON k.id = t.api_key_id
                                 LEFT JOIN user_ u ON u.id = IF(t.api_key_id = 0, t.user_id, k.created_by_user_id)
                                 WHERE t.minute_at = ? AND t.requests > ? ORDER BY t.requests DESC LIMIT 10');
            $st->execute([date('Y-m-d H:i:00', $now - 60), (int)$cfg['traffic_warn']]);
            foreach ($st->fetchAll() as $row) {
                $key = (int)$row['api_key_id'] === 0 ? "traffic:user:{$row['user_id']}" : "traffic:key:{$row['api_key_id']}";
                $results[$key] = health_watchdog_fail($key, 'warning', 'مصرف بالای API: ' . health_watchdog_traffic_sender($row),
                    number_format((int)$row['requests']) . ' درخواست در دقیقه‌ی گذشته (حد هشدار: ' . number_format((int)$cfg['traffic_warn'])
                    . '). درخواست‌ها رد نمی‌شوند؛ این پیام فقط برای اطلاع است.');
            }
        } catch (Throwable $e) {
            Logger::info('health_watchdog.heavy_senders_skipped', ['message' => $e->getMessage()]);
            return [];
        }
    }
    foreach ($incidents as $key => $incident) {
        if (str_starts_with((string)$key, 'traffic:') && !isset($results[$key])) {
            $results[$key] = health_watchdog_ok((string)$key, (string)$incident['title']);
        }
    }
    return array_values($results);
}

/** «Who is it?» for a pressure alert: requests of the last full minute and the five busiest keys. */
function health_watchdog_api_traffic_text(PDO $pdo, int $now): string {
    try {
        $minute = date('Y-m-d H:i:00', $now - 60);
        $st = $pdo->prepare('SELECT COALESCE(SUM(requests), 0) FROM ellsms_api_traffic WHERE minute_at = ?');
        $st->execute([$minute]);
        $total = (int)$st->fetchColumn();
        if ($total === 0) {
            return "\nترافیک API در دقیقه‌ی گذشته: بدون درخواست؛ فشار از جای دیگری است.";
        }
        $st = $pdo->prepare('SELECT t.api_key_id, t.user_id, t.requests, k.name, u.username FROM ellsms_api_traffic t
                             LEFT JOIN ellsms_api_keys k ON k.id = t.api_key_id
                             LEFT JOIN user_ u ON u.id = IF(t.api_key_id = 0, t.user_id, k.created_by_user_id)
                             WHERE t.minute_at = ? ORDER BY t.requests DESC LIMIT 5');
        $st->execute([$minute]);
        $text = "\nترافیک API در دقیقه‌ی گذشته: " . number_format($total) . ' درخواست. پرمصرف‌ترین‌ها:';
        foreach ($st->fetchAll() as $row) {
            $text .= "\n• " . health_watchdog_traffic_sender($row) . ': ' . number_format((int)$row['requests']);
        }
        return $text;
    } catch (Throwable $e) {
        Logger::info('health_watchdog.api_traffic_unavailable', ['message' => $e->getMessage()]);
        return '';
    }
}

/**
 * Every pressure check. API requests are not refused for their rate (API_RATE_LIMIT_MODE=alert,
 * docs/api-traffic-and-pressure.md), so this is what says the servers are getting short of capacity.
 *
 * @param array<string,string> $nodeMetrics node-exporter answers this pass already fetched
 */
function health_watchdog_check_load(?PDO $pdo, array &$runtime, array $nodeMetrics, ?int $appMs, int $now, array $cfg): array {
    $results = health_watchdog_check_local_load($cfg);
    foreach ($nodeMetrics as $name => $text) {
        $results = array_merge($results, health_watchdog_remote_load((string)$name, $text, $cfg));
    }
    if ($appMs !== null) {
        $sev = health_watchdog_level($appMs, (int)$cfg['app_slow_ms'], (int)$cfg['app_slow_ms'] * 3);
        $results[] = $sev !== null
            ? health_watchdog_fail('load:app', $sev, 'پنل و API کند پاسخ می‌دهند',
                "پاسخ ‎/health‎ {$appMs} میلی‌ثانیه طول کشید (حد: {$cfg['app_slow_ms']})؛ احتمالاً همه‌ی پردازه‌های وب‌سرور مشغول‌اند و درخواست‌ها در صف می‌مانند.")
            : health_watchdog_ok('load:app', 'سرعت پاسخ پنل');
    }
    if ($pdo === null) {
        return $results;
    }
    $results = array_merge($results, health_watchdog_check_db_running($pdo, $cfg));
    $snapshot = $runtime['api_load'] ?? null;
    $results = array_merge($results, health_watchdog_check_api_load($pdo, $snapshot, $now, $cfg));
    $runtime['api_load'] = $snapshot;
    if (in_array(false, array_column($results, 'ok'), true)) {
        $traffic = health_watchdog_api_traffic_text($pdo, $now);
        foreach ($results as &$r) {
            if (!$r['ok']) {
                $r['detail'] .= $traffic;
            }
        }
        unset($r);
    }
    $results = array_merge($results, health_watchdog_check_heavy_senders($pdo, $runtime['incidents'] ?? [], $now, $cfg));
    try {
        $pdo->prepare('DELETE FROM ellsms_api_traffic WHERE minute_at < ? LIMIT 5000')->execute([date('Y-m-d H:i:s', $now - 7 * 86400)]);
    } catch (Throwable) {
        // table not there yet (migration 2026_12_27_api_traffic.sql) or the database cannot write (db_write)
    }
    return $results;
}

/* ---------------------------------------------------------------- slow for one customer */

/** More slow customers than this in one pass is one problem of ours: one message, not one for each. */
const HEALTH_WATCHDOG_SLOW_CUSTOMERS_MAX = 5;

/**
 * Customers whose message API calls took long, measured by nginx: what the customer itself waited, and
 * how much of it was our server. Needs the API monitor (docs/api-monitor-production-fa.md); without it
 * there is nothing to read and nothing is reported.
 */
function health_watchdog_check_slow_customers(?PDO $pdo, array $incidents, array $cfg): array {
    $limits = $cfg['customer_slow'];
    $off = ['read' => $limits['read_ms'] === 0, 'send' => $limits['send_ms'] === 0];
    if (getenv('API_MONITOR_ENABLED') !== '1' || ($off['read'] && $off['send'])) {
        return [];
    }
    require_once __DIR__ . '/Observability/ApiMonitor.php';
    $answer = api_monitor_slow_customers(['read_ms' => max(1, $limits['read_ms']), 'send_ms' => max(1, $limits['send_ms'])] + $limits);
    $state = ($answer['state'] ?? '') === 'ok' ? (string)($answer['collector']['state'] ?? 'unavailable') : (string)($answer['state'] ?? 'unavailable');
    if ($state !== 'healthy') {
        // Blind, not fine: open incidents keep their state.
        if (in_array($state, ['catching_up', 'draining'], true)) {
            return [];
        }
        return [health_watchdog_fail('slow:monitor', 'warning', 'هشدار کندی مشتری‌ها کار نمی‌کند',
            'زمان درخواست‌ها از nginx خوانده نمی‌شود (' . $state . '). ' . ($state === 'outdated'
                ? 'سرویس api-monitor-reader قدیمی است و باید دوباره ساخته شود.'
                : 'سرویس‌های api-monitor و اتصال به سرور nginx را بررسی کنید.'))];
    }
    $customers = array_values(array_filter($answer['customers'] ?? [], static fn(array $c): bool => empty($off[$c['kind']])));
    $names = health_watchdog_customer_names($pdo, $customers);
    $slow = [];
    foreach ($customers as $c) {
        $who = $c['api_key_id'] > 0 ? "key:{$c['api_key_id']}" : ($c['user_id'] > 0 ? "user:{$c['user_id']}" : 'unknown');
        $key = "slow:{$c['kind']}:{$who}";
        $limit = (int)$limits[$c['kind'] . '_ms'];
        $name = $names[$who] ?? ($who === 'unknown' ? 'مشتری نامشخص' : str_replace(['key:', 'user:'], ['کلید ', 'کاربر '], $who));
        $critical = $c['very_slow'] >= $limits['min_slow'] && $c['very_slow'] * 100 >= $c['n'] * $limits['percent'];
        // Slow requests that spent at least half of their time in our app, against the rest: nginx, or the customer's own line.
        $ours = $c['slow_upstream'] * 2 >= $c['slow'];
        $slow[$key] = [
            'line' => "{$name}: " . number_format($c['slow']) . ' از ' . number_format($c['n']) . ' درخواست، ۹۵٪ تا ' . number_format($c['p95']) . ' ms',
            'result' => health_watchdog_fail($key, $critical ? 'critical' : 'warning',
                ($c['kind'] === 'read' ? 'استعلام وضعیت پیام کند است: ' : 'ارسال پیام با API کند است: ') . $name,
                number_format($c['slow']) . ' از ' . number_format($c['n']) . ' درخواست ۵ دقیقه‌ی گذشته بیشتر از ' . number_format($limit) . " میلی‌ثانیه طول کشید.\n"
                . 'زمان معمول: ' . number_format($c['p50']) . ' ms · کندترین ۵٪: از ' . number_format($c['p95']) . " ms\n"
                . "کندترین مسیر: {$c['slow_route']}\n"
                . ($c['gave_up'] > 0 ? 'مشتری ' . number_format($c['gave_up']) . " بار پیش از رسیدن جواب قطع کرد.\n" : '')
                . ($ours ? 'بیشتر این زمان در سرور ما گذشته است.' : 'سرور ما زود جواب داده؛ کندی از اینترنت مشتری یا nginx است.')
                . ($who === 'unknown' ? "\nnginx این درخواست‌ها را به هیچ مشتری نسبت نداده است." : '')),
        ];
    }
    $results = [health_watchdog_ok('slow:monitor', 'پایش زمان پاسخ از nginx')];
    $many = count($slow) > HEALTH_WATCHDOG_SLOW_CUSTOMERS_MAX;
    if ($many) {
        $severe = array_filter($slow, static fn(array $s): bool => $s['result']['severity'] === 'critical') !== [];
        $results[] = health_watchdog_fail('slow:many', $severe ? 'critical' : 'warning', 'API پیام برای ' . count($slow) . ' مشتری کند است',
            "وقتی هم‌زمان برای چند مشتری کند است، مشکل معمولاً از سمت ماست.\n• " . implode("\n• ", array_column(array_slice($slow, 0, 10), 'line')));
    } else {
        $results[] = health_watchdog_ok('slow:many', 'سرعت API پیام مشتری‌ها');
        $results = array_merge($results, array_column($slow, 'result'));
    }
    foreach ($incidents as $key => $incident) {
        // While «many» stands, a customer that is still slow keeps its incident as it is.
        if (preg_match('/^slow:(read|send):/', (string)$key) && !isset($slow[$key])) {
            $results[] = health_watchdog_ok((string)$key, (string)$incident['title']);
        }
    }
    return $results;
}

/** @return array<string, string> «key:11» / «user:5» => who that is */
function health_watchdog_customer_names(?PDO $pdo, array $customers): array {
    $names = [];
    if ($pdo === null) {
        return $names;
    }
    try {
        $byKey = $pdo->prepare('SELECT k.id AS api_key_id, k.name, u.username FROM ellsms_api_keys k LEFT JOIN user_ u ON u.id = k.created_by_user_id WHERE k.id = ?');
        $byUser = $pdo->prepare('SELECT 0 AS api_key_id, username FROM user_ WHERE id = ?');
        foreach ($customers as $c) {
            $isKey = $c['api_key_id'] > 0;
            $id = $isKey ? $c['api_key_id'] : $c['user_id'];
            if ($id <= 0) continue;
            $st = $isKey ? $byKey : $byUser;
            $st->execute([$id]);
            if ($row = $st->fetch()) $names[($isKey ? 'key:' : 'user:') . $id] = health_watchdog_traffic_sender($row);
        }
    } catch (Throwable $e) {
        Logger::info('health_watchdog.customer_names_unavailable', ['message' => $e->getMessage()]);
    }
    return $names;
}

/* ---------------------------------------------------------------- Telegram */

/**
 * The bot token and chat to alert on: ellsms_settings (what /admin/alerts edits) while the database
 * answers, otherwise the last values read from it, otherwise TELEGRAM_BOT_TOKEN / TELEGRAM_CHAT_ID.
 * HEALTH_WATCHDOG_TELEGRAM_CHAT_ID overrides the chat.
 *
 * @return array{token: string, chat: string, webhook_secret: string}
 */
function health_watchdog_telegram_target(?PDO $pdo, array $cached): array {
    $token = (string)($cached['token'] ?? '');
    $chat = (string)($cached['chat'] ?? '');
    $webhookSecret = (string)($cached['webhook_secret'] ?? '');
    if ($pdo !== null) {
        try {
            $st = $pdo->query("SELECT skey, svalue FROM ellsms_settings WHERE skey IN ('telegram_bot_token', 'telegram_chat_id', 'telegram_webhook_secret')");
            foreach ($st->fetchAll() as $row) {
                if ((string)$row['svalue'] === '') {
                    continue;
                }
                match ((string)$row['skey']) {
                    'telegram_bot_token' => $token = (string)$row['svalue'],
                    'telegram_chat_id' => $chat = (string)$row['svalue'],
                    default => $webhookSecret = (string)$row['svalue'],
                };
            }
        } catch (Throwable) {
        }
    }
    $token = $token !== '' ? $token : (string)env('TELEGRAM_BOT_TOKEN', '');
    $chat = $chat !== '' ? $chat : (string)env('TELEGRAM_CHAT_ID', '');
    $override = (string)env('HEALTH_WATCHDOG_TELEGRAM_CHAT_ID', '');
    return ['token' => $token, 'chat' => $override !== '' ? $override : $chat, 'webhook_secret' => $webhookSecret];
}

/** @return array{0: bool, 1: string} */
function health_watchdog_telegram_send(string $token, string $chat, string $text, ?string $ackId = null): array {
    if (isset($GLOBALS['__health_watchdog_telegram'])) {
        return ($GLOBALS['__health_watchdog_telegram'])($chat, $text, $ackId);
    }
    if ($token === '' || $chat === '') {
        return [false, 'telegram not configured'];
    }
    $keyboard = $ackId !== null ? [[['text' => '✋ دیدم، دیگر تکرار نکن', 'callback_data' => 'hwack:' . $ackId]]] : [];
    [$ok, $why] = telegram_post_html($token, $chat, telegram_text_to_html($text), ['keyboard' => $keyboard]);
    return [$ok, $why];
}

/* ---------------------------------------------------------------- state machine */

function health_watchdog_severity_icon(string $severity): string {
    return match ($severity) { 'emergency' => '🚨', 'critical' => '⛔', default => '⚠️' };
}

function health_watchdog_duration(int $seconds): string {
    if ($seconds < 90) {
        return max(1, $seconds) . ' ثانیه';
    }
    if ($seconds < 5400) {
        return (int)round($seconds / 60) . ' دقیقه';
    }
    $h = intdiv($seconds, 3600);
    $m = (int)round(($seconds % 3600) / 60);
    return $h . ' ساعت' . ($m > 0 ? " و {$m} دقیقه" : '');
}

function health_watchdog_server_label(): string {
    $name = (string)env('HEALTH_WATCHDOG_SERVER_NAME', '');
    return $name !== '' ? $name : (gethostname() ?: 'ELLSMS');
}

/** Short, stable id of one incident (one key, one start time): what the «دیدم» button carries. */
function health_watchdog_incident_id(string $key, int $since): string {
    return substr(hash('sha256', $key . '|' . $since), 0, 12);
}

/**
 * The pure core. Folds one pass of check results into the incident state and returns the messages
 * to send. Per key:
 *   - a failure is only announced after `confirm` consecutive failing passes (one network blip is
 *     not an incident), except emergencies, which are announced at once;
 *   - an announced failure repeats every `repeat[severity]` seconds while it lasts — unless someone
 *     pressed «دیدم» (acknowledged) on it — and is re-announced at once when its severity rises,
 *     which also lifts the acknowledgement;
 *   - the first passing result after an announced failure sends one ✅ recovery with how long it
 *     lasted; a failure that never reached `confirm` recovers silently.
 * Keys absent from $results (a check skipped because the database is down) keep their state.
 * Every alert message carries its incident id (`ack`) for the button; a recovery carries none.
 *
 * @param array<string,array> $state  key => {id, failures, since, severity, alerted, acked, last_sent, title}
 * @return array{0: array<string,array>, 1: list<array{text: string, ack: ?string}>}
 */
function health_watchdog_evaluate(array $state, array $results, int $now, array $cfg): array {
    $messages = [];
    $server = $cfg['server'] ?? 'ELLSMS';
    foreach ($results as $r) {
        $key = (string)$r['key'];
        $s = $state[$key] ?? null;
        if ($r['ok']) {
            if ($s !== null && !empty($s['alerted'])) {
                $messages[] = ['text' => "✅ برطرف شد: {$s['title']}\n" . '⏱ مدت مشکل: ' . health_watchdog_duration($now - (int)$s['since']) . "\n🖥 سرور: {$server}", 'ack' => null];
            }
            unset($state[$key]);
            continue;
        }
        $severity = (string)$r['severity'];
        $s ??= ['failures' => 0, 'since' => $now, 'severity' => $severity, 'alerted' => false, 'acked' => false, 'last_sent' => 0, 'title' => $r['title']];
        $s['id'] ??= health_watchdog_incident_id($key, (int)$s['since']);
        $s['failures']++;
        $escalated = !empty($s['alerted']) && HEALTH_WATCHDOG_SEVERITIES[$severity] > HEALTH_WATCHDOG_SEVERITIES[$s['severity']];
        if (empty($s['alerted']) || HEALTH_WATCHDOG_SEVERITIES[$severity] > HEALTH_WATCHDOG_SEVERITIES[$s['severity']]) {
            $s['severity'] = $severity;
        }
        $s['title'] = (string)$r['title'];
        $send = false;
        $repeat = false;
        if (empty($s['alerted'])) {
            $send = $s['failures'] >= (int)$cfg['confirm'] || $severity === 'emergency';
        } elseif ($escalated) {
            $send = true;
            $s['acked'] = false; // acknowledging a warning must not silence the critical it became
        } elseif (empty($s['acked']) && $now - (int)$s['last_sent'] >= (int)($cfg['repeat'][$s['severity']] ?? 1800)) {
            $send = $repeat = true;
        }
        if ($send) {
            $head = health_watchdog_severity_icon($s['severity']) . ' ' . ($repeat ? 'هنوز برقرار است: ' : '') . $r['title'];
            $tail = "\n\n🌡 شدت: " . telegram_severity_bar((string)$s['severity']) . "\n🖥 سرور: {$server}"
                . ($repeat || $escalated ? "\n⏱ شروع مشکل: " . health_watchdog_duration($now - (int)$s['since']) . ' پیش' : '');
            $messages[] = ['text' => $head . "\n" . trim((string)$r['detail']) . $tail, 'ack' => (string)$s['id']];
            $s['alerted'] = true;
            $s['last_sent'] = $now;
        }
        $state[$key] = $s;
    }
    return [$state, $messages];
}

/**
 * Marks the incident with $id acknowledged. Returns its title, or null when no open incident has that
 * id (already recovered, or a button on an old message).
 */
function health_watchdog_apply_ack(array &$state, string $id): ?string {
    foreach ($state as $key => $s) {
        if (($s['id'] ?? null) === $id && !empty($s['alerted'])) {
            $state[$key]['acked'] = true;
            return (string)$s['title'];
        }
    }
    return null;
}

/* ---------------------------------------------------------------- the «دیدم» button */

/**
 * A press of the button reaches us one of two ways:
 *   - the bot has a webhook (the invoice bot, docs/telegram-invoice-bot.md): Telegram posts the
 *     press to public/telegram-webhook.php, which checks it against webhook.json below (so it works
 *     while the database is down), answers it, and drops a file in storage/health-watchdog/acks/;
 *   - no webhook: the watchdog fetches presses itself with getUpdates (callback_query only).
 * Either way the watchdog applies the acks at its next pass.
 */
function health_watchdog_acks_dir(): string {
    return health_watchdog_storage_dir() . '/acks';
}

/** What telegram-webhook.php needs to accept a press without the database: written every pass. */
function health_watchdog_save_webhook_cache(array $telegram): void {
    $dir = health_watchdog_storage_dir();
    foreach ([$dir, health_watchdog_acks_dir()] as $d) {
        if (!is_dir($d)) {
            @mkdir($d, 0700, true);
        }
        @chown($d, 'www-data'); // the web server writes acks; root (this process) can always read
    }
    $file = $dir . '/webhook.json';
    $data = json_encode(['secret' => (string)($telegram['webhook_secret'] ?? ''), 'chat' => (string)($telegram['chat'] ?? ''),
        'token' => (string)($telegram['token'] ?? '')]);
    if (@file_get_contents($file) !== $data && @file_put_contents($file . '.tmp', $data) !== false) {
        @chmod($file . '.tmp', 0600);
        @chown($file . '.tmp', 'www-data');
        @rename($file . '.tmp', $file);
    }
}

/** Calls a Bot API method. @return array|null the decoded `result`, null on failure. */
function health_watchdog_telegram_call(string $token, string $method, array $fields, int $timeout = 10): mixed {
    if (isset($GLOBALS['__health_watchdog_telegram_call'])) {
        return ($GLOBALS['__health_watchdog_telegram_call'])($method, $fields);
    }
    if ($token === '') {
        return null;
    }
    $ch = curl_init("https://api.telegram.org/bot{$token}/{$method}");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout]);
    $body = curl_exec($ch);
    $decoded = is_string($body) ? json_decode($body, true) : null;
    return is_array($decoded) && !empty($decoded['ok']) ? ($decoded['result'] ?? true) : null;
}

function health_watchdog_person(array $from): string {
    $name = trim((string)($from['first_name'] ?? '') . ' ' . (string)($from['last_name'] ?? ''));
    if (!empty($from['username'])) {
        $name .= ($name !== '' ? ' ' : '') . '@' . $from['username'];
    }
    return $name !== '' ? $name : 'یک نفر';
}

/**
 * Handles one callback_query (from getUpdates or the webhook): only «hwack:<id>» presses made in the
 * alert chat count. Answers the press, replaces the button with who pressed it, and returns
 * [id, who] — or null when the press is not ours / not allowed.
 *
 * @return array{0: string, 1: string}|null
 */
function health_watchdog_handle_callback(array $cb, string $token, string $alertChat): ?array {
    $data = (string)($cb['data'] ?? '');
    if (!preg_match('/^hwack:([0-9a-f]{12})$/', $data, $m)) {
        return null;
    }
    $chat = (string)($cb['message']['chat']['id'] ?? '');
    if ($alertChat === '' || $chat !== $alertChat) {
        health_watchdog_telegram_call($token, 'answerCallbackQuery', ['callback_query_id' => (string)($cb['id'] ?? ''), 'text' => 'مجاز نیست.']);
        return null;
    }
    $who = health_watchdog_person((array)($cb['from'] ?? []));
    health_watchdog_telegram_call($token, 'answerCallbackQuery', ['callback_query_id' => (string)($cb['id'] ?? ''),
        'text' => 'ثبت شد؛ تا برطرف شدن یا بدتر شدن مشکل تکرار نمی‌شود.']);
    if (isset($cb['message']['message_id'])) {
        health_watchdog_telegram_call($token, 'editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => (int)$cb['message']['message_id'],
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => "✅ دیده شد: {$who}", 'callback_data' => 'hwack:seen']]]], JSON_UNESCAPED_UNICODE)]);
    }
    return [$m[1], $who];
}

/**
 * The webhook side (public/telegram-webhook.php): runs before anything that needs the database.
 * Returns true when $update was a «دیدم» press (handled or rejected), false to let the page go on.
 */
function health_watchdog_webhook_callback(array $update, string $givenSecret): bool {
    $cb = $update['callback_query'] ?? null;
    if (!is_array($cb) || !str_starts_with((string)($cb['data'] ?? ''), 'hwack:')) {
        return false;
    }
    $cache = json_decode((string)@file_get_contents(health_watchdog_storage_dir() . '/webhook.json'), true);
    if (!is_array($cache) || (string)($cache['secret'] ?? '') === '' || !hash_equals((string)$cache['secret'], $givenSecret)) {
        return true; // not verifiable: ignored (the normal secret check would reject it anyway)
    }
    $result = health_watchdog_handle_callback($cb, (string)($cache['token'] ?? ''), (string)($cache['chat'] ?? ''));
    if ($result !== null) {
        @file_put_contents(health_watchdog_acks_dir() . '/' . $result[0], json_encode(['by' => $result[1], 'at' => time()], JSON_UNESCAPED_UNICODE));
    }
    return true;
}

/**
 * Collects presses for this pass: ack files the webhook left, plus — when the bot has no webhook —
 * callback_query updates from getUpdates. @return list<array{0: string, 1: string}> [id, who]
 */
function health_watchdog_collect_acks(array &$runtime, array $cfg): array {
    $acks = [];
    foreach (glob(health_watchdog_acks_dir() . '/*') ?: [] as $file) {
        $data = json_decode((string)@file_get_contents($file), true);
        $acks[] = [basename($file), (string)($data['by'] ?? 'یک نفر')];
        @unlink($file);
    }
    $token = (string)($runtime['telegram']['token'] ?? '');
    if ($token === '' || !$cfg['telegram_poll']) {
        return $acks;
    }
    // Whether the bot has a webhook, re-checked every 10 minutes: with one, getUpdates is refused
    // and presses come through the webhook instead.
    if (time() - (int)($runtime['tg_webhook_checked_at'] ?? 0) >= 600) {
        $info = health_watchdog_telegram_call($token, 'getWebhookInfo', [], 5);
        if (is_array($info)) {
            $runtime['tg_webhook'] = (string)($info['url'] ?? '') !== '';
            $runtime['tg_webhook_checked_at'] = time();
        }
    }
    if (!empty($runtime['tg_webhook']) || !isset($runtime['tg_webhook'])) {
        return $acks;
    }
    $updates = health_watchdog_telegram_call($token, 'getUpdates', ['offset' => (int)($runtime['tg_offset'] ?? 0), 'timeout' => 0,
        'allowed_updates' => json_encode(['callback_query'])], 10);
    foreach (is_array($updates) ? $updates : [] as $u) {
        $runtime['tg_offset'] = max((int)($runtime['tg_offset'] ?? 0), (int)($u['update_id'] ?? 0) + 1);
        if (is_array($u['callback_query'] ?? null)
            && ($r = health_watchdog_handle_callback($u['callback_query'], $token, (string)($runtime['telegram']['chat'] ?? ''))) !== null) {
            $acks[] = $r;
        }
    }
    return $acks;
}

/* ---------------------------------------------------------------- one pass */

/**
 * Runs every enabled check once, updates $runtime (incidents, outbox, cached Telegram target) and
 * sends what is due. Returns the results for the CLI output.
 *
 * @param array{incidents: array, outbox: list<string>, telegram: array} $runtime
 */
function health_watchdog_pass(array &$runtime, array $cfg, bool $dryRun = false): array {
    $enabled = static fn(string $check) => !in_array($check, $cfg['disabled'], true);
    $results = [];
    $pdo = null;
    if ($enabled('database')) {
        [$dbResults, $pdo] = health_watchdog_check_database($cfg);
        $results = array_merge($results, $dbResults);
    }
    $runtime['telegram'] = health_watchdog_telegram_target($pdo, $runtime['telegram'] ?? []);
    // Repeat intervals saved on /admin/alerts win over the env defaults, as in AlertManager; the
    // last values read are kept for passes without a database.
    if ($pdo !== null) {
        try {
            foreach ($pdo->query("SELECT skey, svalue FROM ellsms_settings WHERE skey LIKE 'ALERT\\_REPEAT\\_SECONDS\\_%'")->fetchAll() as $row) {
                $sev = strtolower(substr((string)$row['skey'], strlen('ALERT_REPEAT_SECONDS_')));
                if (isset(HEALTH_WATCHDOG_SEVERITIES[$sev]) && preg_match('/^\d+$/', trim((string)$row['svalue']))) {
                    $runtime['repeat'][$sev] = (int)$row['svalue'];
                }
            }
        } catch (Throwable) {
        }
    }
    $cfg['repeat'] = array_replace($cfg['repeat'], $runtime['repeat'] ?? []);
    $nodeMetrics = [];
    $appMs = null;
    if ($enabled('disk')) {
        $results = array_merge($results, health_watchdog_check_local_disks($cfg), health_watchdog_check_remote_disks($cfg, $nodeMetrics));
    }
    if ($enabled('network')) {
        // Telegram's own reachability is deliberately not an alert: a timeout to api.telegram.org is
        // common and passes by itself, and anything that could not be posted meanwhile waits in the
        // outbox anyway.
        $results = array_merge($results, health_watchdog_check_tcp_targets($cfg), health_watchdog_check_http_targets($cfg, $appMs));
    }
    if ($enabled('workers') && $pdo !== null) {
        $results = array_merge($results, health_watchdog_check_workers($pdo, $cfg));
        // Every background container (app/ServiceStatus.php). The scheduler has its own check above.
        $runtime['services_since'] ??= time();
        $results = array_merge($results, array_filter(service_status_checks($pdo, (int)$runtime['services_since'], time()),
            static fn(array $r) => $r['key'] !== 'service:scheduler' || !in_array('scheduler', array_column(array_filter($results, static fn($x) => !$x['ok']), 'key'), true)));
    }
    if ($enabled('clock')) {
        $results = array_merge($results, health_watchdog_check_clock($pdo, $cfg));
    }
    if ($enabled('load')) {
        $results = array_merge($results, health_watchdog_check_load($pdo, $runtime, $nodeMetrics, $appMs, time(), $cfg));
    }
    if ($enabled('customers')) {
        $results = array_merge($results, health_watchdog_check_slow_customers($pdo, $runtime['incidents'] ?? [], $cfg));
    }
    // Reported once per change / as a summary, not as incidents that repeat: their messages skip
    // health_watchdog_evaluate(). A failure in either must not cost the alerts of the checks above.
    $reports = [];
    $integrity = [];
    if ($enabled('files')) {
        try {
            $changes = file_integrity_changes(APP_ROOT);
            [$runtime['file_integrity'], $reports[]] = file_integrity_fold($runtime['file_integrity'] ?? [], $changes, time());
            $integrity[] = $changes === null || $changes === []
                ? health_watchdog_ok('files:project', 'فایل‌های پروژه', $changes === null ? 'پس از اولین دیپلوی بررسی می‌شود.' : '')
                : health_watchdog_fail('files:project', 'critical', 'فایل‌های پروژه بیرون از دیپلوی تغییر کرده‌اند', file_integrity_list_text($changes));
        } catch (Throwable $t) {
            Logger::error('health_watchdog.files_failed', ['exception' => $t]);
        }
    }
    if ($enabled('errors') && !$dryRun) { // reading the errors takes them out of the file
        try {
            [$runtime['server_errors'], $reports[]] = server_errors_fold($runtime['server_errors'] ?? [], server_errors_drain(), time(), (int)$cfg['server_errors_interval']);
        } catch (Throwable $t) {
            Logger::error('health_watchdog.server_errors_failed', ['exception' => $t]);
        }
    }
    if ($pdo !== null && !$dryRun) {
        service_status_save_checks($pdo, array_merge($results, $integrity)); // for /admin/system-status
    }
    $pdo = null;

    $cfg['server'] = health_watchdog_server_label();
    $incidents = $runtime['incidents'] ?? [];
    $ackNotes = [];
    if (!$dryRun) {
        health_watchdog_save_webhook_cache($runtime['telegram']);
        foreach (health_watchdog_collect_acks($runtime, $cfg) as [$id, $who]) {
            if (($title = health_watchdog_apply_ack($incidents, $id)) !== null) {
                Logger::info('health_watchdog.acknowledged', ['incident' => $id]);
                $ackNotes[] = ['text' => "✋ {$who} هشدار «{$title}» را دید؛ تا برطرف شدن (یا بدتر شدن) تکرار نمی‌شود.", 'ack' => null];
            }
        }
    }
    [$runtime['incidents'], $messages] = health_watchdog_evaluate($incidents, $results, time(), $cfg);
    foreach (array_filter($reports) as $report) {
        $messages[] = ['text' => $report . "\n\n🖥 سرور: {$cfg['server']}", 'ack' => null];
    }
    $results = array_merge($results, $integrity);
    if ($dryRun) {
        foreach ($messages as $m) {
            echo "---- would send ----\n{$m['text']}\n";
        }
        return $results;
    }
    $stamp = "\n🕒 " . telegram_time();
    $outbox = array_merge(
        // Entries kept by an older version were plain strings.
        array_map(static fn($m) => is_array($m) ? $m : ['text' => (string)$m, 'ack' => null], $runtime['outbox'] ?? []),
        $ackNotes,
        array_map(static fn(array $m) => ['text' => $m['text'] . $stamp, 'ack' => $m['ack']], $messages));
    $outbox = array_slice($outbox, -HEALTH_WATCHDOG_OUTBOX_MAX);
    $left = [];
    foreach ($outbox as $i => $item) {
        // A held alert whose incident has since been acknowledged or resolved still goes out, but
        // without a button nobody needs any more.
        $ack = $item['ack'] !== null && in_array($item['ack'], array_column($runtime['incidents'], 'id'), true) ? $item['ack'] : null;
        [$ok, $why] = health_watchdog_telegram_send($runtime['telegram']['token'], $runtime['telegram']['chat'], $item['text'], $ack);
        if (!$ok) {
            Logger::warning('health_watchdog.telegram_failed', ['detail' => $why, 'pending' => count($outbox) - $i]);
            $left = array_slice($outbox, $i); // keep order; the rest are retried next pass
            break;
        }
    }
    $runtime['outbox'] = $left;
    foreach ($results as $r) {
        if (!$r['ok']) {
            Logger::warning('health_watchdog.check_failed', ['check' => $r['key'], 'severity' => $r['severity']]);
        }
    }
    return $results;
}

/** Restart persistence. Best effort: on a full local disk the in-memory state carries on. */
function health_watchdog_load_runtime(): array {
    $file = health_watchdog_storage_dir() . '/state.json';
    $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    $runtime = is_array($data) ? $data + ['incidents' => [], 'outbox' => [], 'telegram' => []] : ['incidents' => [], 'outbox' => [], 'telegram' => []];
    // The Telegram-reachability check was removed: drop its open incident and any of its messages
    // still waiting, so neither is sent after an upgrade.
    unset($runtime['incidents']['net:telegram']);
    $runtime['outbox'] = array_values(array_filter((array)$runtime['outbox'],
        static fn($m) => !str_contains(is_array($m) ? (string)($m['text'] ?? '') : (string)$m, 'سرور به API تلگرام دسترسی ندارد')));
    return $runtime;
}

function health_watchdog_save_runtime(array $runtime): void {
    $dir = health_watchdog_storage_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return;
    }
    $file = $dir . '/state.json';
    // Holds the bot token (as .env does): owner-only.
    if (@file_put_contents($file . '.tmp', json_encode($runtime, JSON_UNESCAPED_UNICODE)) !== false) {
        @chmod($file . '.tmp', 0600);
        @rename($file . '.tmp', $file);
    }
}

/**
 * For the scheduler (job `health-watchdog-heartbeat`): fails when the watchdog itself stopped
 * writing its heartbeat, so a dead watchdog is reported through AlertManager. Returns [ok, message].
 */
function health_watchdog_heartbeat_status(PDO $pdo, int $staleMinutes): array {
    try {
        $beat = $pdo->query("SELECT beat_at FROM ellsms_health_heartbeat WHERE name = 'health-watchdog'")->fetchColumn();
    } catch (Throwable $e) {
        return [true, 'heartbeat table not available (migration 2026_12_19_health_watchdog.sql): skipped'];
    }
    if ($beat === false || $beat === null) {
        return [true, 'the watchdog has not run yet'];
    }
    $age = time() - (int)strtotime((string)$beat);
    return $age > $staleMinutes * 60
        ? [false, "health-watchdog last wrote its heartbeat {$age}s ago: the container is stopped or stuck (docker compose ps health-watchdog)"]
        : [true, "health-watchdog alive ({$age}s ago)"];
}
