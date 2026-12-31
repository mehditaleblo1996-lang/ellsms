<?php
/**
 * ELLSMS — changing the mobile number of an account (docs/change-mobile.md).
 *
 * The user (admin or not) does it on «حساب کاربری» ← «امنیت»: the new number, then the code texted to the
 * CURRENT one, so nobody with just an open session can move sign-in codes to their own phone. A platform
 * admin sets any account's number on /users.php without a code — the way out for someone who lost the SIM.
 *
 * The pending change lives in the user's own session, bound to the account, both numbers and an expiry;
 * asking and guessing are also limited in the database, so a new session resets neither.
 */

declare(strict_types=1);

const MOBILE_CHANGE_SESSION_KEY = 'mobile_change';
const MOBILE_CHANGE_OFF_MESSAGE = 'تغییر شماره موبایل توسط کاربر غیرفعال است؛ برای تغییر شماره با پشتیبانی تماس بگیرید.';

/** «تنظیمات» ← «تغییر شماره موبایل»: whether users may change their own number (off until switched on). Admins on /users.php always may. */
function mobile_change_self_enabled(): bool {
    return setting_fresh('mobile_change_enabled', '0') === '1';
}

/** An Iranian mobile as 98912…, from whatever was typed (Persian digits, 0912…, +98…), or null. */
function mobile_change_normalize(string $raw): ?string {
    $mobile = normalize_msisdn(from_persian_digits($raw));
    return $mobile !== null && preg_match('/^989\d{9}$/', $mobile) ? $mobile : null;
}

/** «0912***4567»: enough to recognise the number. */
function mobile_change_mask(string $mobile): string {
    $local = '0' . substr((string)normalize_msisdn($mobile), 2);
    return substr($local, 0, 4) . '***' . substr($local, -4);
}

/**
 * Records who changed what: ellsms_audit_log, and «لاگ فعالیت‌ها» (/logs.php), whose row carries the actor's
 * name, IP and time by itself.
 */
function contact_change_log(string $action, int $actorId, int $userId, string $old, string $new): void {
    audit($actorId, $action, ($actorId !== $userId || str_starts_with($action, 'user.') ? "#{$userId} " : '') . $old . ' -> ' . $new);
    if (function_exists('audit_mongo_event')) {
        // Not 'old'/'new': audit_redact_key() blanks every key containing 'new'.
        audit_mongo_event($action, ['request' => ['target_user_id' => $userId, 'before' => $old, 'after' => $new]], true);
    }
}

/** Writes the number and cancels sign-in codes already sent to the previous one. */
function account_mobile_set(int $userId, string $mobile): void {
    backend_update_user_mobile($userId, $mobile);
    db()->prepare('UPDATE ellsms_2fa_codes SET superseded_at = NOW() WHERE user_id = ? AND consumed = 0 AND superseded_at IS NULL')
        ->execute([$userId]);
}

/** The change waiting for its code in this session, or null (none, another account's, or expired). */
function mobile_change_pending(int $userId): ?array {
    $pending = $_SESSION[MOBILE_CHANGE_SESSION_KEY] ?? null;
    if (!is_array($pending) || $pending['user_id'] !== $userId || $pending['expires_at'] <= time()) {
        unset($_SESSION[MOBILE_CHANGE_SESSION_KEY]);
        return null;
    }
    return $pending;
}

function mobile_change_cancel(): void {
    unset($_SESSION[MOBILE_CHANGE_SESSION_KEY]);
}

/**
 * Step 1: texts a code to the account's current number. Needs app/backend.php (dispatch_message()).
 *
 * @return array{0:bool,1:string} [ok, message for the user]
 */
function mobile_change_start(int $userId, string $newRaw, string $repeatRaw): array {
    if (!mobile_change_self_enabled()) return [false, MOBILE_CHANGE_OFF_MESSAGE];
    $new = mobile_change_normalize($newRaw);
    if ($new === null) return [false, 'شماره موبایل جدید معتبر نیست. نمونه: 09121234567'];
    if ($new !== mobile_change_normalize($repeatRaw)) return [false, 'شماره موبایل جدید و تکرار آن یکسان نیستند.'];

    $current = normalize_msisdn((string)(backend_find_user_login_state_by_id($userId)['mobile'] ?? ''));
    if ($current === null) return [false, 'برای این حساب شماره‌ی معتبری ثبت نشده است؛ برای ثبت شماره با پشتیبانی تماس بگیرید.'];
    if ($new === $current) return [false, 'این شماره همین حالا شماره‌ی حساب شماست.'];

    $bucket = rate_limit_bucket('mobile_change_send', 'user', (string)$userId);
    $wait = max(rate_limit_wait($bucket, 1, TWOFA_RESEND_COOLDOWN), rate_limit_wait($bucket, ...twofa_limit('resend')));
    if ($wait > 0) {
        return [false, 'برای دریافت کد جدید ' . to_persian_digits((string)$wait) . ' ثانیه‌ی دیگر دوباره تلاش کنید.'];
    }
    rate_limit_hit($bucket, ...twofa_limit('resend'));

    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $text = "کد تغییر شماره موبایل حساب شما: {$code}\n"
        . 'شماره‌ی جدید: 0' . substr($new, 2) . "\n"
        . login_code_validity_text() . "\n"
        . 'اگر شما درخواست نداده‌اید، کد را به کسی ندهید و رمز عبورتان را عوض کنید.';
    // Channel 'login' keeps it, like a sign-in code, visible to platform admins only.
    [$ok, $info] = system_account_send('login', $current, $text, 'otp', 'mobile_change', $userId . ':' . bin2hex(random_bytes(6)), $userId, true);
    if (!$ok) return [false, 'ارسال کد تأیید ممکن نشد: ' . $info];

    $_SESSION[MOBILE_CHANGE_SESSION_KEY] = [
        'user_id' => $userId, 'old' => $current, 'new' => $new,
        'code_hash' => hash('sha256', $code), 'expires_at' => time() + TWOFA_CODE_TTL_SECONDS, 'attempts' => 0,
    ];
    Logger::info('account.mobile_change_requested', ['user_id' => $userId]);
    return [true, 'کد تأیید به شماره‌ی فعلی شما (' . mobile_change_mask($current) . ') پیامک شد.'];
}

/**
 * Step 2: the code from the current number; the new number is saved.
 *
 * @return array{0:bool,1:string} [ok, message for the user]
 */
function mobile_change_confirm(int $userId, string $code): array {
    if (!mobile_change_self_enabled()) {
        mobile_change_cancel();
        return [false, MOBILE_CHANGE_OFF_MESSAGE];
    }
    $pending = mobile_change_pending($userId);
    if ($pending === null) return [false, 'مهلت کد تمام شده است؛ دوباره درخواست تغییر شماره بدهید.'];

    $limit = twofa_limit('verify');
    $bucket = rate_limit_bucket('mobile_change_verify', 'user', (string)$userId);
    if ($pending['attempts'] >= TWOFA_MAX_ATTEMPTS || rate_limit_wait($bucket, ...$limit) > 0) {
        mobile_change_cancel();
        return [false, 'تعداد کدهای اشتباه بیش از حد مجاز بود؛ چند دقیقه‌ی دیگر دوباره درخواست بدهید.'];
    }
    if (!hash_equals($pending['code_hash'], hash('sha256', from_persian_digits(trim($code))))) {
        rate_limit_hit($bucket, ...$limit);
        $_SESSION[MOBILE_CHANGE_SESSION_KEY]['attempts']++;
        return [false, 'کد تأیید درست نیست.'];
    }

    mobile_change_cancel();
    // An admin may have set another number while the code was on its way: that one stands.
    if (normalize_msisdn((string)(backend_find_user_login_state_by_id($userId)['mobile'] ?? '')) !== $pending['old']) {
        return [false, 'شماره‌ی حساب در این فاصله تغییر کرده است؛ دوباره درخواست بدهید.'];
    }
    try {
        account_mobile_set($userId, $pending['new']);
    } catch (PDOException $e) {
        Logger::error('account.mobile_change_failed', ['user_id' => $userId, 'exception' => $e]);
        return [false, 'ذخیره‌ی شماره ممکن نشد؛ با پشتیبانی تماس بگیرید.'];
    }
    contact_change_log('mobile.change', $userId, $userId, $pending['old'], $pending['new']);
    Logger::info('account.mobile_changed', ['user_id' => $userId]);
    return [true, 'شماره موبایل حساب به ' . mobile_change_mask($pending['new']) . ' تغییر کرد.'];
}

/**
 * A platform admin sets $userId's number, without a code. The caller has already checked who may.
 *
 * @return array{0:bool,1:string} [ok, message for the admin]
 */
function mobile_change_by_admin(int $adminId, int $userId, string $newRaw): array {
    $new = mobile_change_normalize($newRaw);
    if ($new === null) return [false, 'شماره موبایل معتبر نیست. نمونه: 09121234567'];
    $old = (string)(backend_find_user_login_state_by_id($userId)['mobile'] ?? '');
    if ($new === normalize_msisdn($old)) return [false, 'این شماره همین حالا شماره‌ی این حساب است.'];
    try {
        account_mobile_set($userId, $new);
    } catch (PDOException $e) {
        Logger::error('account.mobile_change_failed', ['user_id' => $userId, 'actor_id' => $adminId, 'exception' => $e]);
        return [false, 'ذخیره‌ی شماره در سامانه‌ی مرکزی ممکن نشد.'];
    }
    contact_change_log('user.mobile_change', $adminId, $userId, $old, $new);
    Logger::info('user.mobile_changed', ['actor_id' => $adminId, 'target_id' => $userId]);
    return [true, 'شماره موبایل حساب تغییر کرد.'];
}

/**
 * A platform admin sets $userId's e-mail address. The caller has already checked who may.
 *
 * @return array{0:bool,1:string} [ok, message for the admin]
 */
function email_change_by_admin(int $adminId, int $userId, string $newRaw): array {
    $new = trim($newRaw);
    if (strlen($new) > 190 || filter_var($new, FILTER_VALIDATE_EMAIL) === false) return [false, 'ایمیل معتبر نیست. نمونه: name@example.com'];
    $old = (string)(backend_find_user_by_id($userId)['email'] ?? '');
    if ($new === $old) return [false, 'این ایمیل همین حالا ایمیل این حساب است.'];
    try {
        backend_update_user_email($userId, $new);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') return [false, 'این ایمیل برای حساب دیگری ثبت شده است.'];
        Logger::error('account.email_change_failed', ['user_id' => $userId, 'actor_id' => $adminId, 'exception' => $e]);
        return [false, 'ذخیره‌ی ایمیل در سامانه‌ی مرکزی ممکن نشد.'];
    }
    contact_change_log('user.email_change', $adminId, $userId, $old, $new);
    Logger::info('user.email_changed', ['actor_id' => $adminId, 'target_id' => $userId]);
    return [true, 'ایمیل حساب تغییر کرد.'];
}
