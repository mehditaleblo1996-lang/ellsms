<?php
/**
 * ELLSMS — posts a deploy's start, success or failure to Telegram (docs/telegram-messages.md).
 * Run by deploy.sh inside the app container; reads `key=value` lines from standard input
 * (app/DeployNotice.php) and prints the Telegram message id, so the result can answer the start message.
 *
 *   printf 'event=success\nto=abc123\n' | php cron/deploy-notify.php            # send
 *   printf 'event=success\nto=abc123\n' | php cron/deploy-notify.php --dry-run  # print the message
 *
 * Bot and chat: DEPLOY_TELEGRAM_BOT_TOKEN / DEPLOY_TELEGRAM_CHAT_ID when deploy.sh sends them, else the
 * settings deploy_telegram_* (staging: production's, kept by ops/staging/sanitize.sql), else the ones
 * every alert uses. Works while the database is down (falls back to .env and the last values read).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/../app/backend.php';
require_once __DIR__ . '/../app/HealthWatchdog.php';
require_once __DIR__ . '/../app/DeployNotice.php';

$deploy = deploy_notice_parse((string)stream_get_contents(STDIN));
if (!in_array($deploy['event'] ?? '', ['start', 'success', 'failed'], true)) {
    fwrite(STDERR, "event must be start, success or failed\n");
    exit(1);
}
$html = deploy_notice_html($deploy);
if (in_array('--dry-run', $argv, true)) {
    echo $html, "\n";
    exit(0);
}

$token = (string)($deploy['bot_token'] ?? '');
$chat = (string)($deploy['chat_id'] ?? '');
if ($token === '' || $chat === '') {
    $pdo = null;
    try {
        $pdo = health_watchdog_db_connect(3);
    } catch (Throwable) {
        // the database is down: .env or the last values the watchdog read
    }
    try {
        $kept = $pdo?->query("SELECT skey, svalue FROM ellsms_settings WHERE skey IN ('deploy_telegram_bot_token', 'deploy_telegram_chat_id')")
            ->fetchAll(PDO::FETCH_KEY_PAIR) ?? [];
        $token = $token !== '' ? $token : (string)($kept['deploy_telegram_bot_token'] ?? '');
        $chat = $chat !== '' ? $chat : (string)($kept['deploy_telegram_chat_id'] ?? '');
    } catch (Throwable) {
        // no settings table to read: the values below
    }
    $target = health_watchdog_telegram_target($pdo, health_watchdog_load_runtime()['telegram'] ?? []);
    $token = $token !== '' ? $token : $target['token'];
    $chat = $chat !== '' ? $chat : $target['chat'];
}
if ($token === '' || $chat === '') {
    fwrite(STDERR, "Telegram is not configured: no deploy message sent.\n");
    exit(0);
}
[$ok, $why, $messageId] = telegram_post_html($token, $chat, $html, [
    'links'    => deploy_notice_links($deploy),
    'silent'   => $deploy['event'] === 'start',
    'reply_to' => (int)($deploy['reply_to'] ?? 0),
]);
if (!$ok) {
    fwrite(STDERR, "Telegram did not take the deploy message: {$why}\n");
    exit(1);
}
echo $messageId, "\n";
