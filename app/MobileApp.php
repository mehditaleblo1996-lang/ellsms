<?php
/**
 * ELLSMS — the Android app's sign-in, device tokens and web hand-off (docs/mobile-app.md).
 *
 * The app signs in with the panel's own username and password (and the account's second step, SMS
 * code or Google Authenticator, when it has one), exactly the rules of public/login.php: panel access,
 * reseller host, blocked sub-account. It then holds a device token (`ellm_` + 64 hex; only its SHA-256
 * is stored in ellsms_mobile_tokens) that the mobile API (public/api/mobile.php) reads on every call.
 *
 * A token ends when:
 *   - the user signs out on the device, or removes the device from «دستگاه‌های متصل» in the app;
 *   - it is not used for MOBILE_TOKEN_TTL_DAYS days (sliding — every use pushes the end forward);
 *   - the account's password changes (the token keeps the password version it signed in under,
 *     app/PasswordSecurity.php), or the account loses panel access / is deactivated / blocked.
 *
 * Panel pages the app has no native screen for open in its web view: the app asks for a one-time
 * 60-second code (ellsms_mobile_web_codes) and loads /mobile/sso?code=…, which starts an ordinary
 * panel session for the same user (public/mobile-sso.php). Inside the app, the panel hides its own
 * sidebar and top bar (mobile_app_request(), app/views/header.php) since the app has its own.
 *
 * Schema: db/migrations/2026_12_01_mobile_app.sql.
 */

declare(strict_types=1);

const MOBILE_TOKEN_PREFIX = 'ellm_';
const MOBILE_CHALLENGE_TTL_SECONDS = 600;
const MOBILE_CHALLENGE_MAX_ATTEMPTS = 6;
const MOBILE_WEB_CODE_TTL_SECONDS = 60;
/** last_used_at / expires_at are rewritten at most this often per token. */
const MOBILE_TOKEN_TOUCH_SECONDS = 300;
/** The User-Agent marker the app's web view adds (`… EllsmsApp/1.0`). */
const MOBILE_APP_UA_MARKER = 'EllsmsApp/';

function mobile_api_enabled(): bool {
    return (env('MOBILE_API_ENABLED', '1') ?? '1') !== '0';
}

function mobile_token_ttl_days(): int {
    return max(1, min(365, (int)(env('MOBILE_TOKEN_TTL_DAYS', '60') ?? '60')));
}

/** True when the request comes from the app's web view (the panel then hides its own chrome). */
function mobile_app_request(): bool {
    return str_contains((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), MOBILE_APP_UA_MARKER);
}

function mobile_hash(string $raw): string {
    return hash('sha256', $raw);
}

/** Pure: a printable, bounded device/app label from client input. */
function mobile_clean_label(mixed $raw, int $max = 120): string {
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim((string)$raw)) ?? '';
    return mb_substr($s, 0, $max);
}

/** Pure: does $raw look like a token this module issued? */
function mobile_token_well_formed(string $raw): bool {
    return preg_match('/^' . MOBILE_TOKEN_PREFIX . '[0-9a-f]{64}$/', $raw) === 1;
}

/**
 * Pure: the panel path a web hand-off may open — a local absolute path only (no scheme, no host, no
 * `//`, no backslash, no control characters). Anything else opens the dashboard.
 */
function mobile_safe_target(string $path): string {
    $path = trim($path);
    if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || str_contains($path, '\\')
        || preg_match('/[\x00-\x1F\x7F]/', $path) || preg_match('#^/+(mobile/sso|logout|login)#i', $path)
        || strlen($path) > 500) {
        return '/dashboard';
    }
    return $path;
}

/* ==========================================================================
   Sign-in rules (the same as public/login.php)
   ========================================================================== */

/**
 * Why this account may not sign in (a Persian message for the app), or null when it may. Run after
 * the password has been checked.
 */
function mobile_login_refusal(array $u): ?string {
    $m = db()->prepare('SELECT panel_access FROM ellsms_meta WHERE user_id = ?');
    $m->execute([(int)$u['id']]);
    if (!(int)$m->fetchColumn()) {
        return 'این حساب وجود دارد، اما دسترسی به پنل برای آن فعال نشده است. از مدیر پنل بخواهید دسترسی بدهد.';
    }
    if (($hostRefusal = reseller_host_login_refusal((int)$u['id'], reseller_brand_for_host())) !== null) {
        return reseller_error_message($hostRefusal);
    }
    if (($blockReason = customer_account_block_reason((int)$u['id'])) !== null) {
        return customer_block_message($blockReason);
    }
    return null;
}

/** ['sms' => bool, 'totp' => bool] — the account's second-step methods. */
function mobile_mfa_methods(int $userId): array {
    $st = db()->prepare('SELECT twofa_enabled FROM ellsms_meta WHERE user_id = ?');
    $st->execute([$userId]);
    return ['sms' => (bool)$st->fetchColumn(), 'totp' => totp_enabled($userId)];
}

/** Pure: 0912***4567 — enough to recognise one's own number. */
function mobile_mask_mobile(string $mobile): string {
    $mobile = preg_replace('/\D/', '', $mobile) ?? '';
    if (strlen($mobile) < 7) return $mobile === '' ? '' : str_repeat('*', strlen($mobile));
    return substr($mobile, 0, 4) . str_repeat('*', strlen($mobile) - 8 > 0 ? strlen($mobile) - 8 : 3) . substr($mobile, -4);
}

/* ==========================================================================
   Device tokens
   ========================================================================== */

/** Issues a device token. @return array{token:string, id:int, expires_at:string} */
function mobile_token_issue(int $userId, string $deviceName, string $platform, string $appVersion): array {
    $raw = MOBILE_TOKEN_PREFIX . bin2hex(random_bytes(32));
    $expires = (new DateTimeImmutable('now'))->modify('+' . mobile_token_ttl_days() . ' days')->format('Y-m-d H:i:s');
    db()->prepare('INSERT INTO ellsms_mobile_tokens (user_id, token_hash, device_name, platform, app_version, password_version, created_ip, last_ip, expires_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$userId, mobile_hash($raw), mobile_clean_label($deviceName), mobile_clean_label($platform, 20) ?: 'android',
                   mobile_clean_label($appVersion, 40), account_password_version($userId), client_ip(), client_ip(), $expires]);
    $id = (int)db()->lastInsertId();
    audit($userId, 'mobile.login', 'device #' . $id . ' ' . mobile_clean_label($deviceName));
    Logger::info('mobile.token.issued', ['user_id' => $userId, 'token_id' => $id]);
    return ['token' => $raw, 'id' => $id, 'expires_at' => $expires];
}

/**
 * The token row for $raw when it is still good, with the account behind it able to use the panel;
 * null otherwise (never says which condition failed). Slides the expiry forward.
 */
function mobile_token_authenticate(string $raw): ?array {
    if (!mobile_token_well_formed($raw)) return null;
    $st = db()->prepare('SELECT * FROM ellsms_mobile_tokens WHERE token_hash = ? LIMIT 1');
    $st->execute([mobile_hash($raw)]);
    $row = $st->fetch();
    if (!$row || $row['revoked_at'] !== null || strtotime((string)$row['expires_at']) <= time()) return null;
    $userId = (int)$row['user_id'];
    if ((int)$row['password_version'] !== account_password_version($userId)) {
        mobile_token_revoke_row((int)$row['id'], 'password_changed');
        return null;
    }
    $u = backend_find_user_by_id($userId);
    if (!$u || !$u['active'] || $u['deleted'] || !$u['panel_access'] || customer_account_block_reason($userId) !== null) {
        return null;
    }
    if (time() - (int)strtotime((string)$row['last_used_at']) >= MOBILE_TOKEN_TOUCH_SECONDS) {
        $expires = (new DateTimeImmutable('now'))->modify('+' . mobile_token_ttl_days() . ' days')->format('Y-m-d H:i:s');
        db()->prepare('UPDATE ellsms_mobile_tokens SET last_used_at = NOW(), last_ip = ?, expires_at = ? WHERE id = ?')
            ->execute([client_ip(), $expires, (int)$row['id']]);
    }
    return $row;
}

function mobile_token_revoke_row(int $tokenId, string $reason): void {
    db()->prepare('UPDATE ellsms_mobile_tokens SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL')->execute([$tokenId]);
    Logger::info('mobile.token.revoked', ['token_id' => $tokenId, 'reason' => $reason]);
}

/** Revokes one of $userId's own devices. False when it is not theirs or already gone. */
function mobile_token_revoke_for_user(int $userId, int $tokenId): bool {
    $st = db()->prepare('UPDATE ellsms_mobile_tokens SET revoked_at = NOW() WHERE id = ? AND user_id = ? AND revoked_at IS NULL');
    $st->execute([$tokenId, $userId]);
    if ($st->rowCount() > 0) {
        audit($userId, 'mobile.device.revoke', '#' . $tokenId);
        return true;
    }
    return false;
}

/** The user's signed-in devices, newest use first. */
function mobile_tokens_for_user(int $userId): array {
    $st = db()->prepare('SELECT id, device_name, platform, app_version, created_at, last_used_at, last_ip, expires_at
                         FROM ellsms_mobile_tokens WHERE user_id = ? AND revoked_at IS NULL AND expires_at > NOW()
                         ORDER BY last_used_at DESC LIMIT 50');
    $st->execute([$userId]);
    return $st->fetchAll();
}

/* ==========================================================================
   Second sign-in step
   ========================================================================== */

/** @return string the raw challenge id handed to the app */
function mobile_challenge_create(int $userId, string $method, string $deviceName, string $platform, string $appVersion): string {
    $raw = bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO ellsms_mobile_challenges (challenge_hash, user_id, method, device_name, platform, app_version, expires_at)
                   VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ' . MOBILE_CHALLENGE_TTL_SECONDS . ' SECOND))')
        ->execute([mobile_hash($raw), $userId, $method, mobile_clean_label($deviceName), mobile_clean_label($platform, 20) ?: 'android', mobile_clean_label($appVersion, 40)]);
    // Old challenges are useless after ten minutes; a little housekeeping on every new one.
    db()->exec('DELETE FROM ellsms_mobile_challenges WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY) LIMIT 500');
    return $raw;
}

/** A live (unused, unexpired, tries left) challenge, or null. */
function mobile_challenge_find(string $raw): ?array {
    if (!preg_match('/^[0-9a-f]{48}$/', $raw)) return null;
    $st = db()->prepare('SELECT * FROM ellsms_mobile_challenges WHERE challenge_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1');
    $st->execute([mobile_hash($raw)]);
    $row = $st->fetch();
    if (!$row || (int)$row['attempts'] >= MOBILE_CHALLENGE_MAX_ATTEMPTS) return null;
    return $row;
}

function mobile_challenge_update(int $id, array $fields): void {
    $sets = [];
    $params = [];
    foreach ($fields as $col => $value) {
        if (!in_array($col, ['method', 'sms_sent_at', 'attempts', 'used_at'], true)) continue;
        $sets[] = "{$col} = ?";
        $params[] = $value;
    }
    if ($sets === []) return;
    $params[] = $id;
    db()->prepare('UPDATE ellsms_mobile_challenges SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
}

/* ==========================================================================
   Opening panel pages inside the app
   ========================================================================== */

/** A one-time code for /mobile/sso. @return string the raw code */
function mobile_web_code_issue(int $tokenId, int $userId, string $target): string {
    $raw = bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO ellsms_mobile_web_codes (code_hash, token_id, user_id, target, expires_at)
                   VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ' . MOBILE_WEB_CODE_TTL_SECONDS . ' SECOND))')
        ->execute([mobile_hash($raw), $tokenId, $userId, mobile_safe_target($target)]);
    db()->exec('DELETE FROM ellsms_mobile_web_codes WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY) LIMIT 500');
    return $raw;
}

/**
 * Uses a code once: the row (user_id, target) when it was live and its device token still is, else
 * null. A second use of the same code always fails.
 */
function mobile_web_code_consume(string $raw): ?array {
    if (!preg_match('/^[0-9a-f]{48}$/', $raw)) return null;
    $st = db()->prepare('UPDATE ellsms_mobile_web_codes SET used_at = NOW() WHERE code_hash = ? AND used_at IS NULL AND expires_at > NOW()');
    $st->execute([mobile_hash($raw)]);
    if ($st->rowCount() !== 1) return null;
    $st = db()->prepare('SELECT c.user_id, c.target, t.revoked_at, t.expires_at, t.password_version
                         FROM ellsms_mobile_web_codes c JOIN ellsms_mobile_tokens t ON t.id = c.token_id
                         WHERE c.code_hash = ?');
    $st->execute([mobile_hash($raw)]);
    $row = $st->fetch();
    if (!$row || $row['revoked_at'] !== null || strtotime((string)$row['expires_at']) <= time()
        || (int)$row['password_version'] !== account_password_version((int)$row['user_id'])) {
        return null;
    }
    return ['user_id' => (int)$row['user_id'], 'target' => mobile_safe_target((string)$row['target'])];
}

/* ==========================================================================
   The menu the app shows
   ========================================================================== */

/** Pure: panel_nav()'s groups as a JSON-friendly list. */
function mobile_menu_from_groups(array $groups): array {
    $out = [];
    foreach ($groups as $id => [$label, $items]) {
        $list = [];
        foreach ($items as $key => $item) {
            [$href, $itemLabel, $icon] = $item + ['', '', ''];
            $list[] = ['key' => (string)$key, 'label' => (string)$itemLabel, 'icon' => (string)$icon, 'href' => (string)$href];
        }
        $out[] = ['id' => (string)$id, 'label' => (string)$label, 'items' => $list];
    }
    return $out;
}

function mobile_menu(array $me): array {
    require_once __DIR__ . '/PanelNav.php';
    return mobile_menu_from_groups(panel_nav($me)['groups']);
}
