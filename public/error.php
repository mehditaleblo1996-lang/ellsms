<?php
/**
 * ELLSMS — the page behind Apache's ErrorDocument directives (docker/apache-clean-urls.conf): unknown
 * addresses (404), denied files (403) and the rest. Errors raised by the app's own pages never come
 * here; they call error_page() directly. See docs/error-pages.md.
 *
 * Loads no bootstrap (and app/Support/AuditPrepend.php skips it): an address scanner's thousands of
 * 404s must cost neither a database query, nor a session file, nor an audit record.
 */
require_once __DIR__ . '/../app/Support/ErrorPage.php';

// Set by Apache on the internal redirect. Opened directly, this address is itself "not found".
$status = (int)($_SERVER['REDIRECT_STATUS'] ?? 0);
if ($status < 400 || $status > 599) {
    $status = 404;
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'self'; frame-ancestors 'self'");

if (str_starts_with((string)($_SERVER['REQUEST_URI'] ?? ''), '/api/')) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'error' => ['code' => $status === 404 ? 'not_found' : 'http_' . $status, 'message' => ErrorPage::defaultMessage($status)],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

error_page($status);
