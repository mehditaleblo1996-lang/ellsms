<?php
/**
 * `php -S` router for tests/Integration/MobileApiHttpTest.php: the two rewrites the mobile app needs
 * from docker/apache-clean-urls.conf (/api/mobile/v1/* and /mobile/sso). Everything else is served
 * as the built-in server would.
 */
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$public = dirname(__DIR__, 2) . '/public';
if (preg_match('#^/api/mobile/v1(/.*)?$#', $path)) {
    chdir($public . '/api');
    require $public . '/api/mobile.php';
    return true;
}
if (preg_match('#^/mobile/pay/?$#', $path)) {
    chdir($public);
    require $public . '/mobile-pay.php';
    return true;
}
if (preg_match('#^/mobile/sso/?$#', $path)) {
    chdir($public);
    require $public . '/mobile-sso.php';
    return true;
}
return false;
