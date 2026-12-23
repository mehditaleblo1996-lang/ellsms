<?php
/**
 * «هزینه‌ی تأیید لغو / دریافت مجدد» — the confirmation SMS of an "11" / "12" that the GATEWAY sends
 * itself, charged to the customer of the line (docs/line-optouts.md).
 *
 * Off by default, per gateway (ellsms_sms_gateways.optout_confirm_by_gateway). When it is on for the
 * gateway a keyword message came in through:
 *
 *  - ELLSMS sends no confirmation of its own (app/LineOptouts.php) — the recipient would get two;
 *  - the payer is charged optout_confirm_parts (1–3) parts at their own Persian SMS price;
 *  - the message is written to ellsms_message_attempts like any other sent one, so every report that
 *    counts messages and parts counts it;
 *  - every "11" and "12" is charged, repeats included, and each inbound message exactly once
 *    (PK inbound_message_id + the ledger's idempotency key).
 *
 * No credit: the opt-out itself always takes effect. The amount stays 'pending' (a debt) and
 * line_optout_charges_collect() takes it once the account has enough credit again.
 *
 * WHO PAYS (line_optout_charge_payer()): a line only its owner uses — the owner. A line several
 * customers send from (shared, shared-service / OTP pool, an organization's, or without an owner) — the
 * customer who last messaged that recipient from it within line_optout_shared_days (default 7; 0 = never
 * look, always the owner), else the owner. A "12" there is paid by whoever paid the recipient's last
 * "11". When nobody can be named the platform bears it: a 'no_payer' row, no charge.
 *
 * Schema: db/migrations/2026_12_30_gateway_optout_confirm.sql. Before it runs the feature is off.
 */

declare(strict_types=1);

/** reference_type of the ledger entry, the price snapshot and the message row. */
const LINE_OPTOUT_REF_TYPE = 'line_optout';
const LINE_OPTOUT_CONFIRM_PARTS_MAX = 3;
const LINE_OPTOUT_SHARED_DAYS_DEFAULT = 7;
const LINE_OPTOUT_SHARED_DAYS_MAX = 90;
/** The text shown for the message in reports: what the gateway really wrote is not known to ELLSMS. */
const LINE_OPTOUT_CHARGE_TEXTS = [
    'stop'  => 'پیامک تأیید لغو (۱۱) که درگاه برای گیرنده فرستاد',
    'start' => 'پیامک تأیید دریافت مجدد (۱۲) که درگاه برای گیرنده فرستاد',
];

/** gateway id => parts, for the gateways that send the confirmation themselves. Cached like the gateway versions. */
function line_optout_gateway_confirm_map(): array {
    $cached = $GLOBALS['__line_optout_confirm_map'] ?? null;
    $ttl = gateway_version_check_seconds();
    if (is_array($cached) && $ttl > 0 && time() - (int)($GLOBALS['__line_optout_confirm_map_at'] ?? 0) < $ttl) {
        return $cached;
    }
    $map = [];
    try {
        foreach (db()->query('SELECT id, optout_confirm_parts FROM ellsms_sms_gateways WHERE optout_confirm_by_gateway = 1') as $row) {
            $map[(int)$row['id']] = max(1, min(LINE_OPTOUT_CONFIRM_PARTS_MAX, (int)$row['optout_confirm_parts']));
        }
    } catch (PDOException) {
        $map = []; // before the migration: off everywhere
    }
    $GLOBALS['__line_optout_confirm_map'] = $map;
    $GLOBALS['__line_optout_confirm_map_at'] = time();
    return $map;
}

function line_optout_charges_cache_reset(): void {
    unset($GLOBALS['__line_optout_confirm_map'], $GLOBALS['__line_optout_confirm_map_at'], $GLOBALS['__line_optout_shared_lines']);
}

/** Whether the migration has run (admin card, reports). */
function line_optout_charges_available(): bool {
    static $has = false;
    if (!$has) {
        try {
            db()->query('SELECT 1 FROM ellsms_line_optout_charges LIMIT 0');
            $has = true;
        } catch (PDOException) {
            return false;
        }
    }
    return true;
}

/** Saves a gateway's option from the admin form. @return array{ok:bool, error?:string} */
function line_optout_gateway_confirm_save(array $me, int $gatewayId, bool $enabled, string $parts): array {
    if (!line_optout_charges_available()) {
        return ['ok' => false, 'error' => 'ابتدا مایگریشن 2026_12_30_gateway_optout_confirm.sql را اجرا کنید.'];
    }
    if (preg_match('/^[1-' . LINE_OPTOUT_CONFIRM_PARTS_MAX . ']$/D', $parts) !== 1) {
        return ['ok' => false, 'error' => 'تعداد پارت باید ۱، ۲ یا ۳ باشد.'];
    }
    db()->prepare('UPDATE ellsms_sms_gateways SET optout_confirm_by_gateway = ?, optout_confirm_parts = ? WHERE id = ?')
        ->execute([$enabled ? 1 : 0, (int)$parts, $gatewayId]);
    gateway_bump_version($gatewayId, 'gateway.optout_confirm', (int)$me['id'], json_encode(['enabled' => $enabled, 'parts' => (int)$parts]) ?: '');
    line_optout_charges_cache_reset();
    return ['ok' => true];
}

/**
 * The gateway of this keyword message when that gateway confirms by itself, else null: the gateway it
 * was received through when that is recorded, else the one the line sends through.
 *
 * @return array{gateway_id:int, parts:int}|null
 */
function line_optout_confirming_gateway(int $inboundId, string $line): ?array {
    $map = line_optout_gateway_confirm_map();
    if ($map === []) return null;
    $gatewayId = 0;
    if (inbound_ellsms_store_available()) {
        $st = db()->prepare('SELECT gateway_id FROM ellsms_inbound_messages WHERE id = ?');
        $st->execute([$inboundId]);
        $gatewayId = (int)$st->fetchColumn();
    }
    if ($gatewayId <= 0) $gatewayId = sms_gateway_id_for_sender($line);
    return isset($map[$gatewayId]) ? ['gateway_id' => $gatewayId, 'parts' => $map[$gatewayId]] : null;
}

/* ==========================================================================
   Who pays
   ========================================================================== */

function line_optout_shared_days(): int {
    $days = line_optout_setting('line_optout_shared_days', (string)LINE_OPTOUT_SHARED_DAYS_DEFAULT);
    return ctype_digit($days) ? min(LINE_OPTOUT_SHARED_DAYS_MAX, (int)$days) : LINE_OPTOUT_SHARED_DAYS_DEFAULT;
}

/** Whether customers other than one owner may send from $line. Cached for 30 seconds per line. */
function line_optout_line_is_shared(string $line): bool {
    $cached = $GLOBALS['__line_optout_shared_lines'][$line] ?? null;
    if ($cached !== null && time() - $cached[1] < 30) return $cached[0];
    $shared = isset(shared_line_numbers()[$line]);
    if (!$shared) {
        $st = db()->prepare('SELECT assigned_user_id, organization_id,
                                    EXISTS (SELECT 1 FROM ellsms_number_shares s WHERE s.number_id = n.id) AS shares
                             FROM ellsms_numbers n WHERE number = ?');
        $st->execute([$line]);
        $row = $st->fetch();
        $shared = !$row || $row['assigned_user_id'] === null || $row['organization_id'] !== null || (int)$row['shares'] === 1;
    }
    $GLOBALS['__line_optout_shared_lines'][$line] = [$shared, time()];
    return $shared;
}

/** The one account $line belongs to: its assigned user, else the only account whose own line it is; 0 = none. */
function line_optout_line_owner(string $line): int {
    $st = db()->prepare('SELECT assigned_user_id FROM ellsms_numbers WHERE number = ?');
    $st->execute([$line]);
    $owner = (int)$st->fetchColumn();
    if ($owner > 0) return $owner;
    $st = db()->prepare('SELECT user_id FROM ellsms_meta WHERE originator = ? LIMIT 2');
    $st->execute([$line]);
    $users = $st->fetchAll(PDO::FETCH_COLUMN);
    return count($users) === 1 ? (int)$users[0] : 0;
}

/**
 * Called after every accepted send: on a line several customers use, remembers who messaged each
 * recipient last. Nothing is written while no gateway has the option on. Never fails a send.
 */
function line_optout_remember_sender(int $userId, string $originator, array $destinations): void {
    try {
        if ($userId <= 0 || $destinations === [] || line_optout_gateway_confirm_map() === [] || line_optout_shared_days() === 0) return;
        $line = normalize_originator($originator);
        if ($line === null || !line_optout_line_is_shared($line)) return;
        $priceRow = gateway_price_row_override();
        $mobiles = array_unique(array_map('strval', $destinations));
        sort($mobiles); // one lock order for concurrent workers
        foreach (array_chunk($mobiles, 500) as $chunk) {
            $params = [];
            foreach ($chunk as $mobile) array_push($params, $line, mb_substr($mobile, 0, 20), $userId, $priceRow);
            db()->prepare('INSERT INTO ellsms_line_last_senders (originator, mobile, user_id, price_row, sent_at) VALUES '
                . implode(',', array_fill(0, count($chunk), '(?,?,?,?,NOW())'))
                . ' ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), price_row = VALUES(price_row), sent_at = VALUES(sent_at)')->execute($params);
        }
    } catch (Throwable $t) {
        Logger::warning('line_optout.remember_sender_failed', ['originator' => $originator, 'exception' => $t]);
    }
}

/**
 * Who pays for the confirmation of $mobile's $action on $line (see the file header); null = nobody.
 *
 * @return array{user:array, price_row:?int}|null
 */
function line_optout_charge_payer(string $line, string $mobile, string $action): ?array {
    $candidates = [];
    if (line_optout_line_is_shared($line) && ($days = line_optout_shared_days()) > 0) {
        $st = db()->prepare("SELECT user_id, price_row FROM ellsms_line_last_senders
                             WHERE originator = ? AND mobile = ? AND sent_at >= NOW() - INTERVAL {$days} DAY");
        $st->execute([$line, $mobile]);
        $last = $st->fetch() ?: null;
        if ($action === 'start') {
            $st = db()->prepare("SELECT user_id FROM ellsms_line_optout_charges
                                 WHERE originator = ? AND mobile = ? AND action = 'stop' AND user_id IS NOT NULL
                                 ORDER BY inbound_message_id DESC LIMIT 1");
            $st->execute([$line, $mobile]);
            $stopPayer = (int)$st->fetchColumn();
            if ($stopPayer > 0) {
                $row = $last !== null && (int)$last['user_id'] === $stopPayer ? $last['price_row'] : null;
                $candidates[] = [$stopPayer, $row];
            }
        }
        if ($last !== null) $candidates[] = [(int)$last['user_id'], $last['price_row']];
    }
    $candidates[] = [line_optout_line_owner($line), null];
    foreach ($candidates as [$userId, $priceRow]) {
        $user = backend_find_user_by_id((int)$userId);
        if ($user !== null && empty($user['deleted'])) {
            return ['user' => $user, 'price_row' => $priceRow !== null ? (int)$priceRow : null];
        }
    }
    return null;
}

/* ==========================================================================
   Charging
   ========================================================================== */

/**
 * Records and charges the confirmation $gateway sent for inbound message $inboundId. The charge row,
 * the message row and the price snapshot are one transaction; the money is then taken by
 * line_optout_charge_collect_one(), which leaves the row a debt when there is no credit. Returns the
 * row's status, or null when this message was already recorded.
 */
function line_optout_charge_record(int $inboundId, string $line, string $mobile, string $action, array $gateway): ?string {
    $payer = line_optout_charge_payer($line, $mobile, $action);
    $userId = $payer !== null ? (int)$payer['user']['id'] : null;
    $isAdmin = $payer !== null && !empty($payer['user']['is_admin']);
    $parts = (int)$gateway['parts'];
    $priced = null;
    $status = 'no_payer';
    if ($payer !== null) {
        $price = static fn(): array => sms_pricing_price_messages(
            [['mobile' => $mobile, 'segments' => $parts, 'encoding' => 'fa']], $line, null, null, $isAdmin, $userId
        );
        $priced = $payer['price_row'] !== null ? gateway_price_with_row($payer['price_row'], $price) : $price();
        $status = !$priced['ok'] ? 'unpriced' : ((int)$priced['total_cost'] === 0 ? 'free' : 'pending');
    }
    $amount = $status === 'pending' ? (int)$priced['total_cost'] : 0;

    $recorded = db_transaction(static function (PDO $db) use ($inboundId, $userId, $line, $mobile, $action, $gateway, $parts, $amount, $status, $priced): bool {
        $st = $db->prepare('INSERT INTO ellsms_line_optout_charges
                              (inbound_message_id, user_id, originator, mobile, action, gateway_id, parts, amount, status)
                            VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE inbound_message_id = inbound_message_id');
        $st->execute([$inboundId, $userId, $line, $mobile, $action, $gateway['gateway_id'], $parts, $amount, $status]);
        if ($st->rowCount() !== 1) return false;
        if ($userId === null) return true;
        $organizationId = user_default_organization_id($userId);
        $attemptId = line_optout_charge_message($db, $organizationId, $userId, $inboundId, $line, $mobile, $action, $gateway, $priced);
        $db->prepare('UPDATE ellsms_line_optout_charges SET attempt_id = ? WHERE inbound_message_id = ?')->execute([$attemptId, $inboundId]);
        if ($priced['ok']) {
            // What the message cost and, down a reseller chain, what each account on it pays.
            sms_price_snapshot_record($priced, $organizationId, $userId, LINE_OPTOUT_REF_TYPE, (string)$inboundId);
        }
        return true;
    });
    if (!$recorded) return null;
    if (in_array($status, ['no_payer', 'unpriced'], true)) {
        Logger::warning('line_optout.charge_' . $status, ['line' => $line, 'inbound_message_id' => $inboundId, 'user_id' => $userId]);
    }
    if ($status === 'pending' && line_optout_charge_collect_one($inboundId)) $status = 'charged';
    Metrics::increment('line_optout.confirm_charge', 1, ['status' => $status]);
    return $status;
}

/**
 * The confirmation as a sent message in ellsms_message_attempts, which every message report reads. It
 * has no provider id (the gateway never told ELLSMS about it), so it is never polled for delivery.
 */
function line_optout_charge_message(PDO $db, ?int $organizationId, int $userId, int $inboundId, string $line, string $mobile, string $action, array $gateway, array $priced): int {
    $entry = $priced['per_mobile'][$mobile] ?? [];
    $row = [
        'organization_id' => $organizationId, 'user_id' => $userId,
        'reference_type' => LINE_OPTOUT_REF_TYPE, 'reference_id' => (string)$inboundId,
        'status' => 'accepted', 'error_code' => '', 'gateway_id' => $gateway['gateway_id'],
        'route_id' => $entry['route_id'] ?? null, 'operator_id' => $entry['operator_id'] ?? null,
        'destination' => $mobile, 'delivery_status' => 'sent',
    ];
    if (backend_message_attempts_have_report_columns()) $row += ['originator' => $line, 'content' => LINE_OPTOUT_CHARGE_TEXTS[$action]];
    if (message_parts_available('ellsms_message_attempts')) $row['parts'] = $gateway['parts'];
    if (send_channel_column_available('ellsms_message_attempts')) $row['send_channel'] = 'optout';
    if (delivery_billing_available()) $row['charged_credits'] = 0; // set when the money is taken
    $db->prepare('INSERT INTO ellsms_message_attempts (' . implode(', ', array_keys($row)) . ', attempted_at, completed_at)
                  VALUES (' . implode(',', array_fill(0, count($row), '?')) . ', NOW(), NOW())')->execute(array_values($row));
    return (int)$db->lastInsertId();
}

/** Takes one pending charge from its account. False when there is still not enough credit (or it is not pending). */
function line_optout_charge_collect_one(int $inboundId): bool {
    return db_transaction(static function (PDO $db) use ($inboundId): bool {
        $st = $db->prepare("SELECT * FROM ellsms_line_optout_charges WHERE inbound_message_id = ? AND status = 'pending' FOR UPDATE");
        $st->execute([$inboundId]);
        $charge = $st->fetch();
        if (!$charge) return false;
        $amount = (int)$charge['amount'];
        $debit = wallet_debit((int)$charge['user_id'], $amount, 'sms_debit', LINE_OPTOUT_REF_TYPE, (string)$inboundId,
            LINE_OPTOUT_REF_TYPE . ':' . $inboundId, null, ['optout_action' => (string)$charge['action'], 'parts' => (int)$charge['parts']]);
        if (!$debit['ok']) return false;
        $db->prepare("UPDATE ellsms_line_optout_charges SET status = 'charged', charged_at = NOW() WHERE inbound_message_id = ?")->execute([$inboundId]);
        if ($charge['attempt_id'] !== null && delivery_billing_available()) {
            $db->prepare('UPDATE ellsms_message_attempts SET charged_credits = ? WHERE id = ?')->execute([$amount, (int)$charge['attempt_id']]);
        }
        $db->prepare("UPDATE ellsms_sms_price_snapshots SET committed_cost_credits = total_cost_credits, status = 'settled'
                      WHERE reference_type = ? AND reference_id = ?")->execute([LINE_OPTOUT_REF_TYPE, (string)$inboundId]);
        return true;
    });
}

/**
 * Takes the debts of accounts that have enough credit again, oldest first, whatever raised the credit
 * (purchase, transfer, admin, refund). Run by the worker with every auto-reply pass, at most every
 * 15 seconds unless $force. Returns how many were taken.
 */
function line_optout_charges_collect(bool $force = false, int $limit = 200): int {
    static $lastRun = 0;
    if ((!$force && time() - $lastRun < 15) || !line_optout_charges_available()) return 0;
    $lastRun = time();
    $ids = db()->query("SELECT c.inbound_message_id FROM ellsms_line_optout_charges c
                        JOIN ellsms_wallet_accounts w ON w.user_id = c.user_id AND w.available_balance >= c.amount
                        WHERE c.status = 'pending' ORDER BY c.inbound_message_id LIMIT " . max(1, $limit))->fetchAll(PDO::FETCH_COLUMN);
    $taken = 0;
    foreach ($ids as $id) {
        try {
            if (line_optout_charge_collect_one((int)$id)) $taken++;
        } catch (Throwable $t) {
            Logger::error('line_optout.collect_failed', ['inbound_message_id' => (int)$id, 'exception' => $t]);
        }
    }
    // Senders too old to matter for any allowed window.
    db()->exec('DELETE FROM ellsms_line_last_senders WHERE sent_at < NOW() - INTERVAL ' . LINE_OPTOUT_SHARED_DAYS_MAX . ' DAY LIMIT 5000');
    return $taken;
}

/** Whether the confirmation of inbound message $inboundId is still unpaid. */
function line_optout_charge_is_pending(int $inboundId): bool {
    if (!line_optout_charges_available()) return false;
    $st = db()->prepare("SELECT 1 FROM ellsms_line_optout_charges WHERE inbound_message_id = ? AND status = 'pending'");
    $st->execute([$inboundId]);
    return $st->fetchColumn() !== false;
}

/** What an account still owes for confirmations. @return array{count:int, amount:int} */
function line_optout_debt(int $userId): array {
    if (!line_optout_charges_available()) return ['count' => 0, 'amount' => 0];
    $st = db()->prepare("SELECT COUNT(*) c, COALESCE(SUM(amount), 0) a FROM ellsms_line_optout_charges WHERE user_id = ? AND status = 'pending'");
    $st->execute([$userId]);
    $row = $st->fetch();
    return ['count' => (int)$row['c'], 'amount' => (int)$row['a']];
}

/** Pure: a charge's status as shown on /line-optouts.php. @return array{0:string,1:string} label, badge class */
function line_optout_charge_status_label(string $status): array {
    return match ($status) {
        'charged'  => ['کسر شد', 'badge-ok'],
        'pending'  => ['بدهی معوق', 'badge-off'],
        'free'     => ['بدون هزینه', ''],
        'no_payer' => ['بدون مشتری (به عهده‌ی سامانه)', ''],
        'unpriced' => ['تعرفه پیدا نشد', 'badge-off'],
        default    => [$status, ''],
    };
}
