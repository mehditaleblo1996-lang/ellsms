<?php
/**
 * ELLSMS — stores the bind password of an SMPP gateway in the encrypted vault, the same way
 * «تنظیمات SMPP» → رمز in the panel does (docs/smpp-gateway.md). For gateways created by a migration,
 * which cannot encrypt a secret from SQL.
 *
 * The password is read from STDIN (never an argument, so it does not land in the shell history or the
 * process list) and never printed or logged.
 *
 * Usage:
 *   php cron/smpp-set-password.php <gateway_code>            # then type the password and press Enter
 *   printf '%s' "$PASS" | php cron/smpp-set-password.php <gateway_code>
 *   docker compose exec -T app php cron/smpp-set-password.php smpp_armaghan_mtn
 *
 * Exits 0 when stored, 1 on any error. Bumps the gateway's config_version so the bridge rebinds with it.
 */

require_once __DIR__ . '/../app/backend.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$code = (string)($argv[1] ?? '');
if (preg_match('/^[a-z0-9_]{2,40}$/', $code) !== 1) {
    fwrite(STDERR, "Usage: php cron/smpp-set-password.php <gateway_code>   (password on stdin)\n");
    exit(1);
}

$st = db()->prepare("SELECT id, protocol, status FROM ellsms_sms_gateways WHERE code = ?");
$st->execute([$code]);
$gateway = $st->fetch();
if (!$gateway) {
    fwrite(STDERR, "No gateway with code {$code}. Apply the migrations first (make db-migrations-apply).\n");
    exit(1);
}
if (($gateway['protocol'] ?? 'http') !== 'smpp') {
    fwrite(STDERR, "Gateway {$code} is not an SMPP gateway.\n");
    exit(1);
}

if (function_exists('posix_isatty') && posix_isatty(STDIN)) {
    fwrite(STDERR, "SMPP password for {$code}: ");
}
$password = rtrim((string)fgets(STDIN), "\r\n");
if ($password === '') {
    fwrite(STDERR, "Empty password: nothing changed.\n");
    exit(1);
}
if (strlen($password) > 8) {
    fwrite(STDERR, "An SMPP password is at most 8 characters (protocol limit): nothing changed.\n");
    exit(1);
}

try {
    gateway_secret_put((int)$gateway['id'], 'smpp_password', $password);
} catch (GatewaySecretException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
gateway_bump_version((int)$gateway['id'], 'smpp.password', null, '{"password_changed":true,"source":"cli"}');
smpp_bridge_request('POST', '/v1/reload', [], 5000); // best effort; the bridge re-reads every few seconds anyway

fwrite(STDOUT, "Stored the SMPP password of {$code} (gateway #{$gateway['id']}" . ($gateway['status'] !== 'active' ? ', archived' : '') . ").\n");
exit(0);
