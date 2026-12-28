<?php
/**
 * ELLSMS — announces new panel sign-ins in the admin Telegram chat (app/LoginAlerts.php,
 * docs/login-alerts.md). Run by the scheduler job `login-alerts` every minute.
 *
 * Telegram being out of reach is not a failed job: the same sign-ins are sent at the next run.
 */
require_once __DIR__ . '/../app/backend.php';
require_once __DIR__ . '/../app/LoginAlerts.php';

$result = login_alerts_run();
printf("announced %d sign-ins%s\n", $result['sent'], $result['ok'] ? '' : ' (Telegram: ' . $result['error'] . '; will retry)');
