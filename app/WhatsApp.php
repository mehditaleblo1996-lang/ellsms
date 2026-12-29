<?php
/**
 * WhatsApp service — the panel side (docs/whatsapp-service.md).
 *
 * A customer links their OWN WhatsApp number by scanning a QR code, and the wa-worker container
 * (wa-worker/, Node.js + Baileys) sends from it. Messages come from three places:
 *   - «ارسال با واتس‌اپ» (public/whatsapp-send.php),
 *   - the public API (POST /api/v1/whatsapp/messages),
 *   - the optional WhatsApp copy of an SMS or an OTP: wa_copy_send(), used by the SMS send pages, the
 *     shared-OTP box, scheduled sends and the `whatsapp` field of POST /api/v1/messages and /otp.
 *
 * Split of responsibilities — the two sides only meet in the ellsms_wa_* tables
 * (db/migrations/2027_01_10_whatsapp_service.sql):
 *   panel  (this file): who may use it and how much, money, webhooks, API, pages;
 *   worker (Node.js):   every call to WhatsApp — linking, sending, receipts, per-number pacing.
 *
 * Money works like the Telegram service (app/TelegramUser.php): price × recipients is reserved when a
 * campaign is created, wa_settle_pass() (cron/worker.php) commits each message that was sent and
 * releases the rest. A failed message costs nothing. Platform admins send for free.
 */

declare(strict_types=1);

const WA_KINDS = TG_KINDS;
const WA_MAX_RECIPIENTS = 20000;
const WA_MAX_TEXT = 4096;
const WA_MAX_CAPTION = 1024;
const WA_LINK_TTL_SECONDS = 300;
const WA_WORKER_ONLINE_SECONDS = 90;
/** Every state after which WhatsApp has the message: these are charged. */
const WA_REACHED = ['sent', 'delivered', 'read'];

const WA_ERROR_LABELS = [
    'not_on_whatsapp' => 'این شماره واتس‌اپ ندارد',
    'account_limited' => 'واتس‌اپ شروع گفتگوی جدید را برای شماره‌ی فرستنده موقتاً محدود کرده است',
    'rate_limited'    => 'واتس‌اپ به‌خاطر تعداد زیاد درخواست، توقف موقت خواست',
    'rejected'        => 'واتس‌اپ پیام را نپذیرفت',
    'no_account'      => 'شماره‌ی متصلی برای ارسال در دسترس نبود',
    'media_missing'   => 'فایل پیوست پیدا نشد',
    'interrupted'     => 'ارسال نیمه‌کاره ماند (وضعیت نامعلوم)',
    'error'           => 'خطای ناشناخته',
];

/* ==========================================================================
   Configuration
   ========================================================================== */

/** Defaults an admin sets on /admin/whatsapp; a customer's own row overrides each one. */
function wa_defaults(): array {
    return [
        'max_accounts'         => tg_setting_int('wa_default_max_accounts', 1),
        'daily_send_limit'     => tg_setting_int('wa_default_daily_send', 50),
        'min_interval_seconds' => tg_setting_int('wa_default_interval', 15),
        'price_otp'            => tg_setting_int('wa_price_otp', 10),
        'price_text'           => tg_setting_int('wa_price_text', 10),
        'price_media'          => tg_setting_int('wa_price_media', 20),
    ];
}

function wa_schema_ready(): bool {
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT 1 FROM ellsms_wa_worker_status LIMIT 1');
            $ready = true;
        } catch (PDOException) {
            $ready = false;
        }
    }
    return $ready;
}

/** Why the service cannot be used right now, in words an admin can act on, or null when it can. */
function wa_unavailable_reason(): ?string {
    if (!wa_schema_ready()) {
        return 'جدول‌های سرویس واتس‌اپ هنوز ساخته نشده‌اند (مایگریشن 2027_01_10_whatsapp_service.sql اعمال نشده است).';
    }
    if (tg_setting('wa_enabled', '0') !== '1') {
        return 'سرویس واتس‌اپ خاموش است: مدیر سامانه باید در «مدیریت › سرویس واتس‌اپ» تیک «سرویس فعال باشد» را بزند و ذخیره کند.';
    }
    return null;
}

function wa_service_enabled(): bool {
    try {
        return wa_unavailable_reason() === null;
    } catch (Throwable) {
        return false;
    }
}

/** The worker's heartbeat: online when it reported within WA_WORKER_ONLINE_SECONDS. */
function wa_worker_status(): array {
    $row = wa_schema_ready() ? db()->query('SELECT * FROM ellsms_wa_worker_status WHERE id = 1')->fetch() : false;
    if (!$row) return ['online' => false, 'last_seen_at' => null, 'crypto_ready' => false, 'version' => null, 'connected_accounts' => 0, 'note' => null];
    return [
        'online'             => time() - (strtotime((string)$row['last_seen_at']) ?: 0) <= WA_WORKER_ONLINE_SECONDS,
        'last_seen_at'       => (string)$row['last_seen_at'],
        'crypto_ready'       => (int)$row['crypto_ready'] === 1,
        'version'            => $row['version'],
        'connected_accounts' => (int)$row['connected_accounts'],
        'note'               => $row['note'],
    ];
}

function wa_user_settings_row(int $userId): ?array {
    if (!wa_schema_ready()) return null;
    $st = db()->prepare('SELECT * FROM ellsms_wa_user_settings WHERE user_id = ?');
    $st->execute([$userId]);
    return $st->fetch() ?: null;
}

/** Effective limits and prices for $user. Platform admins are always enabled and pay nothing. */
function wa_user_config(array $user): array {
    $isAdmin = ($user['role'] ?? null) === 'admin';
    $row = wa_user_settings_row((int)($user['id'] ?? 0));
    $config = wa_defaults();
    foreach ($config as $key => $default) {
        if (isset($row[$key])) $config[$key] = (int)$row[$key];
    }
    $config['enabled'] = $isAdmin || (int)($row['enabled'] ?? 0) === 1;
    if ($isAdmin) {
        $config['price_otp'] = $config['price_text'] = $config['price_media'] = 0;
        $config['max_accounts'] = max($config['max_accounts'], 10);
    }
    $config['min_interval_seconds'] = max(3, $config['min_interval_seconds']);
    return $config;
}

function wa_price(array $config, string $kind, bool $withMedia): int {
    return $withMedia ? $config['price_media'] : ($kind === 'otp' ? $config['price_otp'] : $config['price_text']);
}

function wa_user_allowed(array $user): bool {
    return wa_service_enabled() && wa_user_config($user)['enabled'];
}

/** Shown in the sidebar: admins always (to set it up), customers once the service is on for them. */
function wa_menu_visible(array $user): bool {
    try {
        return ($user['role'] ?? null) === 'admin' ? wa_schema_ready() : wa_user_allowed($user);
    } catch (Throwable) {
        return false;
    }
}

/** A notice for the top of the WhatsApp pages while the service or its worker is down. */
function wa_status_banner(array $user): string {
    $box = static fn(string $html): string => '<div class="flash flash-error"><span class="flash-text">' . $html . '</span></div>';
    if (($reason = wa_unavailable_reason()) !== null) {
        return $box(e($reason) . (($user['role'] ?? null) === 'admin' ? ' <a href="/whatsapp-admin.php">رفتن به تنظیمات سرویس واتس‌اپ</a>' : ''));
    }
    return wa_worker_status()['online'] ? ''
        : $box('سرویس پردازش واتس‌اپ در حال حاضر در دسترس نیست؛ پیام‌ها در صف می‌مانند و به محض راه‌اندازی ارسال می‌شوند.');
}

/** Ends a page request for a customer the service is not open to. */
function wa_require_user(array $user): void {
    if (!wa_schema_ready()) {
        http_response_code(503);
        exit('سرویس واتس‌اپ هنوز نصب نشده است (مایگریشن پایگاه‌داده اعمال نشده).');
    }
    if (($user['role'] ?? null) !== 'admin' && !wa_user_allowed($user)) {
        http_response_code(403);
        exit('سرویس ارسال با واتس‌اپ برای حساب شما فعال نیست. برای فعال‌سازی با پشتیبانی تماس بگیرید.');
    }
}

function wa_media_root(): string {
    return dirname(__DIR__) . '/storage/whatsapp-media';
}

function wa_error_label(?string $code): string {
    return WA_ERROR_LABELS[(string)$code] ?? (string)$code;
}

function wa_status_label(string $status): string {
    return match ($status) {
        'delivered'    => 'تحویل شد',
        'disconnected' => 'قطع',
        default        => tg_status_label($status),
    };
}

function wa_status_badge(string $status): string {
    return $status === 'delivered' ? '<span class="badge badge-delivered">تحویل شد</span>' : tg_status_badge($status);
}

function wa_source_label(string $source): string {
    return ['panel' => 'پنل', 'api' => 'API', 'sms' => 'همراه پیامک'][$source] ?? $source;
}

/* ==========================================================================
   Numbers and linking
   ========================================================================== */

/** @return list<array> the user's linked numbers (never the session), newest first. */
function wa_accounts_for_user(int $userId, bool $activeOnly = false): array {
    $st = db()->prepare('SELECT id, user_id, phone, display_name, status, connected, connected_at, limited_until, last_error,
                                IF(counter_date = ?, sent_today, 0) AS sent_today, last_action_at, logout_requested, created_at, disconnected_at
                         FROM ellsms_wa_accounts WHERE user_id = ?'
        . ($activeOnly ? " AND status IN ('active','limited') AND logout_requested = 0" : '') . ' ORDER BY id DESC');
    $st->execute([date('Y-m-d'), $userId]);
    return $st->fetchAll();
}

/** Starts linking a number: the worker answers with QR codes. @return array{ok:bool, id?:int, error?:string} */
function wa_link_start(array $user): array {
    if (($reason = wa_unavailable_reason()) !== null) return ['ok' => false, 'error' => $reason];
    $config = wa_user_config($user);
    if (!$config['enabled']) return ['ok' => false, 'error' => 'سرویس واتس‌اپ برای حساب شما فعال نیست.'];
    if (!impersonation_action_allowed('send.direct')) {
        return ['ok' => false, 'error' => 'در حالت پشتیبانی نمی‌توان شماره‌ی واتس‌اپ متصل کرد.'];
    }
    $userId = (int)$user['id'];
    if (count(wa_accounts_for_user($userId, true)) >= $config['max_accounts']) {
        return ['ok' => false, 'error' => 'به سقف تعداد شماره‌ی مجاز (' . to_persian_digits((string)$config['max_accounts']) . ') رسیده‌اید. برای شماره‌ی بیشتر با پشتیبانی تماس بگیرید.'];
    }
    if (!rate_limit_hit(rate_limit_bucket('wa_link', 'user', (string)$userId), 10, 3600)) {
        return ['ok' => false, 'error' => 'درخواست اتصال زیادی در یک ساعت ثبت شده است؛ کمی بعد دوباره تلاش کنید.'];
    }
    db()->prepare("UPDATE ellsms_wa_link_requests SET state = 'expired', qr = NULL, updated_at = ? WHERE user_id = ? AND state IN ('requested','qr','pairing')")
        ->execute([tg_now(), $userId]);
    db()->prepare("INSERT INTO ellsms_wa_link_requests (user_id, state, created_at, updated_at, expires_at) VALUES (?, 'requested', ?, ?, ?)")
        ->execute([$userId, tg_now(), tg_now(), date('Y-m-d H:i:s', time() + WA_LINK_TTL_SECONDS)]);
    $id = (int)db()->lastInsertId();
    audit($userId, 'whatsapp.link.start', 'request=' . $id);
    return ['ok' => true, 'id' => $id];
}

function wa_link_find(int $userId, int $requestId): ?array {
    db()->prepare("UPDATE ellsms_wa_link_requests SET state = 'expired', qr = NULL, updated_at = ? WHERE id = ? AND user_id = ? AND state IN ('requested','qr','pairing') AND expires_at < ?")
        ->execute([tg_now(), $requestId, $userId, tg_now()]);
    $st = db()->prepare('SELECT * FROM ellsms_wa_link_requests WHERE id = ? AND user_id = ?');
    $st->execute([$requestId, $userId]);
    return $st->fetch() ?: null;
}

function wa_link_cancel(int $userId, int $requestId): void {
    db()->prepare("UPDATE ellsms_wa_link_requests SET state = 'expired', qr = NULL, updated_at = ? WHERE id = ? AND user_id = ? AND state IN ('requested','qr','pairing')")
        ->execute([tg_now(), $requestId, $userId]);
}

/** Asks the worker to log the number out (it disappears from «دستگاه‌های متصل») and wipe its session. */
function wa_account_disconnect(int $userId, int $accountId, int $actorId): bool {
    $st = db()->prepare("UPDATE ellsms_wa_accounts SET logout_requested = 1, updated_at = ? WHERE id = ? AND user_id = ? AND status IN ('active','limited') AND logout_requested = 0");
    $st->execute([tg_now(), $accountId, $userId]);
    if ($st->rowCount() !== 1) return false;
    audit($actorId, 'whatsapp.account.disconnect', 'account=' . $accountId . ' owner=' . $userId);
    return true;
}

/** Removes a disconnected number from the list (its messages keep their history). */
function wa_account_forget(int $userId, int $accountId, int $actorId): bool {
    $st = db()->prepare("DELETE FROM ellsms_wa_accounts WHERE id = ? AND user_id = ? AND status IN ('disconnected','error') AND creds_enc IS NULL");
    $st->execute([$accountId, $userId]);
    if ($st->rowCount() !== 1) return false;
    audit($actorId, 'whatsapp.account.forget', 'account=' . $accountId . ' owner=' . $userId);
    return true;
}

/* ==========================================================================
   Campaigns (sending)
   ========================================================================== */

/** Promotional and larger sends need the "this number may be blocked" acknowledgement. */
function wa_send_needs_ack(string $kind, int $count): bool {
    return $kind === 'promo' || $count > tg_setting_int('wa_promo_warn_threshold', 30);
}

/**
 * Creates a campaign and reserves its worst-case cost.
 *
 * $opts: kind, title, account_id (0 = any of the user's numbers), content, media (array{path,name,kind}|null),
 * recipients (normalized list), acknowledged, source ('panel'|'api'|'sms'), api_key_id, client_message_id,
 * dedup_key (a second campaign with the same key is not created: the first one is returned).
 *
 * @return array{ok:bool, id?:int, message_ids?:list<int>, count?:int, cost?:int, error?:string, code?:string}
 */
function wa_campaign_create(array $user, array $opts): array {
    $fail = static fn(string $code, string $error): array => ['ok' => false, 'code' => $code, 'error' => $error];
    if (($reason = wa_unavailable_reason()) !== null) return $fail('not_enabled', $reason);
    $config = wa_user_config($user);
    if (!$config['enabled']) return $fail('not_enabled', 'سرویس واتس‌اپ برای حساب شما فعال نیست.');
    if (!impersonation_action_allowed('send.direct')) {
        impersonation_record_block('send.direct');
        return $fail('impersonation_blocked', impersonation_block_message('send.direct'));
    }
    $userId = (int)$user['id'];
    $kind = array_key_exists((string)($opts['kind'] ?? ''), WA_KINDS) ? (string)$opts['kind'] : 'notify';
    $source = in_array($opts['source'] ?? '', ['api', 'sms'], true) ? (string)$opts['source'] : 'panel';
    $content = trim(str_replace("\r\n", "\n", (string)($opts['content'] ?? '')));
    $media = !empty($opts['media']['path']) ? $opts['media'] : null;
    $recipients = array_values(array_unique(array_filter(array_map('strval', (array)($opts['recipients'] ?? [])))));
    $count = count($recipients);

    if ($count === 0) return $fail('no_recipients', 'هیچ شماره‌ی معتبری وارد نشده است.');
    if ($count > WA_MAX_RECIPIENTS) return $fail('too_many', 'حداکثر ' . to_persian_digits(number_format(WA_MAX_RECIPIENTS)) . ' گیرنده در هر ارسال مجاز است.');
    if ($content === '' && $media === null) return $fail('empty', 'متن پیام یا فایل پیوست لازم است.');
    $maxLen = $media !== null ? WA_MAX_CAPTION : WA_MAX_TEXT;
    if (mb_strlen($content) > $maxLen) return $fail('too_long', 'متن پیام حداکثر ' . to_persian_digits((string)$maxLen) . ' نویسه می‌تواند باشد' . ($media !== null ? ' (توضیح زیر فایل).' : '.'));
    if ($content !== '' && ($ruleId = content_policy_violation($content)) !== null) {
        content_policy_log_refusal($ruleId, 'whatsapp', $userId);
        return $fail('content_prohibited', CONTENT_POLICY_ERROR);
    }
    if (wa_send_needs_ack($kind, $count) && empty($opts['acknowledged'])) {
        return $fail('ack_required', 'برای این ارسال باید هشدار احتمال مسدود شدن شماره‌ی واتس‌اپ را تأیید کنید.');
    }
    $active = array_map(static fn(array $a): int => (int)$a['id'], wa_accounts_for_user($userId, true));
    if ($active === []) return $fail('no_account', 'هیچ شماره‌ی واتس‌اپی متصل نیست. ابتدا از «شماره‌های واتس‌اپ» یک شماره وصل کنید.');
    $accountId = (int)($opts['account_id'] ?? 0);
    if ($accountId > 0 && !in_array($accountId, $active, true)) return $fail('invalid_account', 'شماره‌ی انتخاب‌شده متصل نیست.');

    $dedupKey = isset($opts['dedup_key']) ? mb_substr((string)$opts['dedup_key'], 0, 190) : null;
    if ($dedupKey !== null) {
        $st = db()->prepare('SELECT id, total FROM ellsms_wa_campaigns WHERE dedup_key = ?');
        $st->execute([$dedupKey]);
        if ($existing = $st->fetch()) return ['ok' => true, 'id' => (int)$existing['id'], 'message_ids' => [], 'count' => (int)$existing['total'], 'cost' => 0];
    }

    $price = wa_price($config, $kind, $media !== null);
    $cost = $price * $count;
    $organizationId = (int)($user['organization_id'] ?? 0) ?: null;
    $now = tg_now();
    $campaignId = 0;
    try {
        $messageIds = db_transaction(function (PDO $db) use ($opts, $userId, $organizationId, $kind, $source, $accountId, $content, $media, $price, $count, $recipients, $cost, $dedupKey, $now, &$campaignId): array {
            $db->prepare('INSERT INTO ellsms_wa_campaigns
                            (user_id, organization_id, title, kind, source, account_id, content, media_path, media_name, media_kind,
                             price_each, total, status, risk_acknowledged, api_key_id, client_message_id, dedup_key, created_at)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
               ->execute([
                   $userId, $organizationId, mb_substr(trim((string)($opts['title'] ?? '')), 0, 190) ?: null, $kind, $source,
                   $accountId > 0 ? $accountId : null, $content !== '' ? $content : null,
                   $media['path'] ?? null, $media['name'] ?? null, $media['kind'] ?? null,
                   $price, $count, 'queued', !empty($opts['acknowledged']) ? 1 : 0,
                   isset($opts['api_key_id']) ? (int)$opts['api_key_id'] : null,
                   isset($opts['client_message_id']) ? mb_substr((string)$opts['client_message_id'], 0, 200) : null, $dedupKey, $now,
               ]);
            $campaignId = (int)$db->lastInsertId();
            if ($cost > 0 && !wallet_reserve($userId, $cost, 'whatsapp_campaign', (string)$campaignId, 'reserve:whatsapp_campaign:' . $campaignId)['ok']) {
                throw new WalletInsufficientBalanceException('insufficient');
            }
            foreach (array_chunk($recipients, 500) as $chunk) {
                $params = [];
                foreach ($chunk as $phone) array_push($params, $campaignId, $userId, $organizationId, $phone, 'queued', $now, $now);
                $db->prepare('INSERT INTO ellsms_wa_messages (campaign_id, user_id, organization_id, phone, status, created_at, updated_at) VALUES '
                        . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?)')))
                   ->execute($params);
            }
            if ($count > 100) return [];
            $st = $db->prepare('SELECT id FROM ellsms_wa_messages WHERE campaign_id = ? ORDER BY id');
            $st->execute([$campaignId]);
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        });
    } catch (WalletInsufficientBalanceException) {
        // Inside a caller's transaction (the API's async admission) nothing was rolled back here.
        if (db()->inTransaction()) db()->prepare('DELETE FROM ellsms_wa_campaigns WHERE id = ?')->execute([$campaignId]);
        return $fail('insufficient_credit', 'اعتبار برای واتس‌اپ کافی نیست: این ارسال تا ' . to_persian_digits(number_format($cost)) . ' ریال هزینه دارد.');
    }
    Metrics::increment('whatsapp.campaign.created', 1, ['kind' => $kind, 'source' => $source]);
    Logger::info('whatsapp.campaign.created', ['campaign_id' => $campaignId, 'user_id' => $userId, 'recipients' => $count, 'kind' => $kind, 'source' => $source]);
    return ['ok' => true, 'id' => $campaignId, 'message_ids' => $messageIds, 'count' => $count, 'cost' => $cost];
}

function wa_campaign_find(array $user, int $campaignId): ?array {
    [$where, $params] = tg_owner_clause($user);
    $st = db()->prepare("SELECT * FROM ellsms_wa_campaigns WHERE id = ? AND {$where}");
    $st->execute(array_merge([$campaignId], $params));
    return $st->fetch() ?: null;
}

/** Per-status counts of a campaign's messages, and its cost so far. */
function wa_campaign_counts(int $campaignId): array {
    $out = ['queued' => 0, 'sending' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'cancelled' => 0, 'cost' => 0];
    $st = db()->prepare('SELECT status, COUNT(*) c, SUM(cost) cost FROM ellsms_wa_messages WHERE campaign_id = ? GROUP BY status');
    $st->execute([$campaignId]);
    foreach ($st->fetchAll() as $row) {
        $out[$row['status']] = (int)$row['c'];
        $out['cost'] += (int)$row['cost'];
    }
    return $out;
}

/** Drops what is still queued; nothing is charged for it. */
function wa_campaign_cancel(array $user, int $campaignId): bool {
    if (!wa_campaign_find($user, $campaignId)) return false;
    $cancelled = db_transaction(function (PDO $db) use ($campaignId): bool {
        $st = $db->prepare("UPDATE ellsms_wa_campaigns SET status = 'cancelled', finished_at = ? WHERE id = ? AND status IN ('queued','running','paused')");
        $st->execute([tg_now(), $campaignId]);
        if ($st->rowCount() !== 1) return false;
        $db->prepare("UPDATE ellsms_wa_messages SET status = 'cancelled', updated_at = ? WHERE campaign_id = ? AND status = 'queued'")->execute([tg_now(), $campaignId]);
        return true;
    });
    if ($cancelled) audit((int)$user['id'], 'whatsapp.campaign.cancel', 'campaign=' . $campaignId);
    return $cancelled;
}

function wa_campaign_set_paused(array $user, int $campaignId, bool $paused): bool {
    if (!wa_campaign_find($user, $campaignId)) return false;
    $st = db()->prepare($paused
        ? "UPDATE ellsms_wa_campaigns SET status = 'paused' WHERE id = ? AND status IN ('queued','running')"
        : "UPDATE ellsms_wa_campaigns SET status = 'queued' WHERE id = ? AND status = 'paused'");
    $st->execute([$campaignId]);
    return $st->rowCount() === 1;
}

/** One message as the API and webhooks show it. */
function wa_message_public(array $row): array {
    $time = static fn(string $key): ?string => $row[$key] !== null ? date('c', strtotime((string)$row[$key])) : null;
    return [
        'id'           => (int)$row['id'],
        'campaign_id'  => (int)$row['campaign_id'],
        'to'           => (string)$row['phone'],
        'status'       => (string)$row['status'],
        'error_code'   => $row['error_code'],
        'error'        => $row['error_code'] !== null ? wa_error_label((string)$row['error_code']) : null,
        'account_id'   => $row['account_id'] !== null ? (int)$row['account_id'] : null,
        'cost'         => (int)$row['cost'],
        'sent_at'      => $time('sent_at'),
        'delivered_at' => $time('delivered_at'),
        'read_at'      => $time('read_at'),
        'created_at'   => $time('created_at'),
    ];
}

/* ==========================================================================
   The WhatsApp copy of an SMS
   ========================================================================== */

/** Whether the «به واتس‌اپ هم بفرست» option is offered to $user: allowed, menu open, a number linked. */
function wa_copy_offered(array $user): bool {
    try {
        return wa_user_allowed($user) && menu_access_allows($user, 'whatsapp_send') && wa_accounts_for_user((int)$user['id'], true) !== [];
    } catch (Throwable) {
        return false;
    }
}

/**
 * Queues the WhatsApp copy of an SMS that was just accepted. The SMS is already on its way, so this
 * never throws and never affects it (except inside a caller's transaction, whose errors belong to the
 * caller). Numbers that unsubscribed from the SMS line get no copy either; OTPs are exempt, like their SMS.
 *
 * $opts: kind ('notify' by default), acknowledged, api_key_id, dedup_key.
 *
 * @return array wa_campaign_create()'s result
 */
function wa_copy_send(array $user, string $line, array $destinations, string $content, array $opts = []): array {
    try {
        if (!menu_access_allows($user, 'whatsapp_send')) {
            return ['ok' => false, 'code' => 'not_enabled', 'error' => 'دسترسی ارسال با واتس‌اپ برای حساب شما فعال نیست.'];
        }
        $destinations = array_map('strval', $destinations);
        if (($opts['kind'] ?? '') !== 'otp') {
            $optedOut = line_optout_filter($line, $destinations);
            $destinations = array_filter($destinations, static fn(string $n): bool => !isset($optedOut[$n]));
        }
        return wa_campaign_create($user, ['content' => $content, 'recipients' => $destinations, 'source' => 'sms', 'title' => 'همراه پیامک'] + $opts);
    } catch (Throwable $t) {
        if (db()->inTransaction()) throw $t;
        Logger::error('whatsapp.copy.failed', ['user_id' => $user['id'] ?? null, 'exception' => $t]);
        return ['ok' => false, 'code' => 'error', 'error' => 'خطای داخلی در ثبت ارسال واتس‌اپ.'];
    }
}

/** For the SMS send pages: whether the posted form asks for the copy. */
function wa_copy_requested(): bool {
    return !empty($_POST['whatsapp']);
}

/**
 * Refuses the form before any SMS goes out when the copy could not be sent for a reason the customer can
 * fix right there (too many recipients, or the risk not acknowledged). Returns the message to show, or null to go on.
 * $viaImport: a long list becomes a file import, which the customer still has to confirm and may cancel.
 */
function wa_copy_form_error(int $recipients, bool $viaImport = false): ?string {
    if (!wa_copy_requested()) return null;
    if ($viaImport && $recipients > import_sync_max_recipients()) {
        return 'ارسال همزمان به واتس‌اپ تا ' . to_persian_digits(number_format(import_sync_max_recipients())) . ' گیرنده ممکن است. تیک واتس‌اپ را بردارید و برای این فهرست از «ارسال با واتس‌اپ» استفاده کنید. هنوز چیزی ارسال نشده است.';
    }
    if (!empty($_POST['whatsapp_ack']) || !wa_send_needs_ack('notify', $recipients)) return null;
    return 'برای ارسال همزمان به واتس‌اپ به این تعداد گیرنده، تیک پذیرش هشدار مسدود شدن شماره را هم بزنید. هنوز چیزی ارسال نشده است.';
}

/** Queues the copy asked for by a send form and tells the customer how it went. */
function wa_copy_from_form(array $user, string $line, array $destinations, string $content): void {
    if (!wa_copy_requested()) return;
    $r = wa_copy_send($user, $line, $destinations, $content, ['acknowledged' => !empty($_POST['whatsapp_ack'])]);
    wa_copy_flash($r);
}

function wa_copy_flash(array $r): void {
    if ($r['ok']) flash('success', 'نسخه‌ی واتس‌اپ برای ' . to_persian_digits(number_format((int)$r['count'])) . ' گیرنده در صف قرار گرفت؛ وضعیت آن در «ارسال با واتس‌اپ» است.');
    else flash('error', 'پیامک ثبت شد، ولی نسخه‌ی واتس‌اپ ارسال نمی‌شود: ' . $r['error']);
}

/** Remembers that a new schedule row also goes to WhatsApp each time it runs. */
function wa_schedule_attach(int $scheduleId, string $content): void {
    if (!wa_copy_requested() || !wa_schema_ready()) return;
    db()->prepare('INSERT INTO ellsms_wa_schedules (schedule_id, content, acknowledged, created_at) VALUES (?,?,?,?)')
        ->execute([$scheduleId, $content, !empty($_POST['whatsapp_ack']) ? 1 : 0, tg_now()]);
}

/** One occurrence of a schedule was sent by SMS (app/backend.php): queue its WhatsApp copy, once. */
function wa_schedule_sent(array $schedule, array $user, array $destinations): void {
    if (!wa_schema_ready()) return;
    try {
        $st = db()->prepare('SELECT content, acknowledged FROM ellsms_wa_schedules WHERE schedule_id = ?');
        $st->execute([(int)$schedule['id']]);
        if (!$copy = $st->fetch()) return;
        $r = wa_copy_send($user, (string)$schedule['originator'], $destinations, (string)$copy['content'], [
            'acknowledged' => (int)$copy['acknowledged'] === 1,
            'dedup_key' => 'schedule:' . $schedule['id'] . ':' . $schedule['run_count'],
        ]);
        if (!$r['ok']) Logger::warning('whatsapp.schedule_copy.refused', ['schedule_id' => $schedule['id'], 'code' => $r['code']]);
    } catch (Throwable $t) {
        // Must not reach the scheduler: it would treat the SMS that already went out as failed and repeat it.
        Logger::error('whatsapp.schedule_copy.failed', ['schedule_id' => $schedule['id'], 'exception' => $t]);
    }
}

/* ==========================================================================
   Settlement + webhooks (cron/worker.php calls wa_settle_pass() every loop)
   ========================================================================== */

/**
 * Fails messages that can no longer go anywhere, charges the ones that were sent, finishes campaigns and
 * releases their unused reservation, emits webhooks, and tells customers whose number was disconnected.
 * Idempotent and safe to run from several processes.
 *
 * @return array{charged:int, finished:int, events:int}
 */
function wa_settle_pass(int $limit = 1000): array {
    $out = ['charged' => 0, 'finished' => 0, 'events' => 0];
    if (!wa_schema_ready()) return $out;
    $now = tg_now();
    $ago = static fn(int $seconds): string => date('Y-m-d H:i:s', time() - $seconds);

    // Sending for 10 minutes: the worker died or WhatsApp never answered. The outcome is unknown, so it is
    // not charged and never sent again (that could deliver it twice).
    db()->prepare("UPDATE ellsms_wa_messages SET status = 'failed', error_code = 'interrupted', updated_at = ? WHERE status = 'sending' AND claimed_at < ?")
        ->execute([$now, $ago(600)]);
    // Nobody can send it any more: its chosen number is gone, or it is an OTP older than 5 minutes, or its
    // owner has had no linked number for a day.
    $noAccount = "UPDATE ellsms_wa_messages m JOIN ellsms_wa_campaigns c ON c.id = m.campaign_id %s
                  SET m.status = 'failed', m.error_code = 'no_account', m.updated_at = ? WHERE m.status = 'queued' AND %s";
    db()->prepare(sprintf($noAccount, 'LEFT JOIN ellsms_wa_accounts a ON a.id = c.account_id', "c.account_id IS NOT NULL AND (a.id IS NULL OR a.status IN ('disconnected','error') OR a.logout_requested = 1)"))
        ->execute([$now]);
    db()->prepare(sprintf($noAccount, '', "c.kind = 'otp' AND m.created_at < ?"))->execute([$now, $ago(300)]);
    db()->prepare(sprintf($noAccount, '', "m.created_at < ? AND NOT EXISTS (SELECT 1 FROM ellsms_wa_accounts a WHERE a.user_id = m.user_id AND (a.status IN ('active','limited') OR a.disconnected_at > ?))"))
        ->execute([$now, $ago(86400), $ago(86400)]);

    // Charge what was sent, one reservation per campaign.
    $rows = db()->query("SELECT m.id, m.campaign_id, c.price_each FROM ellsms_wa_messages m JOIN ellsms_wa_campaigns c ON c.id = m.campaign_id
                         WHERE m.charged = 0 AND m.status IN ('sent','delivered','read') ORDER BY m.id LIMIT " . $limit)->fetchAll();
    $byCampaign = [];
    foreach ($rows as $row) $byCampaign[(int)$row['campaign_id']][(int)$row['id']] = (int)$row['price_each'];
    foreach ($byCampaign as $campaignId => $prices) {
        $lines = [];
        foreach ($prices as $id => $price) {
            if ($price > 0) $lines[] = ['key' => 'commit:whatsapp_message:' . $id, 'amount' => $price];
        }
        if ($lines !== []) wallet_commit_reservation_batch('whatsapp_campaign', (string)$campaignId, $lines);
        db()->prepare('UPDATE ellsms_wa_messages m JOIN ellsms_wa_campaigns c ON c.id = m.campaign_id SET m.charged = 1, m.cost = c.price_each WHERE m.id IN ('
                . implode(',', array_fill(0, count($prices), '?')) . ')')
            ->execute(array_keys($prices));
        $out['charged'] += count($prices);
    }
    db()->exec("UPDATE ellsms_wa_messages SET charged = 1 WHERE charged = 0 AND status IN ('failed','cancelled')");

    // Finish campaigns with nothing left in flight, then release what was not spent.
    db()->prepare("UPDATE ellsms_wa_campaigns c SET c.status = 'completed', c.finished_at = ? WHERE c.status IN ('queued','running')
                   AND NOT EXISTS (SELECT 1 FROM ellsms_wa_messages m WHERE m.campaign_id = c.id AND m.status IN ('queued','sending'))")
        ->execute([$now]);
    $settled = db()->query("SELECT c.id FROM ellsms_wa_campaigns c WHERE c.settled_at IS NULL AND c.status IN ('completed','cancelled')
                            AND NOT EXISTS (SELECT 1 FROM ellsms_wa_messages m WHERE m.campaign_id = c.id AND (m.status = 'sending' OR m.charged = 0))
                            LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($settled as $id) {
        wallet_release_reservation('whatsapp_campaign', (string)$id);
        db()->prepare('UPDATE ellsms_wa_campaigns SET settled_at = ? WHERE id = ?')->execute([$now, $id]);
        $out['finished']++;
    }

    $out['events'] = wa_emit_webhooks($limit);
    wa_notify_lost_accounts();
    db()->prepare("UPDATE ellsms_wa_link_requests SET state = 'expired', qr = NULL, updated_at = ? WHERE state IN ('requested','qr','pairing') AND expires_at < ?")
        ->execute([$now, $now]);
    if ($out['charged'] > 0) Metrics::increment('whatsapp.settled', $out['charged']);
    return $out;
}

/** One event per state a message reaches, in order: a message read at once still reports sent and delivered first. */
function wa_emit_webhooks(int $limit): int {
    $rows = db()->query("SELECT m.*, c.kind, c.source FROM ellsms_wa_messages m JOIN ellsms_wa_campaigns c ON c.id = m.campaign_id
                         WHERE m.status IN ('sent','delivered','read','failed') AND (m.notified_status IS NULL OR m.notified_status <> m.status)
                         ORDER BY m.id LIMIT " . $limit)->fetchAll();
    $types = ['sent' => WebhookEvents::WHATSAPP_MESSAGE_SENT, 'delivered' => WebhookEvents::WHATSAPP_MESSAGE_DELIVERED,
              'read' => WebhookEvents::WHATSAPP_MESSAGE_READ, 'failed' => WebhookEvents::WHATSAPP_MESSAGE_FAILED];
    // Claimed row by row, so two processes never report the same step.
    $claim = db()->prepare('UPDATE ellsms_wa_messages SET notified_status = ? WHERE id = ? AND notified_status <=> ?');
    $emitted = 0;
    foreach ($rows as $row) {
        $claim->execute([$row['status'], $row['id'], $row['notified_status']]);
        if ($claim->rowCount() !== 1) continue;
        $organizationId = (int)($row['organization_id'] ?? 0);
        if ($organizationId <= 0) continue;
        $done = array_search($row['notified_status'], WA_REACHED, true);
        $states = $row['status'] === 'failed' ? ['failed']
            : array_slice(WA_REACHED, $done === false ? 0 : $done + 1, array_search($row['status'], WA_REACHED, true) - ($done === false ? -1 : $done));
        foreach ($states as $state) {
            if (!webhook_org_subscribes($organizationId, $types[$state])) continue;
            $data = ['status' => $state] + wa_message_public($row) + ['kind' => (string)$row['kind'], 'source' => (string)$row['source']];
            webhook_event_emit($organizationId, $types[$state], 'whatsapp_message', (string)$row['id'], $data);
            $emitted++;
        }
    }
    return $emitted;
}

/** A number that WhatsApp or the phone disconnected stops sending silently, so its owner is told once. */
function wa_notify_lost_accounts(): void {
    $rows = db()->query("SELECT id, user_id, phone, last_error FROM ellsms_wa_accounts WHERE status IN ('disconnected','error') AND loss_notified = 0 LIMIT 50")->fetchAll();
    $claim = db()->prepare('UPDATE ellsms_wa_accounts SET loss_notified = 1 WHERE id = ? AND loss_notified = 0');
    foreach ($rows as $row) {
        $claim->execute([$row['id']]);
        if ($claim->rowCount() !== 1) continue;
        notification_dispatch_user((int)$row['user_id'], null, 'whatsapp.disconnected', 'شماره‌ی واتس‌اپ قطع شد',
            'شماره‌ی ' . $row['phone'] . ' دیگر به سامانه متصل نیست و پیامی از آن ارسال نمی‌شود. ' . (string)$row['last_error'], '/whatsapp/accounts', 'warning');
    }
}
