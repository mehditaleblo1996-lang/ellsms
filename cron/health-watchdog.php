<?php
/**
 * ELLSMS — infrastructure watchdog (app/HealthWatchdog.php, docs/health-watchdog.md).
 *
 * Checks the database (connection, latency, writes, connections, MySQL's own «disk full» log), the
 * disks (this server's and, through node-exporter, the database server's), the network (Telegram,
 * the app, smpp-bridge, extra host:port targets) and whether the scheduler and send queues move,
 * and alerts the admin Telegram chat when one breaks and again when it recovers. Runs as the
 * `health-watchdog` container; works while the database is down.
 *
 *   php cron/health-watchdog.php --loop             # the service: a pass every HEALTH_WATCHDOG_INTERVAL_SECONDS
 *   php cron/health-watchdog.php                    # one pass (alerts are sent, state is kept)
 *   php cron/health-watchdog.php --dry-run          # one pass, print results and messages, send nothing
 *   php cron/health-watchdog.php --test-alert       # send a test message to the alert chat
 *   php cron/health-watchdog.php --check-heartbeat  # scheduler job: exit 1 when the watchdog stopped
 */
declare(strict_types=1);

require_once __DIR__ . '/../app/backend.php';
require_once __DIR__ . '/../app/HealthWatchdog.php';

$args = $argv ?? [];
$cfg = health_watchdog_config();

if (in_array('--check-heartbeat', $args, true)) {
    [$ok, $message] = health_watchdog_heartbeat_status(db(), (int)$cfg['heartbeat_stale_minutes']);
    echo $message, "\n";
    exit($ok ? 0 : 1);
}

if (in_array('--test-alert', $args, true)) {
    $pdo = null;
    try {
        $pdo = health_watchdog_db_connect((int)$cfg['db_connect_timeout']);
    } catch (Throwable) {
    }
    $target = health_watchdog_telegram_target($pdo, health_watchdog_load_runtime()['telegram'] ?? []);
    [$ok, $why] = health_watchdog_telegram_send($target['token'], $target['chat'],
        "🧪 پیام آزمایشی پایش زیرساخت\nسرور: " . health_watchdog_server_label() . "\nاگر این پیام را می‌بینید، هشدارهای دیتابیس، دیسک و شبکه به همین گفت‌وگو می‌رسد.");
    echo $ok ? "Sent.\n" : "Failed: {$why}\n";
    exit($ok ? 0 : 1);
}

$loop = in_array('--loop', $args, true);
$dryRun = in_array('--dry-run', $args, true);
$stop = false;
if (function_exists('pcntl_async_signals') && defined('SIGTERM')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop): void { $stop = true; });
    pcntl_signal(SIGINT, static function () use (&$stop): void { $stop = true; });
}

$runtime = health_watchdog_load_runtime();
Logger::info('health_watchdog.started', ['loop' => $loop, 'interval' => $cfg['interval'], 'disabled' => $cfg['disabled']]);

do {
    $started = time();
    try {
        $results = health_watchdog_pass($runtime, $cfg, $dryRun);
        if (!$loop || $dryRun) {
            foreach ($results as $r) {
                printf("%-4s %-38s %s\n", $r['ok'] ? 'ok' : strtoupper((string)$r['severity']), $r['key'], $r['ok'] ? '' : $r['title']);
            }
        }
    } catch (Throwable $t) {
        Logger::critical('health_watchdog.pass_failed', ['exception' => $t]);
    }
    if (!$dryRun) {
        health_watchdog_save_runtime($runtime);
    }
    if (!$loop) {
        break;
    }
    while (!$stop && time() - $started < $cfg['interval']) {
        sleep(1);
    }
} while (!$stop);

exit(0);
