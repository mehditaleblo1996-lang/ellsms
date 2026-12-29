<?php
/**
 * PishgamRayan's messenger web service — the provider behind Bale gateways (app/BaleGateways.php,
 * docs/bale-gateways.md). From its two guides («ارسال پیامک احراز هویت پیام‌رسان بله» 1.0 and
 * «ارسال پیامک به شبکه‌های اجتماعی» 1.0):
 *   {base}/SocialMedia/<Method>            base: https://smsapi.pishgamrayan.com
 *   header  Authorization: <token>         (no "Bearer"); the calling server's IP must be approved
 *   SendBaleOtp      {senderNumber, codes[], recipientNumbers[]}  -> {MessageId, statusCode: 32}
 *   SendSocialMedia  {senderNumber, messageBody, recipientNumbers[], socialMediaFileId}
 *                    -> {statusCode: 0, scheduledMessageId, blackListCount}; the file must be approved
 *   CreateFile (multipart title, file), DeleteFile, GetSocialMediaFiles, GetSocialMediaPrivateNumbers
 *
 * One answer covers a whole request and does not say which recipient failed, so every message is sent in
 * a request of its own (several at once): its outcome, and its charge, are then its own. The guides
 * document no delivery-status method; «پذیرفته شد» (accepted) is the last state there is.
 *
 * Nothing secret is logged: failures log the method and the status only.
 */

declare(strict_types=1);

const BALEGW_PISHGAM_BASE_URL = 'https://smsapi.pishgamrayan.com';
const BALEGW_SECRET_PURPOSE = 'ellsms.bale_gateway.secret.v1';
const BALEGW_FILE_EXT = ['png', 'jpg', 'jpeg', 'pdf', 'mp3', 'mp4', 'mkv'];
const BALEGW_FILE_MAX_BYTES = 10 * 1024 * 1024;
const BALEGW_FILE_STATES = [1 => 'در انتظار تأیید', 2 => 'تأیید شده', 3 => 'رد شده'];
/** The provider's codes that mean "taken": done, sent single, sent one-to-one, OTP sent. */
const BALEGW_SUCCESS_CODES = [0, 1, 2, 32];
/** The provider did not take the message and says so for a passing reason: worth another try. */
const BALEGW_RETRY_CODES = [20, 21, 27];

class BaleGatewaySecretException extends AppException {}

function balegw_status_message(int $code): string {
    return [
        4  => 'تعداد کدها با تعداد گیرندگان همخوانی ندارد.',
        66 => 'موجودی حساب سرویس‌دهنده کافی نیست.',
    ][$code] ?? LBA_STATUS_MESSAGES[$code] ?? ('خطای سرویس‌دهنده (کد ' . $code . ')');
}

/* ---------------------------------------------------------------- the token */

function balegw_secret_key(): ?string {
    $master = (string)env('SMS_GATEWAY_MASTER_KEY', '');
    return strlen($master) < 32 ? null : hash_hkdf('sha256', $master, 32, BALEGW_SECRET_PURPOSE);
}

function balegw_token_put(int $gatewayId, string $token): void {
    $key = balegw_secret_key();
    if ($key === null) {
        throw new BaleGatewaySecretException('برای ذخیره‌ی توکن، SMS_GATEWAY_MASTER_KEY (حداقل ۳۲ نویسه) باید تنظیم شده باشد.');
    }
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($token, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($ciphertext === false) throw new BaleGatewaySecretException('رمزگذاری توکن ممکن نشد.');
    db()->prepare('INSERT INTO ellsms_bale_gateway_secrets (gateway_id, ciphertext, nonce, tag, key_fingerprint) VALUES (?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE ciphertext = VALUES(ciphertext), nonce = VALUES(nonce), tag = VALUES(tag), key_fingerprint = VALUES(key_fingerprint)')
        ->execute([$gatewayId, $ciphertext, $nonce, $tag, lba_secret_fingerprint($key)]);
}

/** The decrypted token, or '' when absent or encrypted under another master key. */
function balegw_token_get(int $gatewayId): string {
    $key = balegw_secret_key();
    if ($key === null) return '';
    $st = db()->prepare('SELECT ciphertext, nonce, tag, key_fingerprint FROM ellsms_bale_gateway_secrets WHERE gateway_id = ?');
    $st->execute([$gatewayId]);
    $row = $st->fetch();
    if (!$row || $row['key_fingerprint'] !== lba_secret_fingerprint($key)) return '';
    $plain = openssl_decrypt((string)$row['ciphertext'], 'aes-256-gcm', $key, OPENSSL_RAW_DATA, (string)$row['nonce'], (string)$row['tag']);
    return $plain === false ? '' : $plain;
}

/* ---------------------------------------------------------------- HTTP */

/**
 * Runs several calls at once and answers each under its own key.
 *
 * Every answer is one of three outcomes: ok (taken); not ok with `unknown` (no readable answer after the
 * request went out — it may have been carried out); not ok without it (a definite refusal). `retry`
 * marks a refusal or a failed connection that surely sent nothing and may pass.
 *
 * @param array<array-key, array{method:string, path:string, json?:array, form?:array, query?:array}> $calls
 * @return array<array-key, array{ok:bool, unknown:bool, retry:bool, code:?int, http:int, data:mixed, error:?string}>
 */
function balegw_calls(array $gateway, array $calls, int $timeoutMs = 15000): array {
    $refused = static fn(string $error): array => ['ok' => false, 'unknown' => false, 'retry' => false, 'code' => null, 'http' => 0, 'data' => null, 'error' => $error];
    $token = balegw_token_get((int)$gateway['id']);
    if ($token === '') return array_map(static fn() => $refused('توکن درگاه ذخیره نشده یا با کلید فعلی قابل خواندن نیست.'), $calls);
    $base = rtrim((string)$gateway['base_url'], '/') . '/SocialMedia/';
    $check = gateway_endpoint_allowed($base);
    if (!$check['ok']) return array_map(static fn() => $refused('آدرس درگاه مجاز نیست (' . $check['reason'] . ').'), $calls);

    $multi = curl_multi_init();
    $handles = [];
    foreach ($calls as $key => $call) {
        $headers = ['Authorization: ' . $token, 'Accept: application/json'];
        $options = [
            CURLOPT_CUSTOMREQUEST => $call['method'], CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 5000, CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (isset($call['json'])) {
            $options[CURLOPT_POSTFIELDS] = json_encode($call['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        } elseif (isset($call['form'])) {
            $options[CURLOPT_POSTFIELDS] = $call['form'];
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        if ($check['resolve'] !== []) $options[CURLOPT_RESOLVE] = $check['resolve'];
        $ch = curl_init($base . $call['path'] . (empty($call['query']) ? '' : '?' . http_build_query($call['query'])));
        curl_setopt_array($ch, $options);
        curl_multi_add_handle($multi, $ch);
        $handles[$key] = $ch;
    }
    do {
        $state = curl_multi_exec($multi, $running);
        if ($running > 0) curl_multi_select($multi, 0.5);
    } while ($running > 0 && $state === CURLM_OK);
    $errno = [];
    while ($done = curl_multi_info_read($multi)) $errno[spl_object_id($done['handle'])] = (int)$done['result'];

    $out = [];
    foreach ($handles as $key => $ch) {
        $out[$key] = balegw_answer((string)curl_multi_getcontent($ch), (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            $errno[spl_object_id($ch)] ?? CURLE_RECV_ERROR, (float)curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0.0);
        $method = (string)$calls[$key]['path'];
        $result = $out[$key]['ok'] ? 'ok' : ($out[$key]['unknown'] ? 'unknown' : 'refused');
        Metrics::increment('bale_gateway.calls', 1, ['method' => $method, 'result' => $result]);
        if (!$out[$key]['ok']) {
            Logger::warning('bale_gateway.call_failed', ['gateway_id' => (int)$gateway['id'], 'method' => $method, 'http' => $out[$key]['http'], 'status_code' => $out[$key]['code'], 'outcome' => $result]);
        }
        curl_multi_remove_handle($multi, $ch);
    }
    curl_multi_close($multi);
    return $out;
}

/** Pure: what one HTTP answer means. $connected = the request could have left this server. */
function balegw_answer(string $raw, int $http, int $errno, bool $connected): array {
    $data = $raw === '' ? null : json_decode($raw, true, 64, JSON_BIGINT_AS_STRING);
    $code = is_array($data) && is_numeric(lba_field($data, 'statusCode')) ? (int)lba_field($data, 'statusCode') : null;
    $out = ['ok' => false, 'unknown' => false, 'retry' => false, 'code' => $code, 'http' => $http, 'data' => $data, 'error' => null];
    if ($errno !== CURLE_OK || $http === 0) {
        return ['unknown' => $connected, 'retry' => !$connected, 'error' => $connected ? 'پاسخ سرویس‌دهنده نرسید.' : 'اتصال به سرویس‌دهنده برقرار نشد.'] + $out;
    }
    if ($http >= 200 && $http < 300 && in_array($code, BALEGW_SUCCESS_CODES, true)) {
        return ['ok' => true] + $out;
    }
    if ($code !== null && !in_array($code, BALEGW_SUCCESS_CODES, true)) {
        return ['retry' => in_array($code, BALEGW_RETRY_CODES, true), 'error' => balegw_status_message($code)] + $out;
    }
    if ($http === 429) return ['retry' => true, 'error' => 'تعداد درخواست‌ها بیشتر از حد مجاز سرویس‌دهنده بود.'] + $out;
    if ($http >= 400 && $http < 500 && $http !== 408) {
        return ['error' => 'سرویس‌دهنده درخواست را نپذیرفت (HTTP ' . $http . ').'] + $out;
    }
    return ['unknown' => true, 'error' => 'پاسخ سرویس‌دهنده قابل خواندن نبود (HTTP ' . $http . ').'] + $out;
}

function balegw_call(array $gateway, string $method, string $path, array $extra = [], int $timeoutMs = 15000): array {
    return balegw_calls($gateway, [['method' => $method, 'path' => $path] + $extra], $timeoutMs)[0];
}

/** The call that sends one message row (ellsms_bale_messages). */
function balegw_message_call(array $gateway, array $message): array {
    if ($message['kind'] === 'otp') {
        return ['method' => 'POST', 'path' => 'SendBaleOtp', 'json' => [
            'senderNumber' => (string)$gateway['sender_otp'], 'codes' => [(string)$message['content']], 'recipientNumbers' => [(string)$message['destination']],
        ]];
    }
    return ['method' => 'POST', 'path' => 'SendSocialMedia', 'json' => [
        'senderNumber' => (string)$gateway['sender_text'], 'messageBody' => (string)$message['content'],
        'recipientNumbers' => [(string)$message['destination']], 'socialMediaFileId' => (int)$gateway['text_file_id'],
    ]];
}

/** The provider's id of an accepted message, for its support. */
function balegw_provider_id(mixed $data): ?string {
    $id = lba_field($data, 'MessageId') ?? lba_field($data, 'scheduledMessageId');
    return is_scalar($id) && preg_match('/^-?\d{1,38}$/', (string)$id) === 1 ? (string)$id : null;
}

/** A single-recipient answer that says the recipient is on the provider's black list. */
function balegw_blacklisted(mixed $data): bool {
    return (int)(lba_field($data, 'blackListCount') ?? 0) > 0;
}

/* ---------------------------------------------------------------- files and senders (admin page) */

/** @return array{ok:bool, files:list<array{id:int, title:string, status:int}>, error:?string} */
function balegw_files(array $gateway): array {
    $r = balegw_call($gateway, 'GET', 'GetSocialMediaFiles');
    $files = [];
    foreach ((array)(lba_field($r['data'], 'files') ?? []) as $f) {
        if (is_array($f) && is_numeric(lba_field($f, 'id'))) {
            $files[] = ['id' => (int)lba_field($f, 'id'), 'title' => (string)(lba_field($f, 'title') ?? ''), 'status' => (int)(lba_field($f, 'status') ?? 0)];
        }
    }
    return ['ok' => $r['ok'], 'files' => $files, 'error' => $r['error']];
}

/** The account's messenger senders on Bale (smsCp 21). @return array{ok:bool, numbers:list<string>, error:?string} */
function balegw_senders(array $gateway): array {
    $r = balegw_call($gateway, 'GET', 'GetSocialMediaPrivateNumbers');
    // The guide's table says privateNumbers, its sample answer "privateaNumbers".
    $list = lba_field($r['data'], 'privateNumbers') ?? lba_field($r['data'], 'privateaNumbers') ?? [];
    $numbers = [];
    foreach ((array)$list as $n) {
        if (is_array($n) && (int)(lba_field($n, 'smsCp') ?? 0) === 21) $numbers[] = (string)lba_field($n, 'number');
    }
    return ['ok' => $r['ok'], 'numbers' => array_values(array_unique($numbers)), 'error' => $r['error']];
}

/** @return array{ok:bool, id?:int, error?:string} */
function balegw_file_upload(array $gateway, string $title, array $upload): array {
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => 'بارگذاری فایل ناموفق بود.'];
    $ext = strtolower(pathinfo((string)$upload['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, BALEGW_FILE_EXT, true)) return ['ok' => false, 'error' => 'فرمت مجاز: ' . implode('، ', BALEGW_FILE_EXT) . '.'];
    if ((int)$upload['size'] > BALEGW_FILE_MAX_BYTES) return ['ok' => false, 'error' => 'حجم فایل حداکثر ۱۰ مگابایت است.'];
    $title = mb_substr(trim($title), 0, 100);
    if ($title === '') return ['ok' => false, 'error' => 'عنوان فایل را وارد کنید.'];
    $mime = (string)(mime_content_type((string)$upload['tmp_name']) ?: 'application/octet-stream');
    $r = balegw_call($gateway, 'POST', 'CreateFile', ['form' => ['title' => $title, 'file' => new CURLFile((string)$upload['tmp_name'], $mime, 'file.' . $ext)]], 60000);
    $id = lba_field($r['data'], 'socialMediaFileId');
    if (!$r['ok'] || !is_numeric($id)) return ['ok' => false, 'error' => $r['error'] ?? 'سرویس‌دهنده شناسه‌ی فایل نداد.'];
    return ['ok' => true, 'id' => (int)$id];
}
