<?php
/** Optional monitor bridge; never authenticates a caller or changes API availability. */
declare(strict_types=1);

function api_monitor_secret(string $name): ?string {
    if (!in_array($name, ['reader-token', 'bridge-token'], true)) return null;
    $value = @file_get_contents('/run/ellsms-api-monitor/' . $name);
    $value = is_string($value) ? trim($value) : '';
    return preg_match('/^[a-f0-9]{64}$/D', $value) ? $value : null;
}

function api_monitor_principal_value(array $principal, array $server, string $token): ?string {
    $marker = $server['HTTP_X_ELLSMS_MONITOR_BRIDGE'] ?? '';
    $rid = $server['HTTP_X_ELLSMS_MONITOR_REQUEST_ID'] ?? '';
    if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !is_string($marker) || !hash_equals($token, $marker)
        || !is_string($rid) || !preg_match('/^[a-f0-9]{32}$/D', $rid)) return null;
    $org = $principal['organization_id'] ?? 0;
    $key = $principal['api_key_id'] ?? 0;
    $creator = $principal['created_by_user_id'] ?? 0;
    if (!is_int($org) || !is_int($key) || !is_int($creator) || $org <= 0 || $key <= 0 || $creator < 0) return null;
    $value = "$rid:$org:$key:$creator";
    return $value . ':' . hash_hmac('sha256', $value, $token);
}

function api_monitor_emit_principal(array $principal): void {
    if (getenv('API_MONITOR_ENABLED') !== '1' || headers_sent()) return;
    $token = api_monitor_secret('bridge-token');
    if ($token === null) return;
    $value = api_monitor_principal_value($principal, $_SERVER, $token);
    if ($value !== null) header('X-ELLSMS-Monitor-Principal: ' . $value, true);
}

/**
 * Opaque AES-256-GCM assertion, bound to the edge request ID as AAD.
 * It carries no readable actor information even if an operator forgets to
 * hide the response header. The trusted marker is still mandatory. Call only
 * after the existing auth and panel access checks; never pass claimed identity.
 */
function api_monitor_user_value(int $userId, string $kind, int $organizationId, array $server, string $token, ?int $issuedAt = null): ?string {
    $marker = $server['HTTP_X_ELLSMS_MONITOR_BRIDGE'] ?? '';
    $rid = $server['HTTP_X_ELLSMS_MONITOR_REQUEST_ID'] ?? '';
    if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !is_string($marker) || !hash_equals($token, $marker)
        || !is_string($rid) || !preg_match('/^[a-f0-9]{32}$/D', $rid)) return null;
    if ($userId <= 0 || $organizationId < 0 || !in_array($kind, ['legacy', 'mobile'], true)
        || ($kind === 'legacy' && $organizationId !== 0) || !function_exists('openssl_encrypt')) return null;
    try {
        $key = hash_hmac('sha256', 'ellsms-monitor-identity-v2', $token, true);
        $nonce = random_bytes(12);
        $plain = json_encode(['u'=>$userId,'k'=>$kind,'o'=>$organizationId,'iat'=>$issuedAt ?? time()], JSON_THROW_ON_ERROR);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'ellsms.monitor.user.v2:' . $rid, 16);
        if (!is_string($cipher) || strlen($tag) !== 16) return null;
        return 'v2:' . $rid . ':' . bin2hex($nonce) . ':' . bin2hex($cipher) . ':' . bin2hex($tag);
    } catch (Throwable $e) {
        return null; // Optional observability must never break an API request.
    }
}

function api_monitor_emit_user(int $userId, string $kind, int $organizationId = 0): void {
    if (getenv('API_MONITOR_ENABLED') !== '1' || headers_sent()) return;
    $token = api_monitor_secret('bridge-token');
    if ($token === null) return;
    $value = api_monitor_user_value($userId, $kind, $organizationId, $_SERVER, $token);
    if ($value !== null) header('X-ELLSMS-Monitor-Principal: ' . $value, true);
}

function api_monitor_fetch(array $filters): array {
    return api_monitor_reader_post('/snapshot', $filters);
}

/**
 * Customers whose message API calls were slow at nginx (docs/customer-latency-alerts.md).
 *
 * @param array{read_ms: int, send_ms: int, percent: int, min_slow: int, window: int} $limits
 */
function api_monitor_slow_customers(array $limits): array {
    if (isset($GLOBALS['__api_monitor_slow'])) return ($GLOBALS['__api_monitor_slow'])($limits);
    return api_monitor_reader_post('/slow-customers', $limits);
}

function api_monitor_reader_post(string $path, array $body): array {
    if (getenv('API_MONITOR_ENABLED') !== '1') return ['state' => 'disabled'];
    $token = api_monitor_secret('reader-token');
    if ($token === null) return ['state' => 'unconfigured'];
    $json = json_encode((object)$body, JSON_THROW_ON_ERROR);
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\nX-ELLSMS-Monitor-Reader: $token\r\n",
        'content' => $json, 'timeout' => 16, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0,
    ]]);
    $result = @file_get_contents('http://api-monitor-reader:8099' . $path, false, $context, 0, 4*1024*1024+1);
    if (!is_string($result) || strlen($result) > 4*1024*1024) return ['state' => 'unavailable'];
    $response = json_decode($result, true);
    // A reader container older than the code does not know the path.
    if (($response['error'] ?? null) === 'not_found') return ['state' => 'outdated'];
    return is_array($response) ? $response : ['state' => 'unavailable'];
}
