<?php
/**
 * ELLSMS — live counter of the delivery state requests («استعلام وضعیت لحظه‌ای», docs/send-meter.md):
 * how often customers ask GET|POST /api/v1/…/{id}/state right now, how fast they are answered, and who asks most.
 *
 * Uses the counter files of app/SendMeter.php, so neither a request nor the page costs a query:
 *   api-<messages|otp|bulk>   answered (2xx) | errors (anything else)
 *   apiorg-<organization id>  the same per customer
 *   apims                     total milliseconds | requests, for the average answer time
 */
declare(strict_types=1);

const STATE_METER_ROUTES = [
    'api_handle_messages_state'   => ['messages', 'پیام (messages)'],
    'api_handle_shared_otp_state' => ['otp', 'کد یک‌بارمصرف (otp)'],
    'api_handle_bulk_jobs_state'  => ['bulk', 'کار انبوه (bulk-jobs)'],
];
/** Customers listed on the page. */
const STATE_METER_TOP = 10;

/** One finished state request. $organizationId is null when the key was not recognised. */
function state_meter_record(string $handler, ?int $organizationId, int $status, float $durationMs, ?int $now = null): void {
    if (!isset(STATE_METER_ROUTES[$handler])) return;
    try {
        $now ??= time();
        $ok = $status >= 200 && $status < 300 ? 1 : 0;
        send_meter_add('api-' . STATE_METER_ROUTES[$handler][0], $ok, 1 - $ok, $now);
        send_meter_add('apims', max(0, (int)round($durationMs)), 1, $now);
        if ($organizationId !== null) send_meter_add('apiorg-' . $organizationId, $ok, 1 - $ok, $now);
    } catch (Throwable) {
        // Never let a counter disturb an answer.
    }
}

/** @return array{total:array,avg_ms:?float,routes:array<string,array>,organizations:array<int,array>} */
function state_meter_snapshot(?int $now = null): array {
    $now ??= time();
    $rows = send_meter_rows($now, '/^api(ms$|-|org-)/');
    $time = $rows['apims'] ?? send_meter_empty_row();
    $routes = $organizations = [];
    foreach ($rows as $key => $row) {
        if (str_starts_with($key, 'api-')) $routes[substr($key, 4)] = $row;
        elseif (str_starts_with($key, 'apiorg-')) $organizations[(int)substr($key, 7)] = $row;
    }
    uasort($routes, 'send_meter_busiest');
    uasort($organizations, 'send_meter_busiest');
    return [
        'total'         => send_meter_total($routes),
        'avg_ms'        => $time['minute_refused'] > 0 ? $time['minute'] / $time['minute_refused'] : null,
        'routes'        => $routes,
        'organizations' => array_slice($organizations, 0, STATE_METER_TOP, true),
    ];
}

function state_meter_route_label(string $route): string {
    return array_column(STATE_METER_ROUTES, 1, 0)[$route] ?? $route;
}
