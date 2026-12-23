<?php
/**
 * #35 — low-credit alerts (docs/low-credit-alerts.md).
 *
 * A customer is told by SMS and/or email, and in the panel, when its credit drops below a threshold.
 * Each organization (ellsms_organization_notification_preferences) is in one of three modes, set by a
 * platform admin on the customer's page or by the customer in its profile:
 *  - default: the platform default (settings low_credit_default_*, /admin/alerts); also every
 *             organization without a row;
 *  - custom:  its own threshold and channels;
 *  - off:     no alert.
 * The default reaches only customers in use: owner with panel access who is not a platform admin, and
 * a wallet transaction in the last LOW_CREDIT_DEFAULT_ACTIVE_DAYS days. Otherwise switching it on would
 * send an SMS to every abandoned zero-balance account.
 *
 * Rules (same shape as Vesal's LowCreditNotificationJob):
 *  - balance = the organization's wallet accounts' available_balance (what it can still spend);
 *  - at most one alert per LOW_CREDIT_ALERT_PERIOD_HOURS (default 24) and at most
 *    LOW_CREDIT_ALERT_MAX_COUNT (default 3) alerts while the balance stays low;
 *  - once the balance is back at or above the threshold both counters reset, so the next drop
 *    alerts again.
 *
 * The SMS is an ordinary send of the customer's own (low_credit_alert_send_sms()): from the system line,
 * charged to its credit and shown in its reports.
 *
 * The claim is one conditional UPDATE, so two workers (or a worker and a manual run) can never both
 * send the same alert.
 */

declare(strict_types=1);

function low_credit_alert_period_hours(): int {
    return max(1, (int)env('LOW_CREDIT_ALERT_PERIOD_HOURS', '24'));
}

function low_credit_alert_max_count(): int {
    return max(1, (int)env('LOW_CREDIT_ALERT_MAX_COUNT', '3'));
}

/** Seconds between two passes inside the long-running worker; 0 turns the pass off there. */
function low_credit_alert_check_seconds(): int {
    return max(0, (int)env('LOW_CREDIT_ALERT_CHECK_SECONDS', '300'));
}

const LOW_CREDIT_ALERT_DEFAULT_TEMPLATE =
    "اعتبار شما {credit} ریال میباشد و رو به اتمام است.\nداتیس رایان";

function low_credit_alert_text(string $name, int $credit, int $threshold): string {
    $template = trim((string)setting_fresh('low_credit_alert_template', ''));
    if ($template === '') {
        $template = LOW_CREDIT_ALERT_DEFAULT_TEMPLATE;
    }
    return strtr($template, [
        '{name}'      => $name,
        '{credit}'    => to_persian_digits(number_format($credit)),
        '{threshold}' => to_persian_digits(number_format($threshold)),
    ]);
}

const LOW_CREDIT_DEFAULT_THRESHOLD = 500000;
const LOW_CREDIT_DEFAULT_ACTIVE_DAYS = 30;

/**
 * The platform default. Off until an admin saves it. $fresh for the long-running worker, which must see
 * an admin's change without a restart.
 *
 * @return array{enabled:bool, threshold:int, sms:bool, email:bool}
 */
function low_credit_default(bool $fresh = false): array {
    $get = $fresh ? 'setting_fresh' : 'setting';
    $threshold = (int)$get('low_credit_default_threshold', (string)LOW_CREDIT_DEFAULT_THRESHOLD);
    return [
        'enabled'   => $get('low_credit_default_enabled', '0') === '1' && $threshold > 0,
        'threshold' => $threshold,
        'sms'       => $get('low_credit_default_sms', '1') === '1',
        'email'     => $get('low_credit_default_email', '0') === '1',
    ];
}

function low_credit_default_save(bool $enabled, string $threshold, bool $sms, bool $email, int $actorUserId): bool {
    $value = (int)profile_normalize_digits($threshold);
    if ($value <= 0) {
        return false;
    }
    set_setting('low_credit_default_threshold', (string)$value);
    set_setting('low_credit_default_sms', $sms ? '1' : '0');
    set_setting('low_credit_default_email', $email ? '1' : '0');
    set_setting('low_credit_default_enabled', $enabled ? '1' : '0');
    audit($actorUserId, 'low_credit.default_update', 'enabled=' . (int)$enabled . " threshold={$value} sms=" . (int)$sms . ' email=' . (int)$email);
    return true;
}

/** 'default', 'custom' or 'off' for one organization's preferences (profile_notifications_get()). */
function low_credit_mode(array $prefs): string {
    if ((int)$prefs['low_credit_use_default'] === 1) {
        return 'default';
    }
    return (int)$prefs['low_credit_alert_enabled'] === 1 ? 'custom' : 'off';
}

/** The threshold in force for an organization; 0 when it gets no alert. */
function low_credit_threshold_for(array $prefs, array $default): int {
    return match (low_credit_mode($prefs)) {
        'default' => $default['enabled'] ? $default['threshold'] : 0,
        'custom'  => (int)$prefs['low_credit_threshold'],
        default   => 0,
    };
}

/**
 * How many active organizations are in each mode, for the admin card.
 *
 * @return array{default:int, custom:int, off:int}
 */
function low_credit_mode_counts(PDO $db): array {
    $counts = ['default' => 0, 'custom' => 0, 'off' => 0];
    $rows = $db->query(
        "SELECT COALESCE(p.low_credit_use_default, 1) AS low_credit_use_default,
                COALESCE(p.low_credit_alert_enabled, 0) AS low_credit_alert_enabled, COUNT(*) AS n
         FROM ellsms_organizations o
         LEFT JOIN ellsms_organization_notification_preferences p ON p.organization_id = o.id
         WHERE o.status = 'active' GROUP BY 1, 2"
    );
    foreach ($rows as $row) {
        $counts[low_credit_mode($row)] += (int)$row['n'];
    }
    return $counts;
}

/**
 * Organizations that have an alert in force, with their current spendable balance; threshold and
 * channels are already the ones in force (the default's or their own).
 */
function low_credit_alert_candidates(PDO $db, ?array $default = null): array {
    $default ??= low_credit_default(true);
    $followsDefault = $default['enabled']
        ? "(COALESCE(p.low_credit_use_default, 1) = 1
            AND EXISTS (SELECT 1 FROM ellsms_organization_memberships m
                        JOIN ellsms_meta em ON em.user_id = m.user_id AND em.panel_access = 1 AND em.is_admin = 0
                        WHERE m.organization_id = o.id AND m.role = 'owner' AND m.status = 'active')
            AND EXISTS (SELECT 1 FROM ellsms_wallet_accounts wa
                        JOIN ellsms_wallet_transactions t ON t.user_id = wa.user_id
                         AND t.created_at >= CURRENT_TIMESTAMP - INTERVAL " . LOW_CREDIT_DEFAULT_ACTIVE_DAYS . " DAY
                        WHERE wa.organization_id = o.id))"
        : '0 = 1';
    $rows = $db->query(
        "SELECT o.id AS organization_id, COALESCE(p.low_credit_use_default, 1) AS low_credit_use_default,
                COALESCE(p.low_credit_threshold, 0) AS low_credit_threshold,
                COALESCE(p.sms_alert_enabled, 0) AS sms_alert_enabled, COALESCE(p.email_alert_enabled, 0) AS email_alert_enabled,
                COALESCE(p.alert_mobile, '') AS alert_mobile, COALESCE(p.alert_email, '') AS alert_email,
                COALESCE(p.low_credit_alert_count, 0) AS low_credit_alert_count, p.last_low_credit_alert_at,
                o.name AS organization_name,
                COALESCE((SELECT SUM(w.available_balance) FROM ellsms_wallet_accounts w
                          WHERE w.organization_id = o.id), 0) AS balance
         FROM ellsms_organizations o
         LEFT JOIN ellsms_organization_notification_preferences p ON p.organization_id = o.id
         WHERE o.status = 'active'
           AND ((p.low_credit_use_default = 0 AND p.low_credit_alert_enabled = 1 AND p.low_credit_threshold > 0)
                OR {$followsDefault})
         ORDER BY o.id"
    )->fetchAll();
    foreach ($rows as &$row) {
        if ((int)$row['low_credit_use_default'] === 1) {
            $row['low_credit_threshold'] = $default['threshold'];
            $row['sms_alert_enabled'] = (int)$default['sms'];
            $row['email_alert_enabled'] = (int)$default['email'];
        }
    }
    return $rows;
}

function low_credit_alert_owner(PDO $db, int $organizationId): ?array {
    $st = $db->prepare(
        "SELECT user_id FROM ellsms_organization_memberships
         WHERE organization_id = ? AND role = 'owner' AND status = 'active' ORDER BY id LIMIT 1"
    );
    $st->execute([$organizationId]);
    $userId = $st->fetchColumn();
    if ($userId === false) {
        return null;
    }
    return backend_find_user_by_id((int)$userId);
}

/**
 * Atomically takes the right to send one alert now. False when another process just sent one, the
 * period has not passed yet, or the cap is reached.
 */
function low_credit_alert_claim(PDO $db, int $organizationId): bool {
    $st = $db->prepare(
        'UPDATE ellsms_organization_notification_preferences
         SET last_low_credit_alert_at = CURRENT_TIMESTAMP, low_credit_alert_count = low_credit_alert_count + 1
         WHERE organization_id = ? AND (low_credit_use_default = 1 OR low_credit_alert_enabled = 1)
           AND low_credit_alert_count < ?
           AND (last_low_credit_alert_at IS NULL OR last_low_credit_alert_at <= CURRENT_TIMESTAMP - INTERVAL ? HOUR)'
    );
    $st->execute([$organizationId, low_credit_alert_max_count(), low_credit_alert_period_hours()]);
    return $st->rowCount() === 1;
}

/**
 * Sends the alert as the customer's own message, through dispatch_message(): priced, charged to $owner,
 * counted in the plan quota and listed in the reports like any other send. The system line is granted for
 * this one call; the customer still cannot send from it. A customer who cannot pay for it gets no SMS
 * (the panel notice and the email still go out).
 *
 * The line is read fresh so that the long-running worker follows a change on «تنظیمات» without a restart.
 */
function low_credit_alert_send_sms(string $mobile, string $text, ?array $owner, int $organizationId): bool {
    $number = normalize_msisdn($mobile);
    $line = normalize_originator((string)setting_fresh('default_originator', ''));
    if ($owner === null || $number === null || $line === null) {
        Logger::warning('low_credit_alert.sms_not_possible', ['organization_id' => $organizationId, 'has_line' => $line !== null]);
        return false;
    }
    $user = [
        'id' => (int)$owner['id'], 'role' => $owner['is_admin'] ? 'admin' : 'user', 'credit' => $owner['credit'],
        'originator' => $owner['originator'], 'organization_id' => $organizationId,
    ];
    // Random, not derived from the alert count: the count restarts after a top-up, and a repeated
    // reference would be taken for a replay and never sent. low_credit_alert_claim() is what stops doubles.
    $ref = $organizationId . ':' . bin2hex(random_bytes(6));
    [$ok, $info] = send_context_with(['channel' => 'alert'], static fn(): array => shared_otp_with_line($line, static fn(): array =>
        dispatch_message($user, $line, [$number], $text, null, 'low_credit_alert', $ref, 'transactional')));
    if (!$ok) {
        Logger::warning('low_credit_alert.sms_failed', ['organization_id' => $organizationId, 'reason' => $info]);
    }
    return (bool)$ok;
}

/** The most customers named in one Telegram message (Telegram refuses more than 4096 characters). */
const LOW_CREDIT_ALERT_TELEGRAM_MAX = 25;

/**
 * Pure: the admins' Telegram message for the customers alerted in one pass — one message however many
 * there are, so switching the default on does not flood the chat.
 *
 * @param list<array{user_id:int, username:string, name:string, balance:int, threshold:int, sms:?bool}> $alerted
 */
function low_credit_alert_telegram_text(array $alerted): string {
    $lines = ['💳 اعتبار کم مشتری' . (count($alerted) > 1 ? ' (' . to_persian_digits((string)count($alerted)) . ' مشتری)' : '')];
    foreach (array_slice($alerted, 0, LOW_CREDIT_ALERT_TELEGRAM_MAX) as $a) {
        $who = mb_substr($a['name'], 0, 60) . ($a['username'] !== '' ? ' (' . $a['username'] . ')' : '');
        $sms = $a['sms'] === null ? '' : ($a['sms'] ? ' — پیامک ارسال شد' : ' — پیامک ارسال نشد');
        $lines[] = $who . ': ' . to_persian_digits(number_format($a['balance'])) . ' ریال، حد هشدار '
            . to_persian_digits(number_format($a['threshold'])) . ' ریال' . $sms;
    }
    $more = count($alerted) - LOW_CREDIT_ALERT_TELEGRAM_MAX;
    if ($more > 0) {
        $lines[] = 'و ' . to_persian_digits((string)$more) . ' مشتری دیگر';
    }
    return implode("\n", $lines);
}

/** Tells the admins' alert chat (telegram_chat_id). A failure is logged and never stops the pass. */
function low_credit_alert_notify_telegram(array $alerted, ?callable $sendTelegram = null): void {
    if ($alerted === [] || ($sendTelegram === null && !telegram_configured())) {
        return;
    }
    $sendTelegram ??= 'telegram_send_message';
    $options = count($alerted) === 1 && $alerted[0]['user_id'] > 0
        ? ['links' => ['👤 باز کردن مشتری' => '/users.php?edit=' . $alerted[0]['user_id']]] : [];
    try {
        [$ok, $info] = $sendTelegram(low_credit_alert_telegram_text($alerted), $options);
        if (!$ok) {
            Logger::warning('low_credit_alert.telegram_failed', ['reason' => $info]);
        }
    } catch (Throwable $e) {
        Logger::error('low_credit_alert.telegram_failed', ['exception' => $e]);
    }
}

/**
 * One pass. $sendSms / $sendEmail / $sendTelegram are replaced by tests.
 *
 * @return array{checked:int, low:int, sent:int, reset:int, would_send:list<int>}
 */
function low_credit_alerts_run(bool $dryRun = false, ?callable $sendSms = null, ?callable $sendEmail = null, ?callable $sendTelegram = null): array {
    $db = db();
    $sendSms ??= 'low_credit_alert_send_sms';
    $sendEmail ??= 'notification_send_email';
    $summary = ['checked' => 0, 'low' => 0, 'sent' => 0, 'reset' => 0, 'would_send' => []];
    $alerted = [];

    foreach (low_credit_alert_candidates($db) as $row) {
        $summary['checked']++;
        $organizationId = (int)$row['organization_id'];
        $threshold = (int)$row['low_credit_threshold'];
        $balance = (int)$row['balance'];

        if ($balance >= $threshold) {
            // Topped up (or never low): re-arm the alert for the next drop.
            if (!$dryRun && ((int)$row['low_credit_alert_count'] > 0 || $row['last_low_credit_alert_at'] !== null)) {
                $db->prepare('UPDATE ellsms_organization_notification_preferences
                              SET low_credit_alert_count = 0, last_low_credit_alert_at = NULL WHERE organization_id = ?')
                   ->execute([$organizationId]);
                $summary['reset']++;
            }
            continue;
        }
        $summary['low']++;

        if ($dryRun) {
            $lastAt = $row['last_low_credit_alert_at'] !== null ? strtotime((string)$row['last_low_credit_alert_at']) : false;
            $due = (int)$row['low_credit_alert_count'] < low_credit_alert_max_count()
                && ($lastAt === false || $lastAt <= time() - low_credit_alert_period_hours() * 3600);
            if ($due) {
                $summary['would_send'][] = $organizationId;
            }
            continue;
        }

        if ((int)$row['low_credit_use_default'] === 1) {
            // A customer who never opened these settings has no row yet; the claim needs one.
            $db->prepare('INSERT IGNORE INTO ellsms_organization_notification_preferences (organization_id, low_credit_use_default) VALUES (?, 1)')
               ->execute([$organizationId]);
        }
        if (!low_credit_alert_claim($db, $organizationId)) {
            continue;
        }

        $owner = low_credit_alert_owner($db, $organizationId);
        $name = trim((string)($row['organization_name'] ?? ''));
        if ($owner !== null) {
            $personal = trim(($owner['first_name'] ?? '') . ' ' . ($owner['last_name'] ?? ''));
            $name = $personal !== '' ? $personal : $name;
        }
        $text = low_credit_alert_text($name !== '' ? $name : 'مشترک', $balance, $threshold);
        $title = 'اعتبار کم';

        $smsOk = null;
        $emailOk = null;
        try {
            if ((int)$row['sms_alert_enabled'] === 1) {
                $mobile = trim((string)$row['alert_mobile']) !== '' ? (string)$row['alert_mobile'] : (string)($owner['mobile'] ?? '');
                $smsOk = $mobile !== '' && (bool)$sendSms($mobile, $text, $owner, $organizationId);
            }
            if ((int)$row['email_alert_enabled'] === 1) {
                $email = trim((string)$row['alert_email']) !== '' ? (string)$row['alert_email'] : (string)($owner['email'] ?? '');
                $emailOk = $email !== '' && (bool)$sendEmail($email, $title, $text);
            }
            if ($owner !== null) {
                notification_insert_panel((int)$owner['id'], $organizationId, 'credit.low', $title, $text, '/buy-credit.php', 'warning');
            }
            if (setting_fresh('low_credit_alert_notify_admins', '0') === '1') {
                notification_dispatch_admins('credit.low', $title, ($row['organization_name'] ?? '') . ' — ' . $text, '', 'warning');
            }
        } catch (Throwable $e) {
            Logger::error('low_credit_alert.send_failed', ['organization_id' => $organizationId, 'exception' => $e]);
        }

        $summary['sent']++;
        $alerted[] = [
            'user_id' => (int)($owner['id'] ?? 0), 'username' => (string)($owner['username'] ?? ''),
            'name' => $name !== '' ? $name : 'مشترک', 'balance' => $balance, 'threshold' => $threshold, 'sms' => $smsOk,
        ];
        Metrics::increment('low_credit_alert.sent');
        Logger::info('low_credit_alert.sent', [
            'organization_id' => $organizationId, 'balance' => $balance, 'threshold' => $threshold,
            'sms' => $smsOk, 'email' => $emailOk,
        ]);
        audit($owner !== null ? (int)$owner['id'] : 0, 'credit.low_alert_sent',
            "org=#{$organizationId} balance={$balance} threshold={$threshold} sms=" . var_export($smsOk, true) . ' email=' . var_export($emailOk, true));
    }
    low_credit_alert_notify_telegram($alerted, $sendTelegram);

    return $summary;
}
