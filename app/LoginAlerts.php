<?php
/**
 * ELLSMS — a short Telegram message for every sign-in to the panel, with the IP (docs/login-alerts.md).
 *
 * Reads the sign-ins that audit() already records, past a cursor, from the scheduler job `login-alerts`
 * every minute. Signing in never waits for Telegram, and a message Telegram did not take is sent at the
 * next run. Sign-ins that come together share one message.
 *
 * Settings (ellsms_settings): login_alerts_enabled ('1' / '0', /admin/alerts, default LOGIN_ALERTS),
 * login_alerts_last_audit_id (the cursor).
 */
declare(strict_types=1);

require_once __DIR__ . '/telegram.php';

/** audit() action => how the message names it. */
const LOGIN_ALERT_ACTIONS = ['login' => '', 'login_2fa' => '', 'login_totp' => '', 'mobile.login' => 'اپ موبایل'];
const LOGIN_ALERT_CURSOR = 'login_alerts_last_audit_id';
const LOGIN_ALERT_PER_MESSAGE = 20;
const LOGIN_ALERT_MESSAGES_PER_RUN = 5;

function login_alerts_enabled(): bool {
    return (string)setting_fresh('login_alerts_enabled', env('LOGIN_ALERTS', '1')) !== '0';
}

/**
 * Pure: one short message for the given sign-ins.
 *
 * @param list<array{user_id:int, username:string, name:string, ip:string, via:string, at:int}> $logins
 */
function login_alert_text(array $logins): string {
    $count = count($logins);
    $lines = ['🔑 ورود به پنل' . ($count > 1 ? ' (' . to_persian_digits((string)$count) . ' ورود)' : '')];
    foreach ($logins as $l) {
        $who = $l['username'] !== '' ? $l['username'] : '#' . $l['user_id'];
        $name = mb_substr($l['name'], 0, 60);
        $time = (new DateTimeImmutable('@' . $l['at']))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('H:i');
        $lines[] = $who . ($name !== '' && $name !== $who ? " ({$name})" : '') . ' — ' . $l['ip']
            . ' — ' . to_persian_digits($time) . ($l['via'] !== '' ? ' — ' . $l['via'] : '');
    }
    return implode("\n", $lines);
}

/**
 * One pass. While switched off, without a Telegram chat, and on the very first run, only the cursor
 * moves, so switching alerts on never sends old sign-ins.
 *
 * @param ?callable $send replaced by tests; same contract as telegram_send_message()
 * @return array{sent:int, ok:bool, error:string} sign-ins announced
 */
function login_alerts_run(?callable $send = null): array {
    $db = db();
    // Rows of the last two seconds wait for the next run: a lower id may still be uncommitted.
    $upTo = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM ellsms_audit_log WHERE created_at <= NOW() - INTERVAL 2 SECOND')->fetchColumn();
    $cursor = setting_fresh(LOGIN_ALERT_CURSOR);
    if ($cursor === null || !login_alerts_enabled() || ($send === null && !telegram_configured())) {
        set_setting(LOGIN_ALERT_CURSOR, (string)max($upTo, (int)$cursor));
        return ['sent' => 0, 'ok' => true, 'error' => ''];
    }

    $send ??= 'telegram_send_message';
    $cursor = (int)$cursor;
    $sent = 0;
    $marks = implode(',', array_fill(0, count(LOGIN_ALERT_ACTIONS), '?'));
    $st = $db->prepare(
        "SELECT id, user_id, action, ip, UNIX_TIMESTAMP(created_at) AS at FROM ellsms_audit_log
         WHERE id > ? AND id <= ? AND action IN ({$marks}) ORDER BY id LIMIT " . LOGIN_ALERT_PER_MESSAGE
    );
    for ($i = 0; $i < LOGIN_ALERT_MESSAGES_PER_RUN; $i++) {
        $st->execute([$cursor, $upTo, ...array_keys(LOGIN_ALERT_ACTIONS)]);
        $rows = $st->fetchAll();
        if ($rows === []) {
            break;
        }
        $users = backend_users_by_ids(array_column($rows, 'user_id'));
        $logins = array_map(static function (array $r) use ($users): array {
            $u = $users[(int)$r['user_id']] ?? [];
            return [
                'user_id' => (int)$r['user_id'],
                'username' => (string)($u['username'] ?? ''),
                'name' => trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')),
                'ip' => (string)$r['ip'],
                'via' => LOGIN_ALERT_ACTIONS[$r['action']] ?? '',
                'at' => (int)$r['at'],
            ];
        }, $rows);

        [$ok, $info] = $send(login_alert_text($logins), []);
        if (!$ok) {
            Logger::warning('login_alerts.telegram_failed', ['reason' => $info]);
            return ['sent' => $sent, 'ok' => false, 'error' => (string)$info];
        }
        $cursor = (int)$rows[array_key_last($rows)]['id'];
        set_setting(LOGIN_ALERT_CURSOR, (string)$cursor);
        $sent += count($rows);
        if (count($rows) < LOGIN_ALERT_PER_MESSAGE) {
            break;
        }
    }
    if ($i < LOGIN_ALERT_MESSAGES_PER_RUN && $upTo > $cursor) {
        set_setting(LOGIN_ALERT_CURSOR, (string)$upTo); // nothing left before it: skip other audit rows next time
    }
    return ['sent' => $sent, 'ok' => true, 'error' => ''];
}
