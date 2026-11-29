<?php
/**
 * ELLSMS — Telegram alert when a gateway rejects messages (docs/gateway-rejection-alerts.md).
 *
 * Every gateway send ends in dispatch_gateway_result() (app/backend.php): direct sends, schedules,
 * API sends, auto-reply and every bulk item. It calls gateway_rejection_alert_observe() with the
 * gateway's answer; as soon as ONE recipient was reached and turned down (for example HTTP 428
 * «IpNotValid», recorded as BackendPermanentFailure), a critical incident is raised through the
 * shared alert subsystem (app/Alerting/AlertManager.php), which sends it to the admin Telegram chat
 * (and the alert e-mail, when set) right away.
 *
 * One incident per gateway + error code: `gateway_rejected:<gateway_id>:<code>`. While the problem
 * continues, AlertManager repeats it every ALERT_REPEAT_SECONDS_CRITICAL (default 5 min) instead of
 * one Telegram message per rejected recipient — a 30,000-row bulk job hitting a blocked IP must not
 * send 30,000 messages. When the same gateway next accepts a whole send, its open incidents are
 * resolved with a recovery notice, so the next rejection pages again.
 *
 * Never throws: alerting must not break a send. Switched off with GATEWAY_REJECTION_ALERTS=0.
 */

declare(strict_types=1);

const GATEWAY_REJECTION_ALERT_PREFIX = 'gateway_rejected:';
/** Per-process: the same incident is refreshed at most this often (repeats are minutes apart anyway). */
const GATEWAY_REJECTION_ALERT_LOCAL_THROTTLE_SECONDS = 30;
/** Per-process: how long the list of open rejection incidents is trusted before re-reading it. */
const GATEWAY_REJECTION_ALERT_OPEN_CACHE_SECONDS = 60;

function gateway_rejection_alerts_enabled(): bool {
    $raw = trim((string)(setting('GATEWAY_REJECTION_ALERTS', env('GATEWAY_REJECTION_ALERTS', '1')) ?? '1'));
    return $raw !== '0' && strtolower($raw) !== 'false' && strtolower($raw) !== 'off';
}

/** Bounded alert-key part from a provider error code (it becomes a DB key, see docs/observability-cardinality.md). */
function gateway_rejection_alert_code(?string $code): string {
    $code = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string)$code) ?? '';
    $code = substr($code, 0, 40);
    return $code !== '' ? $code : 'rejected';
}

function gateway_rejection_alert_key(int $gatewayId, string $code): string {
    return GATEWAY_REJECTION_ALERT_PREFIX . $gatewayId . ':' . gateway_rejection_alert_code($code);
}

/**
 * Groups the recipients the gateway turned down by gateway and error code. Recipients that never
 * reached the provider (not_sent / not_sent_destinations: connection refused, HTTP 429, an SMPP
 * session dropping) are not rejections and are left out — provider health covers those.
 *
 * @return array{rejected: array<string, array{gateway_id:int, code:string, destinations:list<string>}>, accepted_gateways: list<int>}
 */
function gateway_rejection_alert_groups(array $destinations, array $result, array $meta): array {
    $groups = [];
    $accepted = [];
    if (!empty($result['not_sent'])) {
        return ['rejected' => [], 'accepted_gateways' => []];
    }
    $sent = array_flip(array_map('strval', (array)($result['sent'] ?? [])));
    $notSent = (array)($meta['not_sent_destinations'] ?? $result['not_sent_destinations'] ?? []);
    $gatewayIds = is_array($meta['gateway_ids'] ?? null) ? $meta['gateway_ids'] : [];
    $fallbackGateway = (int)($meta['gateway_id'] ?? $result['gateway_id'] ?? 0);
    $rejectedCodes = is_array($result['rejected'] ?? null) ? $result['rejected'] : [];
    $fallbackCode = (string)($result['provider_error_code'] ?? $result['error_class'] ?? 'rejected');

    $rejectedGateways = [];
    foreach ($destinations as $destination) {
        $destination = (string)$destination;
        $gatewayId = (int)($gatewayIds[$destination] ?? $fallbackGateway);
        if (isset($sent[$destination])) {
            $accepted[$gatewayId] = true;
            continue;
        }
        if (!empty($notSent[$destination])) {
            continue;
        }
        $code = gateway_rejection_alert_code((string)($rejectedCodes[$destination] ?? $fallbackCode));
        $key = gateway_rejection_alert_key($gatewayId, $code);
        $groups[$key] ??= ['gateway_id' => $gatewayId, 'code' => $code, 'destinations' => []];
        $groups[$key]['destinations'][] = $destination;
        $rejectedGateways[$gatewayId] = true;
    }
    // A gateway counts as recovered only when it accepted recipients and rejected none in this send.
    $acceptedGateways = array_values(array_diff(array_keys($accepted), array_keys($rejectedGateways)));
    return ['rejected' => $groups, 'accepted_gateways' => array_map('intval', $acceptedGateways)];
}

/** "name (code)" for the alert text; falls back to the id when the row can't be read. */
function gateway_rejection_alert_gateway_label(int $gatewayId): string {
    static $labels = [];
    if ($gatewayId <= 0) {
        return 'نامشخص';
    }
    if (!isset($labels[$gatewayId])) {
        $labels[$gatewayId] = '#' . $gatewayId;
        try {
            $st = db()->prepare('SELECT name, code FROM ellsms_sms_gateways WHERE id = ?');
            $st->execute([$gatewayId]);
            $row = $st->fetch();
            if ($row) {
                $labels[$gatewayId] = (string)$row['name'] . ' (' . (string)$row['code'] . ', #' . $gatewayId . ')';
            }
        } catch (Throwable $t) {
            // keep the id
        }
    }
    return $labels[$gatewayId];
}

/** @param array{gateway_id:int, code:string, destinations:list<string>} $group */
function gateway_rejection_alert_message(array $user, string $originator, int $total, array $group, array $result): string {
    $count = count($group['destinations']);
    $detail = trim((string)($result['provider_error_detail'] ?? $result['error'] ?? ''));
    $http = (int)($result['http'] ?? 0);
    $lines = [
        'درگاه: ' . gateway_rejection_alert_gateway_label($group['gateway_id']),
        'رد شده در این ارسال: ' . $count . ' از ' . $total . ' پیام',
        'کد خطا: ' . $group['code'],
    ];
    if ($detail !== '') {
        $lines[] = 'شرح خطا: ' . mb_strimwidth($detail, 0, 300, '…');
    }
    if ($http > 0) {
        $lines[] = 'HTTP: ' . $http;
    }
    $userLabel = trim((string)($user['username'] ?? ''));
    $lines[] = 'کاربر: ' . ($userLabel !== '' ? $userLabel . ' ' : '') . '#' . (int)($user['id'] ?? 0);
    if ($originator !== '') {
        $lines[] = 'خط فرستنده: ' . $originator;
    }
    $lines[] = 'زمان: ' . date('Y-m-d H:i:s');
    $lines[] = 'پاسخ کامل سرویس‌دهنده در «گزارش وضعیت‌ها» ← جزئیات پیام است.';
    return implode("\n", $lines);
}

/**
 * Open rejection incident keys, cached per process. With $key and $add, adds (true) or removes
 * (false) that key after this process fired or recovered it.
 *
 * @return array<string, true>
 */
function gateway_rejection_alert_open_keys(?string $key = null, ?bool $add = null, bool $forTesting = false): array {
    static $cache = null;
    static $loadedAt = 0;
    if ($forTesting) {
        $cache = null;
        $loadedAt = 0;
        return [];
    }
    if ($cache === null || time() - $loadedAt >= GATEWAY_REJECTION_ALERT_OPEN_CACHE_SECONDS) {
        $cache = [];
        $loadedAt = time();
        try {
            $st = db()->prepare("SELECT alert_key FROM ellsms_alert_incidents WHERE status IN ('open','acknowledged') AND alert_key LIKE ?");
            $st->execute([GATEWAY_REJECTION_ALERT_PREFIX . '%']);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $k) {
                $cache[(string)$k] = true;
            }
        } catch (Throwable $t) {
            Logger::warning('gateway.rejection_alert_open_keys_failed', ['exception' => $t->getMessage()]);
        }
    }
    if ($key !== null && $add !== null) {
        if ($add) {
            $cache[$key] = true;
        } else {
            unset($cache[$key]);
        }
    }
    return $cache;
}

/** Test helper: forget the per-process throttle and open-key cache. */
function gateway_rejection_alert_reset_for_testing(): void {
    gateway_rejection_alert_open_keys(null, null, true);
    $GLOBALS['__ellsms_gateway_rejection_last_fire'] = [];
}

/**
 * Called by dispatch_gateway_result() with every gateway answer that reached the provider.
 */
function gateway_rejection_alert_observe(array $user, string $originator, array $destinations, array $result, array $meta): void {
    if (!class_exists('AlertManager')) {
        return;
    }
    try {
        if (!gateway_rejection_alerts_enabled()) {
            return;
        }
        $groups = gateway_rejection_alert_groups($destinations, $result, $meta);
        $total = count($destinations);

        foreach ($groups['rejected'] as $key => $group) {
            $last = $GLOBALS['__ellsms_gateway_rejection_last_fire'][$key] ?? 0;
            if ($last > 0 && time() - $last < GATEWAY_REJECTION_ALERT_LOCAL_THROTTLE_SECONDS) {
                continue;
            }
            $GLOBALS['__ellsms_gateway_rejection_last_fire'][$key] = time();
            \AlertManager::fire(
                $key,
                \AlertManager::SEVERITY_CRITICAL,
                'رد پیام توسط درگاه ' . gateway_rejection_alert_gateway_label($group['gateway_id']),
                gateway_rejection_alert_message($user, $originator, $total, $group, $result),
                [
                    'gateway_id'  => $group['gateway_id'],
                    'code'        => $group['code'],
                    'rejected'    => count($group['destinations']),
                    'total'       => $total,
                    'http'        => (int)($result['http'] ?? 0),
                    'user_id'     => (int)($user['id'] ?? 0),
                ]
            );
            Metrics::increment('gateway.rejection_alert', 1, []);
            gateway_rejection_alert_open_keys($key, true);
        }

        if ($groups['accepted_gateways'] === []) {
            return;
        }
        $open = gateway_rejection_alert_open_keys();
        foreach ($groups['accepted_gateways'] as $gatewayId) {
            $prefix = GATEWAY_REJECTION_ALERT_PREFIX . $gatewayId . ':';
            foreach (array_keys($open) as $key) {
                if (!str_starts_with($key, $prefix)) {
                    continue;
                }
                \AlertManager::recover($key, 'درگاه ' . gateway_rejection_alert_gateway_label($gatewayId) . ' دوباره پیام‌ها را پذیرفت.');
                gateway_rejection_alert_open_keys($key, false);
                unset($GLOBALS['__ellsms_gateway_rejection_last_fire'][$key]);
            }
        }
    } catch (Throwable $t) {
        Logger::warning('gateway.rejection_alert_failed', ['exception' => $t->getMessage()]);
    }
}
