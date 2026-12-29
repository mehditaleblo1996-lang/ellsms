<?php
/**
 * Bale gateways — a copy of a message sent to the recipient's Bale account through a provider
 * (first PishgamRayan, app/Bale/PishgamBale.php). docs/bale-gateways.md.
 *
 * A platform admin defines gateways on /admin/bale-gateways (token, senders, prices); one is the
 * default, and a customer may be given another one and prices of their own on the «Bale» tab of
 * /admin/sms/pricing. Every place that offers «به Bale هم ارسال شود» (app/ExtraChannels.php, the API's `bale`
 * parameter and /api/v1/bale/*) calls balegw_send_create(), which only queues; cron/bale-worker.php
 * sends.
 *
 * Money: price × recipients is reserved in the wallet when a send is created (`bale_send` reservation).
 * Every message the provider took is charged, and so is one whose answer was lost — it may have gone out,
 * and an admin can refund it (balegw_message_refund()). A refused message costs nothing; what is left of
 * the reservation is released when the send ends. Platform admins send for free.
 *
 * This is NOT the older Bale channel of app/BaleChannel.php (Bale's own business API, «پنل قبلی بله»).
 */

declare(strict_types=1);

const BALEGW_KINDS = ['otp' => 'کد تایید (OTP)', 'text' => 'پیام متنی'];
const BALEGW_SOURCES = ['panel' => 'پنل', 'api' => 'API', 'api_copy' => 'API (همراه پیامک)', 'schedule' => 'زمان‌بندی', 'bulk' => 'ارسال انبوه'];
const BALEGW_STATUSES = [
    'queued' => 'در صف', 'sending' => 'در حال ارسال', 'accepted' => 'ارسال شد', 'failed' => 'ناموفق', 'unknown' => 'نامشخص', 'cancelled' => 'لغو شد',
];
const BALEGW_MAX_TEXT = 4000;
const BALEGW_REF = 'bale_send';
/** A code nobody could deliver in this time is useless. */
const BALEGW_OTP_TTL_SECONDS = 300;
const BALEGW_MAX_ATTEMPTS = 5;
/** A message still «sending» after this long belongs to a worker that died mid-call. */
const BALEGW_STUCK_SECONDS = 600;

/** True once 2027_01_10_bale_gateways.sql is applied; everything here is off before. */
function balegw_ready(): bool {
    if (!isset($GLOBALS['__balegw_ready'])) {
        try {
            db()->query('SELECT 1 FROM ellsms_bale_gateways LIMIT 1');
            $GLOBALS['__balegw_ready'] = true;
        } catch (PDOException) {
            $GLOBALS['__balegw_ready'] = false;
        }
    }
    return $GLOBALS['__balegw_ready'];
}

function balegw_now(int $offset = 0): string {
    return date('Y-m-d H:i:s', time() + $offset);
}

/* ---------------------------------------------------------------- gateways */

function balegw_get(int $id): ?array {
    if ($id <= 0 || !balegw_ready()) return null;
    $st = db()->prepare('SELECT * FROM ellsms_bale_gateways WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** @return list<array> the default first */
function balegw_list(bool $withArchived = true): array {
    if (!balegw_ready()) return [];
    return db()->query('SELECT * FROM ellsms_bale_gateways' . ($withArchived ? '' : " WHERE status = 'active'") . ' ORDER BY status, is_default DESC, name')->fetchAll();
}

function balegw_token_stored(int $gatewayId): bool {
    $st = db()->prepare('SELECT 1 FROM ellsms_bale_gateway_secrets WHERE gateway_id = ?');
    $st->execute([$gatewayId]);
    return (bool)$st->fetchColumn();
}

/** What stops $g from carrying $kind right now, in an admin's words, or null. */
function balegw_problem(?array $g, string $kind): ?string {
    if ($g === null) return 'درگاه Bale تعریف نشده است.';
    if ($g['status'] !== 'active') return 'درگاه بایگانی شده است.';
    if (!(int)$g['enabled']) return 'درگاه غیرفعال است.';
    if (!balegw_token_stored((int)$g['id'])) return 'توکن ذخیره نشده است.';
    if ($kind === 'otp') return (string)$g['sender_otp'] === '' ? 'فرستنده‌ی کد تایید تعیین نشده است.' : null;
    if ((string)$g['sender_text'] === '') return 'فرستنده‌ی پیام متنی تعیین نشده است.';
    return $g['text_file_id'] === null ? 'فایل تأییدشده‌ی پیام متنی تعیین نشده است.' : null;
}

/** Digits of an admin's number field ('' = null). */
function balegw_number(mixed $v): ?int {
    $v = preg_replace('/\D/', '', from_persian_digits((string)$v)) ?? '';
    return $v === '' ? null : (int)$v;
}

/**
 * Creates ($id = null) or updates a gateway. A blank token keeps the stored one.
 *
 * @return array{ok:bool, id?:int, error?:string}
 */
function balegw_save(array $in, int $actorId, ?int $id = null): array {
    $fail = static fn(string $e): array => ['ok' => false, 'error' => $e];
    $name = trim((string)($in['name'] ?? ''));
    $code = strtolower(trim((string)($in['code'] ?? '')));
    $baseUrl = rtrim(trim((string)($in['base_url'] ?? '')), '/') ?: BALEGW_PISHGAM_BASE_URL;
    $token = trim((string)($in['token'] ?? ''));
    $current = $id !== null ? balegw_get($id) : null;
    if ($id !== null && $current === null) return $fail('درگاه پیدا نشد.');
    if ($name === '' || mb_strlen($name) > 120) return $fail('نام درگاه را وارد کنید.');
    if ($id === null && preg_match('/^[a-z0-9_]{2,40}$/', $code) !== 1) return $fail('شناسه‌ی درگاه باید ۲ تا ۴۰ نویسه‌ی لاتین کوچک، عدد یا زیرخط باشد.');
    if (preg_match(app_env() === 'production' ? '#^https://\S+$#i' : '#^https?://\S+$#i', $baseUrl) !== 1) return $fail('آدرس سرویس نامعتبر است (باید با https:// شروع شود).');
    if ($token !== '' && preg_match('/[\r\n]/', $token)) return $fail('توکن نامعتبر است.');
    if ($token !== '' && balegw_secret_key() === null) return $fail('برای ذخیره‌ی توکن، SMS_GATEWAY_MASTER_KEY (حداقل ۳۲ نویسه) باید تنظیم شده باشد.');
    $enabled = !empty($in['enabled']);
    $senderOtp = mb_substr(trim(from_persian_digits((string)($in['sender_otp'] ?? ''))), 0, 60);
    $senderText = mb_substr(trim(from_persian_digits((string)($in['sender_text'] ?? ''))), 0, 60);
    if ($enabled && $token === '' && ($id === null || !balegw_token_stored($id))) return $fail('برای فعال‌سازی، توکن را وارد کنید.');
    if ($enabled && $senderOtp === '' && $senderText === '') return $fail('برای فعال‌سازی، دست‌کم یک فرستنده (کد تایید یا پیام متنی) را وارد کنید.');
    $row = [
        'name' => $name, 'base_url' => $baseUrl, 'sender_otp' => $senderOtp, 'sender_text' => $senderText,
        'text_file_id' => balegw_number($in['text_file_id'] ?? ''), 'price_otp' => balegw_number($in['price_otp'] ?? ''), 'price_text' => balegw_number($in['price_text'] ?? ''),
        'tps' => max(1, min(200, balegw_number($in['tps'] ?? '') ?? 10)), 'enabled' => $enabled ? 1 : 0,
    ];
    try {
        $id = db_transaction(static function (PDO $db) use ($row, $code, $id, $token, $in): int {
            if ($id === null) {
                $row += ['code' => $code, 'is_default' => (int)((int)$db->query("SELECT COUNT(*) FROM ellsms_bale_gateways WHERE is_default = 1")->fetchColumn() === 0)];
                $db->prepare('INSERT INTO ellsms_bale_gateways (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')
                   ->execute(array_values($row));
                $id = (int)$db->lastInsertId();
            } else {
                $db->prepare('UPDATE ellsms_bale_gateways SET ' . implode(' = ?, ', array_keys($row)) . ' = ? WHERE id = ?')->execute([...array_values($row), $id]);
            }
            if (!empty($in['is_default'])) $db->prepare('UPDATE ellsms_bale_gateways SET is_default = (id = ?)')->execute([$id]);
            if ($token !== '') balegw_token_put($id, $token);
            return $id;
        });
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
        return $fail('این شناسه‌ی درگاه قبلاً ثبت شده است.');
    }
    audit($actorId, 'bale_gateway.saved', json_encode(['id' => $id, 'host' => parse_url($baseUrl, PHP_URL_HOST), 'token_changed' => $token !== '']
        + array_diff_key($row, ['base_url' => 1]), JSON_UNESCAPED_UNICODE) ?: '');
    return ['ok' => true, 'id' => $id];
}

function balegw_set_archived(int $id, bool $archived, int $actorId): void {
    db()->prepare('UPDATE ellsms_bale_gateways SET status = ?, enabled = 0, is_default = IF(? = 1, 0, is_default) WHERE id = ?')
        ->execute([$archived ? 'archived' : 'active', $archived ? 1 : 0, $id]);
    audit($actorId, $archived ? 'bale_gateway.archived' : 'bale_gateway.restored', '#' . $id);
}

/** Reads the account's Bale senders: proves the token and the server's IP without sending anything. */
function balegw_test(array $g, int $actorId): array {
    $r = balegw_senders($g);
    $message = !$r['ok'] ? (string)$r['error']
        : 'اتصال برقرار است. فرستنده‌های Bale این حساب: ' . ($r['numbers'] === [] ? 'ندارد' : implode('، ', $r['numbers']));
    db()->prepare('UPDATE ellsms_bale_gateways SET last_test_at = NOW(), last_test_ok = ?, last_test_message = ? WHERE id = ?')
        ->execute([$r['ok'] ? 1 : 0, mb_strimwidth($message, 0, 480, '…'), (int)$g['id']]);
    audit($actorId, 'bale_gateway.test', '#' . (int)$g['id'] . ' ' . ($r['ok'] ? 'ok' : 'failed'));
    return ['ok' => $r['ok'], 'message' => $message];
}

/* ---------------------------------------------------------------- prices and access */

function balegw_user_settings(int $userId): ?array {
    if (!balegw_ready()) return null;
    $st = db()->prepare('SELECT * FROM ellsms_bale_user_settings WHERE user_id = ?');
    $st->execute([$userId]);
    return $st->fetch() ?: null;
}

/** A customer's own gateway and prices; all three null removes the row. */
function balegw_user_settings_save(int $userId, ?int $gatewayId, ?int $priceOtp, ?int $priceText, int $actorId): void {
    if ($gatewayId === null && $priceOtp === null && $priceText === null) {
        db()->prepare('DELETE FROM ellsms_bale_user_settings WHERE user_id = ?')->execute([$userId]);
    } else {
        db()->prepare('INSERT INTO ellsms_bale_user_settings (user_id, gateway_id, price_otp, price_text) VALUES (?,?,?,?)
                       ON DUPLICATE KEY UPDATE gateway_id = VALUES(gateway_id), price_otp = VALUES(price_otp), price_text = VALUES(price_text)')
            ->execute([$userId, $gatewayId, $priceOtp, $priceText]);
    }
    audit($actorId, 'bale_gateway.user_tariff', json_encode(['user_id' => $userId, 'gateway_id' => $gatewayId, 'price_otp' => $priceOtp, 'price_text' => $priceText]) ?: '');
}

/** The gateway $user sends through: their own, else the default. */
function balegw_for_user(array $user): ?array {
    if (!balegw_ready()) return null;
    $own = (int)(balegw_user_settings((int)$user['id'])['gateway_id'] ?? 0);
    if ($own > 0) return balegw_get($own);
    return db()->query("SELECT * FROM ellsms_bale_gateways WHERE is_default = 1 AND status = 'active' LIMIT 1")->fetch() ?: null;
}

/** Rial per message for $user on $g, or null while no price is set. Platform admins pay nothing. */
function balegw_price(array $user, array $g, string $kind): ?int {
    if (($user['role'] ?? null) === 'admin') return 0;
    $price = balegw_user_settings((int)$user['id'])['price_' . $kind] ?? $g['price_' . $kind];
    return $price === null ? null : (int)$price;
}

/**
 * Whether $user can send $kind to Bale now.
 *
 * @return array{ok:bool, reason:?string, code:?string, gateway:?array, price:int}
 */
function balegw_offer(array $user, string $kind = 'text'): array {
    $no = static fn(string $code, string $reason): array => ['ok' => false, 'reason' => $reason, 'code' => $code, 'gateway' => null, 'price' => 0];
    $isAdmin = ($user['role'] ?? null) === 'admin';
    if (!menu_access_allows($user, 'bale')) return $no('not_allowed', 'ارسال به Bale برای حساب شما فعال نیست.');
    $g = balegw_for_user($user);
    $problem = balegw_problem($g, $kind);
    if ($problem !== null) return $no('not_configured', $isAdmin ? $problem : 'سرویس Bale در حال حاضر فعال نیست.');
    $price = balegw_price($user, $g, $kind);
    if ($price === null) return $no('no_price', $isAdmin ? 'تعرفه‌ی Bale تعیین نشده است.' : 'تعرفه‌ی Bale برای حساب شما تعیین نشده است.');
    return ['ok' => true, 'reason' => null, 'code' => null, 'gateway' => $g, 'price' => $price];
}

/** The «Bale» menu: admins always; customers while they can send, or have a record to read. */
function balegw_menu_visible(array $user): bool {
    if (!balegw_ready()) return false;
    if (($user['role'] ?? null) === 'admin' || balegw_offer($user, 'text')['ok'] || balegw_offer($user, 'otp')['ok']) return true;
    [$where, $params] = balegw_scope_sql($user);
    $st = db()->prepare("SELECT 1 FROM ellsms_bale_sends s WHERE {$where} LIMIT 1");
    $st->execute($params);
    return (bool)$st->fetchColumn();
}

/** @return array{0:string, 1:list<int>} the rows of `$alias` $user may see */
function balegw_scope_sql(array $user, string $alias = 's'): array {
    if (($user['role'] ?? null) === 'admin') return ['1=1', []];
    $orgId = (int)($user['organization_id'] ?? 0);
    return $orgId > 0 ? ["{$alias}.organization_id = ?", [$orgId]] : ["{$alias}.user_id = ?", [(int)$user['id']]];
}

/* ---------------------------------------------------------------- creating a send */

/** The code of an OTP as Bale takes it, or null. */
function balegw_code_normalize(string $code): ?string {
    $code = trim(from_persian_digits($code));
    return preg_match('/^\d{4,8}$/', $code) === 1 ? $code : null;
}

/**
 * Queues a send and reserves its worst-case cost.
 *
 * $opts: kind ('text'|'otp'); content; and either `recipients` (list of normalized numbers) or
 * `bulk_job_id` (every row of a bulk job, each with its own text); source; ref_key (the send this is a
 * copy of: asking again answers the first one); originator (its opted-out numbers are left out);
 * throttle [messages, minutes]; api_key_id; client_message_id.
 *
 * @return array{ok:bool, id?:int, count?:int, cost?:int, replayed?:bool, error?:string, code?:string}
 */
function balegw_send_create(array $user, array $opts): array {
    $fail = static fn(string $code, string $error): array => ['ok' => false, 'code' => $code, 'error' => $error];
    $kind = ($opts['kind'] ?? 'text') === 'otp' ? 'otp' : 'text';
    $userId = (int)$user['id'];
    $orgId = (int)($user['organization_id'] ?? 0) ?: null;
    $refKey = isset($opts['ref_key']) ? mb_substr((string)$opts['ref_key'], 0, 190) : null;
    if ($refKey !== null && balegw_ready()) {
        $st = db()->prepare('SELECT id, total, price_each FROM ellsms_bale_sends WHERE ref_key = ?');
        $st->execute([$refKey]);
        if ($row = $st->fetch()) return ['ok' => true, 'id' => (int)$row['id'], 'count' => (int)$row['total'], 'cost' => (int)$row['total'] * (int)$row['price_each'], 'replayed' => true];
    }
    $offer = balegw_offer($user, $kind);
    if (!$offer['ok']) return $fail((string)$offer['code'], (string)$offer['reason']);
    if (!impersonation_action_allowed('send.direct')) {
        impersonation_record_block('send.direct');
        return $fail('impersonation_blocked', impersonation_block_message('send.direct'));
    }
    if (($user['role'] ?? null) !== 'admin' && ($blocked = customer_account_block_reason($userId)) !== null) return $fail('account_blocked', customer_block_message($blocked));
    if (in_array(organization_status($orgId), ['disabled', 'suspended'], true)) return $fail('organization_suspended', 'سازمان شما معلق یا غیرفعال شده است.');

    $bulkJobId = (int)($opts['bulk_job_id'] ?? 0);
    $content = $kind === 'otp' ? balegw_code_normalize((string)($opts['content'] ?? '')) : trim((string)($opts['content'] ?? ''));
    if ($content === null) return $fail('invalid_code', 'کد تایید Bale باید ۴ تا ۸ رقم باشد.');
    if ($bulkJobId === 0) {
        if ($content === '') return $fail('empty', 'متن پیام خالی است.');
        if (mb_strlen($content) > BALEGW_MAX_TEXT) return $fail('too_long', 'متن پیام Bale حداکثر ' . to_persian_digits((string)BALEGW_MAX_TEXT) . ' نویسه است.');
        if ($kind === 'text' && ($ruleId = content_policy_violation($content)) !== null) {
            content_policy_log_refusal($ruleId, 'bale', $userId);
            return $fail('content_prohibited', CONTENT_POLICY_ERROR);
        }
    }
    $originator = (string)($opts['originator'] ?? '');
    $recipients = array_values(array_unique(array_map('strval', (array)($opts['recipients'] ?? []))));
    if ($originator !== '' && $recipients !== []) $recipients = array_values(array_diff($recipients, array_map('strval', array_keys(line_optout_filter($originator, $recipients)))));
    $price = $offer['price'];
    if ($bulkJobId > 0) {
        $st = db()->prepare('SELECT COUNT(*) FROM ellsms_bulk_items WHERE job_id = ?');
        $st->execute([$bulkJobId]);
        $expected = (int)$st->fetchColumn();
    } else {
        $expected = count($recipients);
    }
    if ($expected === 0) return $fail('no_recipients', 'گیرنده‌ای برای ارسال به Bale وجود ندارد.');
    $short = static fn(int $cost): array => $fail('insufficient_credit', 'اعتبار برای ارسال به Bale کافی نیست: ' . to_persian_digits(number_format($cost)) . ' ریال لازم است.');
    if ($price > 0 && wallet_balance($userId)['available'] < $price * $expected) return $short($price * $expected);

    $gatewayId = (int)$offer['gateway']['id'];
    $throttle = array_values((array)($opts['throttle'] ?? []));
    $created = db_transaction(static function (PDO $db) use ($opts, $gatewayId, $orgId, $userId, $kind, $refKey, $price, $content, $recipients, $bulkJobId, $originator, $throttle): array {
        $db->prepare("INSERT INTO ellsms_bale_sends (gateway_id, organization_id, user_id, kind, source, ref_key, api_key_id, client_message_id, total, price_each, created_at)
                      VALUES (?,?,?,?,?,?,?,?,0,?,?)")
           ->execute([$gatewayId, $orgId, $userId, $kind, $opts['source'] ?? 'panel', $refKey, $opts['api_key_id'] ?? null,
               isset($opts['client_message_id']) ? mb_substr((string)$opts['client_message_id'], 0, 200) : null, $price, balegw_now()]);
        $sendId = (int)$db->lastInsertId();
        $count = 0;
        $insert = static function (array $rows) use ($db, $sendId, $gatewayId, $orgId, $userId, $kind, $throttle, &$count): void {
            $params = [];
            foreach ($rows as [$mobile, $text]) {
                $delay = count($throttle) === 2 ? intdiv($count, max(1, (int)$throttle[0])) * max(1, (int)$throttle[1]) * 60 : 0;
                array_push($params, $sendId, $gatewayId, $orgId, $userId, $kind, $mobile, $text, balegw_now($delay), balegw_now());
                $count++;
            }
            if ($rows === []) return;
            $db->prepare('INSERT INTO ellsms_bale_messages (send_id, gateway_id, organization_id, user_id, kind, destination, content, available_at, created_at) VALUES '
                . implode(',', array_fill(0, count($rows), '(?,?,?,?,?,?,?,?,?)')))->execute($params);
        };
        if ($bulkJobId > 0) {
            $page = $db->prepare('SELECT id, mobile, content FROM ellsms_bulk_items WHERE job_id = ? AND id > ? ORDER BY id LIMIT 1000');
            for ($last = 0; ;) {
                $page->execute([$bulkJobId, $last]);
                $items = $page->fetchAll();
                if ($items === []) break;
                $last = (int)$items[count($items) - 1]['id'];
                $optouts = $originator !== '' ? line_optout_filter($originator, array_column($items, 'mobile')) : [];
                $insert(array_values(array_map(static fn(array $i): array => [(string)$i['mobile'], (string)$i['content']],
                    array_filter($items, static fn(array $i): bool => !isset($optouts[$i['mobile']])))));
            }
        } else {
            foreach (array_chunk($recipients, 1000) as $chunk) $insert(array_map(static fn(string $n): array => [$n, $content], $chunk));
        }
        $db->prepare('UPDATE ellsms_bale_sends SET total = ? WHERE id = ?')->execute([$count, $sendId]);
        $reserved = $count > 0 && ($price === 0 || wallet_reserve($userId, $price * $count, BALEGW_REF, (string)$sendId, 'reserve:bale_send:' . $sendId)['ok']);
        if (!$reserved) {
            // Taken back by hand, not by throwing: this may run inside the caller's own transaction.
            $db->prepare('DELETE FROM ellsms_bale_messages WHERE send_id = ?')->execute([$sendId]);
            $db->prepare('DELETE FROM ellsms_bale_sends WHERE id = ?')->execute([$sendId]);
        }
        return ['id' => $sendId, 'count' => $count, 'reserved' => $reserved];
    });
    if ($created['count'] === 0) return $fail('no_recipients', 'گیرنده‌ای برای ارسال به Bale وجود ندارد.');
    if (!$created['reserved']) return $short($price * $created['count']);
    Logger::info('bale_gateway.send_created', ['send_id' => $created['id'], 'user_id' => $userId, 'kind' => $kind, 'recipients' => $created['count']]);
    return ['ok' => true, 'id' => $created['id'], 'count' => $created['count'], 'cost' => $price * $created['count'], 'replayed' => false];
}

function balegw_send_find(array $user, int $id): ?array {
    if (!balegw_ready()) return null;
    [$where, $params] = balegw_scope_sql($user);
    $st = db()->prepare("SELECT s.* FROM ellsms_bale_sends s WHERE s.id = ? AND {$where}");
    $st->execute([$id, ...$params]);
    return $st->fetch() ?: null;
}

/** Drops what a send still has in the queue; those messages cost nothing. */
function balegw_send_cancel(array $user, int $id): bool {
    if (balegw_send_find($user, $id) === null) return false;
    $n = db_transaction(static function (PDO $db) use ($id): int {
        $st = $db->prepare("UPDATE ellsms_bale_messages SET status = 'cancelled', finished_at = ?, content = IF(kind = 'otp', '••••', content) WHERE send_id = ? AND status = 'queued'");
        $st->execute([balegw_now(), $id]);
        if ($st->rowCount() > 0) $db->prepare("UPDATE ellsms_bale_sends SET status = 'cancelled' WHERE id = ?")->execute([$id]);
        return $st->rowCount();
    });
    if ($n === 0) return false;
    audit((int)$user['id'], 'bale_gateway.send_cancelled', "#{$id} messages={$n}");
    balegw_finish([$id]);
    return true;
}

/* ---------------------------------------------------------------- the worker */

/**
 * One pass over every usable gateway: at most a second's worth of messages each (its `tps`), codes first.
 *
 * @return int messages handled
 */
function balegw_worker_pass(): int {
    if (!balegw_ready()) return 0;
    balegw_expire();
    $handled = 0;
    foreach (balegw_list() as $g) {
        if ($g['status'] !== 'active') {
            db()->prepare("UPDATE ellsms_bale_messages SET status = 'sending', claim_token = ?, claimed_at = ? WHERE gateway_id = ? AND status = 'queued' LIMIT 500")
                ->execute([$token = bin2hex(random_bytes(8)), balegw_now(), (int)$g['id']]);
            $rows = balegw_claimed($token);
            balegw_settle($rows, array_fill_keys(array_column($rows, 'id'), ['status' => 'failed', 'error' => 'درگاه بایگانی شده است.']));
            $handled += count($rows);
            continue;
        }
        // A gateway switched off or half set up keeps its queue until an admin fixes it.
        $kinds = array_values(array_filter(array_keys(BALEGW_KINDS), static fn(string $k): bool => balegw_problem($g, $k) === null));
        if ($kinds === []) continue;
        $startedAt = microtime(true);
        $rows = balegw_claim((int)$g['id'], $kinds, max(1, (int)$g['tps']));
        if ($rows === []) continue;
        $results = $calls = [];
        foreach ($rows as $m) {
            if (balegw_owner_blocked($m)) $results[$m['id']] = ['status' => 'failed', 'error' => 'حساب کاربری یا سازمان فرستنده غیرفعال است.'];
            else $calls[$m['id']] = balegw_message_call($g, $m);
        }
        $byId = array_column($rows, null, 'id');
        foreach (array_chunk($calls, 50, true) as $chunk) {
            foreach (balegw_calls($g, $chunk) as $id => $answer) $results[$id] = balegw_outcome($byId[$id], $answer);
        }
        balegw_settle($rows, $results);
        $handled += count($rows);
        $left = 1.0 - (microtime(true) - $startedAt);
        if ($left > 0 && count($rows) >= (int)$g['tps']) usleep((int)($left * 1_000_000));
    }
    return $handled;
}

/** @return list<array> */
function balegw_claimed(string $token): array {
    $st = db()->prepare("SELECT * FROM ellsms_bale_messages WHERE claim_token = ? AND status = 'sending' ORDER BY id");
    $st->execute([$token]);
    return $st->fetchAll();
}

/** Takes up to $limit due messages, codes before texts. Atomic: two workers never take the same one. */
function balegw_claim(int $gatewayId, array $kinds, int $limit): array {
    $token = bin2hex(random_bytes(8));
    foreach ($kinds as $kind) {
        if ($limit <= 0) break;
        $st = db()->prepare("UPDATE ellsms_bale_messages SET status = 'sending', claim_token = ?, claimed_at = ?, attempts = attempts + 1
                             WHERE status = 'queued' AND available_at <= ? AND gateway_id = ? AND kind = ? ORDER BY available_at, id LIMIT {$limit}");
        $st->execute([$token, balegw_now(), balegw_now(), $gatewayId, $kind]);
        $limit -= $st->rowCount();
    }
    return balegw_claimed($token);
}

/** The owner may have been suspended since the send was queued (a gradual send runs for hours). */
function balegw_owner_blocked(array $m): bool {
    $row = backend_find_user_by_id((int)$m['user_id']);
    return !is_backend_account_active($row) || (empty($row['is_admin']) && customer_account_block_reason((int)$m['user_id']) !== null)
        || in_array(organization_status($m['organization_id'] !== null ? (int)$m['organization_id'] : null), ['disabled', 'suspended'], true);
}

/** Pure: the state a message goes to after the provider's answer. */
function balegw_outcome(array $message, array $answer): array {
    if ($answer['ok'] && balegw_blacklisted($answer['data'])) {
        return ['status' => 'failed', 'code' => $answer['code'], 'error' => 'گیرنده در لیست سیاه سرویس‌دهنده است.'];
    }
    $out = ['code' => $answer['code'], 'error' => $answer['error'], 'provider_id' => $answer['ok'] ? balegw_provider_id($answer['data']) : null];
    if ($answer['ok']) return ['status' => 'accepted'] + $out;
    if ($answer['unknown']) return ['status' => 'unknown'] + $out;
    if ($answer['retry'] && (int)$message['attempts'] < BALEGW_MAX_ATTEMPTS) return ['status' => 'queued', 'delay' => $message['kind'] === 'otp' ? 5 : 60] + $out;
    return ['status' => 'failed'] + $out;
}

/**
 * Stores each claimed message's outcome and charges it, in one transaction per send: the charge of a
 * claim is one ledger row, so a large send does not write thousands of them.
 */
function balegw_settle(array $rows, array $results): void {
    $bySend = [];
    foreach ($rows as $m) $bySend[(int)$m['send_id']][] = $m;
    foreach ($bySend as $sendId => $messages) {
        usage_retry_snapshot_conflict(static fn() => db_transaction(static function (PDO $db) use ($sendId, $messages, $results): void {
            $st = $db->prepare('SELECT price_each FROM ellsms_bale_sends WHERE id = ?');
            $st->execute([$sendId]);
            $price = (int)$st->fetchColumn();
            $update = $db->prepare("UPDATE ellsms_bale_messages SET status = ?, provider_message_id = ?, status_code = ?, error = ?, cost_credits = ?, claim_token = NULL,
                                    available_at = ?, finished_at = ?, content = ? WHERE id = ? AND status = 'sending' AND claim_token <=> ?");
            $charged = 0;
            foreach ($messages as $m) {
                $r = $results[$m['id']];
                $final = $r['status'] !== 'queued';
                $cost = in_array($r['status'], ['accepted', 'unknown'], true) ? $price : 0;
                $update->execute([$r['status'], $r['provider_id'] ?? null, $r['code'] ?? null, isset($r['error']) ? mb_strimwidth((string)$r['error'], 0, 480, '…') : null, $cost,
                    $final ? $m['available_at'] : balegw_now((int)$r['delay']), $final ? balegw_now() : null,
                    $final && $m['kind'] === 'otp' ? '••••' : $m['content'], $m['id'], $m['claim_token']]);
                // A row somebody else settled meanwhile is not charged here.
                if ($update->rowCount() === 1 && $cost > 0) $charged++;
            }
            if ($charged > 0) {
                $commit = wallet_commit_reservation(BALEGW_REF, (string)$sendId, $charged * $price, 'commit:bale_send:' . $sendId . ':' . $messages[0]['id'] . ':' . $messages[0]['attempts'],
                    null, ['messages' => $charged, 'channel' => 'bale']);
                if (!$commit['ok']) throw new RuntimeException('Bale charge failed: ' . ($commit['reason'] ?? ''));
            }
        }));
    }
    foreach ($results as $r) Metrics::increment('bale_gateway.messages', 1, ['status' => $r['status']]);
    balegw_finish(array_keys($bySend));
}

/** Ends the sends with nothing left to do and gives back what they did not spend. */
function balegw_finish(array $sendIds): void {
    foreach ($sendIds as $id) {
        $st = db()->prepare("UPDATE ellsms_bale_sends s SET s.status = IF(s.status = 'cancelled', 'cancelled', 'completed'), s.finished_at = ?
                             WHERE s.id = ? AND s.finished_at IS NULL AND NOT EXISTS
                               (SELECT 1 FROM ellsms_bale_messages m WHERE m.send_id = s.id AND m.status IN ('queued','sending'))");
        $st->execute([balegw_now(), $id]);
        if ($st->rowCount() === 1) wallet_release_reservation(BALEGW_REF, (string)$id);
    }
}

/** Codes too old to be of use, and messages a dead worker left mid-call (their outcome is unknown). */
function balegw_expire(): void {
    $token = bin2hex(random_bytes(8));
    $st = db()->prepare("UPDATE ellsms_bale_messages SET status = 'sending', claim_token = ?, claimed_at = ? WHERE status = 'queued' AND kind = 'otp' AND created_at < ? LIMIT 500");
    $st->execute([$token, balegw_now(), balegw_now(-BALEGW_OTP_TTL_SECONDS)]);
    if ($st->rowCount() > 0) {
        $rows = balegw_claimed($token);
        balegw_settle($rows, array_fill_keys(array_column($rows, 'id'), ['status' => 'failed', 'error' => 'کد تایید به‌موقع ارسال نشد و منقضی شد.']));
    }
    $st = db()->prepare("SELECT * FROM ellsms_bale_messages WHERE status = 'sending' AND claimed_at < ? ORDER BY id LIMIT 500");
    $st->execute([balegw_now(-BALEGW_STUCK_SECONDS)]);
    if ($rows = $st->fetchAll()) {
        balegw_settle($rows, array_fill_keys(array_column($rows, 'id'), ['status' => 'unknown', 'error' => 'ارسال نیمه‌کاره ماند؛ وضعیت آن معلوم نیست.']));
    }
}

/** An admin found out that a message with an unknown outcome was not sent: its price goes back, once. */
function balegw_message_refund(int $messageId, int $actorId): bool {
    return db_transaction(static function (PDO $db) use ($messageId, $actorId): bool {
        $st = $db->prepare("SELECT * FROM ellsms_bale_messages WHERE id = ? AND status = 'unknown' FOR UPDATE");
        $st->execute([$messageId]);
        $m = $st->fetch();
        if (!$m) return false;
        if ((int)$m['cost_credits'] > 0) {
            wallet_credit((int)$m['user_id'], (int)$m['cost_credits'], 'refund', BALEGW_REF, (string)$m['send_id'], 'refund:bale_message:' . $messageId, $actorId, ['message_id' => $messageId]);
        }
        $db->prepare("UPDATE ellsms_bale_messages SET status = 'failed', cost_credits = 0, error = 'ارسال نشده بود؛ هزینه برگشت.' WHERE id = ?")->execute([$messageId]);
        audit($actorId, 'bale_gateway.refund', "message=#{$messageId} amount=" . (int)$m['cost_credits']);
        return true;
    });
}

/* ---------------------------------------------------------------- the API's view */

/**
 * An error as a customer may read it: what concerns their recipient or text stays, the state of the
 * platform's own provider account (token, IP, credit, sender) does not.
 */
function balegw_public_error(string $error): string {
    static $own = null;
    $own ??= array_merge(array_map('balegw_status_message', [5, 6, 22, 24]), ['گیرنده در لیست سیاه سرویس‌دهنده است.', 'کد تایید به‌موقع ارسال نشد و منقضی شد.',
        'ارسال نشده بود؛ هزینه برگشت.', 'حساب کاربری یا سازمان فرستنده غیرفعال است.']);
    return in_array($error, $own, true) ? $error : 'سرویس Bale پیام را نپذیرفت یا پاسخ نداد.';
}

/** @return array<string,mixed> a send with its messages (an API send has at most 100) */
function balegw_send_public(array $send): array {
    $st = db()->prepare('SELECT destination, status, error, cost_credits, finished_at FROM ellsms_bale_messages WHERE send_id = ? ORDER BY id LIMIT 100');
    $st->execute([(int)$send['id']]);
    $messages = [];
    $cost = 0;
    foreach ($st->fetchAll() as $m) {
        $cost += (int)$m['cost_credits'];
        $messages[] = ['destination' => (string)$m['destination'], 'status' => (string)$m['status'], 'error' => $m['error'] !== null ? balegw_public_error((string)$m['error']) : null, 'cost' => (int)$m['cost_credits'],
            'finished_at' => $m['finished_at'] !== null ? date('c', strtotime((string)$m['finished_at'])) : null];
    }
    return ['id' => (int)$send['id'], 'kind' => (string)$send['kind'], 'status' => (string)$send['status'], 'total' => (int)$send['total'], 'cost' => $cost,
        'max_cost' => (int)$send['total'] * (int)$send['price_each'], 'messages' => $messages, 'created_at' => date('c', strtotime((string)$send['created_at']))];
}

/** The `bale` object of an answer to a message sent with "bale": true: the SMS is never held back by it. */
function balegw_copy_public(array $r): array {
    return $r['ok']
        ? ['status' => 'queued', 'id' => $r['id'], 'count' => $r['count'], 'max_cost' => $r['cost']]
        : ['status' => 'not_sent', 'reason' => $r['code'], 'message' => $r['error']];
}
