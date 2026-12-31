<?php
/**
 * ELLSMS — the system account («حساب سامانه», id 0): who sends and pays for the platform's own SMS,
 * i.e. sign-in codes and low-credit alerts (docs/system-account.md).
 *
 * It is not a user: there is no user_ row and nobody signs in as it. The panel shows it under the username
 * «notification», which no real account can take. Its id is 0, which the backend
 * never gives to a real account, and it has
 *  - its own wallet (ellsms_wallet_accounts.user_id = 0), charged by an admin on /admin/system-account;
 *  - its own sending line (setting system_sms_originator), or the default line while none is set;
 *  - its own tab in the sent-messages report («پیامک‌های سامانه»), which also holds the codes and alerts
 *    sent before this account existed, recorded under the customer they were for.
 *
 * It pays the general tariff. Without enough credit (or without a price) a low-credit alert is not sent
 * by SMS, but a sign-in code always is, free of charge: an empty wallet must never lock everyone out.
 * Either way the admins get one alert (AlertManager) until a message is paid for again.
 */

declare(strict_types=1);

require_once __DIR__ . '/SendContext.php';

const SYSTEM_ACCOUNT_ID = 0;
const SYSTEM_ACCOUNT_NAME = 'حساب سامانه';
/** Its username, shown wherever a user's is, and its value in a report's user_id parameter: 0 there means everyone. */
const SYSTEM_ACCOUNT_USERNAME = 'notification';
/** A report's parsed user filter when that account is picked (report_user_filter()). */
const SYSTEM_ACCOUNT_FILTER = -1;
/** Send channels (SEND_CHANNELS) sent from the system account. */
const SYSTEM_ACCOUNT_CHANNELS = ['login', 'alert'];
const SYSTEM_ACCOUNT_CREDIT_ALERT = 'system_account:credit';

/** SQL list of the system account's channels, for "col IN (...)". */
function system_account_channels_sql(): string {
    return "('" . implode("','", SYSTEM_ACCOUNT_CHANNELS) . "')";
}

/**
 * One customer's codes and alerts among ellsms_message_attempts (alias $a), as [condition, params]: the
 * ones sent before the system account are recorded under the customer itself, the system account's by
 * ellsms_system_message_users, and those sent before that table by the customer's mobile.
 *
 * @return array{0:string,1:list<int|string>}
 */
function system_account_customer_sql(string $a, int $userId): array {
    $mobile = normalize_msisdn((string)(backend_find_user_by_id($userId)['mobile'] ?? '')) ?? '';
    if (!system_message_users_available()) {
        return ["({$a}.user_id = ? OR ({$a}.user_id = " . SYSTEM_ACCOUNT_ID . " AND {$a}.destination = ?))", [$userId, $mobile]];
    }
    $for = "SELECT 1 FROM ellsms_system_message_users su WHERE su.attempt_id = {$a}.id";
    return ["({$a}.user_id = ? OR ({$a}.user_id = " . SYSTEM_ACCOUNT_ID . " AND (EXISTS ({$for} AND su.user_id = ?)
             OR ({$a}.destination = ? AND NOT EXISTS ({$for})))))", [$userId, $userId, $mobile]];
}

/** Whether 2027_01_09_system_message_users.sql has been applied. Cached per process. */
function system_message_users_available(): bool {
    static $available = null;
    if ($available === null) {
        try {
            db()->query('SELECT 1 FROM ellsms_system_message_users LIMIT 0');
            $available = true;
        } catch (PDOException) {
            $available = false;
        }
    }
    return $available;
}

/** Records that the system account's messages $attemptIds were for user $userId. Never throws. */
function system_message_users_record(array $attemptIds, int $userId): void {
    if ($attemptIds === [] || $userId <= 0 || !system_message_users_available()) return;
    try {
        $st = db()->prepare('INSERT IGNORE INTO ellsms_system_message_users (attempt_id, user_id) VALUES (?, ?)');
        foreach ($attemptIds as $attemptId) $st->execute([(int)$attemptId, $userId]);
    } catch (Throwable $t) {
        Logger::warning('system_account.message_user_failed', ['user_id' => $userId, 'exception' => $t->getMessage()]);
    }
}

/**
 * Who the system account's messages among $rows (ellsms_message_attempts: id, user_id, destination) were
 * for. One sent before that was recorded is matched by mobile number, which several accounts may share.
 *
 * @return array<int, array<int,string>> attempt id => [user id => username]
 */
function system_message_users(array $rows): array {
    $rows = array_filter($rows, static fn(array $r): bool => (int)$r['user_id'] === SYSTEM_ACCOUNT_ID);
    if ($rows === []) return [];
    $ids = array_values(array_unique(array_map(static fn(array $r): int => (int)$r['id'], $rows)));
    $recorded = [];
    if (system_message_users_available()) {
        $st = db()->prepare('SELECT attempt_id, user_id FROM ellsms_system_message_users WHERE attempt_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $recorded = array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }
    $names = backend_usernames_by_ids($recorded);
    $byMobile = backend_usernames_by_mobiles(array_map(static fn(array $r): string => (string)($r['destination'] ?? ''),
        array_filter($rows, static fn(array $r): bool => !isset($recorded[(int)$r['id']]))));
    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $out[$id] = isset($recorded[$id])
            ? [$recorded[$id] => $names[$recorded[$id]] ?? '#' . $recorded[$id]]
            : ($byMobile[normalize_msisdn((string)($r['destination'] ?? '')) ?? ''] ?? []);
    }
    return $out;
}

/** Pure: «برای ali» for one message's users, '' when nobody is known. */
function system_message_users_text(array $users): string {
    return $users === [] ? '' : 'برای ' . implode(' / ', $users);
}

/** $names (user id => username) with the system account's own username added. */
function system_account_names(array $names): array {
    return $names + [SYSTEM_ACCOUNT_ID => SYSTEM_ACCOUNT_USERNAME];
}

/** Pure: whether $username is the system account's, which no real account may take. */
function is_system_account_username(string $username): bool {
    return strcasecmp(trim($username), SYSTEM_ACCOUNT_USERNAME) === 0;
}

/**
 * Pure: an admin report's user_id parameter — 0 for everyone, SYSTEM_ACCOUNT_FILTER for the system
 * account, else a user id. report_user_filter_id() gives the id to match in SQL.
 */
function report_user_filter(mixed $value): int {
    if (!is_scalar($value)) return 0;
    return is_system_account_username((string)$value) ? SYSTEM_ACCOUNT_FILTER : max(0, (int)$value);
}

/** Pure: the account id a non-zero report_user_filter() stands for. */
function report_user_filter_id(int $filter): int {
    return $filter === SYSTEM_ACCOUNT_FILTER ? SYSTEM_ACCOUNT_ID : $filter;
}

/** Pure: the user_id parameter that picks account $userId in a report. */
function report_user_param(int $userId): int|string {
    return $userId === SYSTEM_ACCOUNT_ID ? SYSTEM_ACCOUNT_USERNAME : $userId;
}

/** The system account's <option> in an admin report's user filter. */
function system_account_option(int $filter): string {
    return '<option value="' . SYSTEM_ACCOUNT_USERNAME . '"' . ($filter === SYSTEM_ACCOUNT_FILTER ? ' selected' : '') . '>'
        . e(SYSTEM_ACCOUNT_USERNAME . ' — ' . SYSTEM_ACCOUNT_NAME) . '</option>';
}

/** The line given to this account alone, or null while it uses the default line. */
function system_account_dedicated_line(): ?string {
    return normalize_originator((string)(setting('system_sms_originator', '') ?? ''));
}

/** The line it sends from. Read fresh, so a long-running worker follows a change without a restart. */
function system_account_line(): ?string {
    return normalize_originator((string)setting_fresh('system_sms_originator', ''))
        ?? normalize_originator((string)setting_fresh('default_originator', ''));
}

/** Whether $number is one of the platform's own lines, which no customer sends from. */
function is_system_line(?string $number): bool {
    return $number !== null && $number !== '' && in_array($number, [system_default_originator(), system_account_dedicated_line()], true);
}

/** Why $line cannot become this account's own line, or null when it can. */
function system_account_line_error(string $line): ?string {
    $st = db()->prepare('SELECT n.assigned_user_id, n.organization_id, (SELECT COUNT(*) FROM ellsms_number_shares s WHERE s.number_id = n.id) AS shares
                         FROM ellsms_numbers n WHERE n.number = ?');
    $st->execute([$line]);
    $row = $st->fetch();
    if ($row && ($row['assigned_user_id'] !== null || $row['organization_id'] !== null || (int)$row['shares'] > 0)) {
        return 'این خط به یک مشتری تخصیص داده شده یا با او مشترک است؛ اول آن را از صفحه‌ی «شماره‌ها» آزاد کنید.';
    }
    if (number_shop_ready()) {
        $st = db()->prepare("SELECT 1 FROM ellsms_number_listings l JOIN ellsms_numbers n ON n.id = l.number_id WHERE n.number = ? AND l.state <> 'withdrawn'");
        $st->execute([$line]);
        if ($st->fetchColumn() !== false) return 'این خط در «فروش شماره» برای فروش گذاشته شده است؛ اول آن را از فروش خارج کنید.';
    }
    return null;
}

/** What one message from this account costs in Rial, or null when no price is configured for it. */
function system_account_price(string $line, string $number, string $text, string $messageType): ?int {
    $priced = sms_pricing_price_single_content([$number], $text, $line, $messageType, null, false, SYSTEM_ACCOUNT_ID);
    return $priced['ok'] ? (int)$priced['total_cost'] : null;
}

/**
 * Sends one of the platform's own messages from the system account's line and charges its wallet.
 *
 * $forUserId: the user the message is about. The request to the gateway / old backend carries it as
 * sender_user_id, since those may refuse an id they have no user for (0), and ellsms_system_message_users
 * keeps it for the reports. The message and its cost are recorded under id 0.
 *
 * $mustSend: send free of charge when the account cannot pay (a sign-in code). $refId must be unique
 * per message — a repeated one is taken for a replay and never sent.
 *
 * @return array{0:bool,1:string} [ok, info]
 */
function system_account_send(string $channel, string $mobile, string $text, string $messageType, string $refType, string $refId, int $forUserId, bool $mustSend = false): array {
    $number = normalize_msisdn($mobile);
    if ($number === null) {
        return [false, 'شماره موبایل معتبری ثبت نشده است.'];
    }
    $line = system_account_line();
    if ($line === null) {
        return [false, 'خط ارسال پیش‌فرض تنظیم نشده — از مدیر بخواهید آن را در تنظیمات مشخص کند.'];
    }
    // The platform admin role is what exempts a send from pricing and the credit check (dispatch_message()).
    $send = static function (bool $free, string $ref) use ($channel, $line, $number, $text, $refType, $messageType, $forUserId): array {
        // The rows this writes, accepted or refused; an API send's own capture around it goes on untouched.
        $capture = &api_message_attempts_capture_state();
        $outer = $capture['ids'];
        api_message_attempts_capture_begin();
        try {
            return send_context_with(['channel' => $channel], static fn(): array =>
                shared_otp_with_line($line, static fn(): array => dispatch_message(
                    ['id' => SYSTEM_ACCOUNT_ID, 'role' => $free ? 'admin' : 'user', 'credit' => 0, 'originator' => '',
                     'provider_sender_id' => $forUserId],
                    $line, [$number], $text, null, $refType, $ref, $messageType)));
        } finally {
            system_message_users_record(api_message_attempts_capture_end(), $forUserId);
            $capture['ids'] = $outer;
        }
    };

    $price = system_account_price($line, $number, $text, $messageType);
    $canPay = static fn(): bool => $price !== null && wallet_balance(SYSTEM_ACCOUNT_ID)['available'] >= $price;
    if ($canPay()) {
        [$ok, $info] = $send(false, $refId);
        if ($ok) {
            system_account_credit_recovered();
            return [true, (string)$info];
        }
        // Another message took the last of the credit in between; any other failure is final.
        if ($canPay()) {
            return [false, (string)$info];
        }
    }
    system_account_credit_alert($price);
    if (!$mustSend) {
        return [false, $price === null ? 'برای خط سامانه تعرفه‌ای تعریف نشده است.' : 'اعتبار حساب سامانه کافی نیست.'];
    }
    [$ok, $info] = $send(true, $refId . ':free');
    return [(bool)$ok, (string)$info];
}

/** Tells the admins that the system account cannot pay ($price null: no tariff). Never throws. */
function system_account_credit_alert(?int $price): void {
    $balance = wallet_balance(SYSTEM_ACCOUNT_ID)['available'];
    Logger::warning('system_account.cannot_pay', ['price' => $price, 'balance' => $balance]);
    try {
        AlertManager::fire(SYSTEM_ACCOUNT_CREDIT_ALERT, AlertManager::SEVERITY_WARNING,
            $price === null ? 'تعرفه‌ی پیامک‌های سامانه تعریف نشده' : 'اعتبار حساب سامانه تمام شده',
            ($price === null ? 'برای خط حساب سامانه قیمتی پیدا نشد.' : 'اعتبار: ' . to_persian_digits(number_format($balance)) . ' ریال.')
            . ' پیامک هشدار اعتبار به مشتری‌ها ارسال نمی‌شود؛ کد ورود همچنان ارسال می‌شود. رسیدگی: مدیریت ← حساب پیامک سامانه.',
            ['balance' => $balance, 'price' => $price]);
    } catch (Throwable $e) {
        Logger::error('system_account.alert_failed', ['exception' => $e]);
    }
}

/** Closes that alert once a message was paid for. Reads without a lock first: nearly always none is open. */
function system_account_credit_recovered(): void {
    try {
        $st = db()->prepare("SELECT 1 FROM ellsms_alert_incidents WHERE alert_key = ? AND status IN ('open','acknowledged') LIMIT 1");
        $st->execute([SYSTEM_ACCOUNT_CREDIT_ALERT]);
        if ($st->fetchColumn() !== false) {
            AlertManager::recover(SYSTEM_ACCOUNT_CREDIT_ALERT, 'حساب سامانه دوباره اعتبار دارد و هزینه‌ی پیامک‌ها از آن کسر می‌شود.');
        }
    } catch (Throwable $e) {
        Logger::error('system_account.recover_failed', ['exception' => $e]);
    }
}

/**
 * What the account spent since $fromUtc, per kind: reference type => messages charged and Rial.
 *
 * @return array<string,array{count:int,amount:int}>
 */
function system_account_spend(string $fromUtc): array {
    $out = ['login_code' => ['count' => 0, 'amount' => 0], 'low_credit_alert' => ['count' => 0, 'amount' => 0]];
    $st = db()->prepare("SELECT reference_type, COUNT(*) n, COALESCE(SUM(-amount), 0) s FROM ellsms_wallet_transactions
                         WHERE user_id = ? AND type = 'sms_debit' AND created_at >= ? GROUP BY reference_type");
    $st->execute([SYSTEM_ACCOUNT_ID, $fromUtc]);
    foreach ($st->fetchAll() as $r) {
        $out[(string)$r['reference_type']] = ['count' => (int)$r['n'], 'amount' => (int)$r['s']];
    }
    return $out;
}
