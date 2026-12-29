<?php
/**
 * ELLSMS public API — rate limiting (Phase 12, STEP 14).
 *
 * Two modes, API_RATE_LIMIT_MODE (docs/api-traffic-and-pressure.md):
 *   - alert (default): an authenticated request is counted, never refused for its rate. Load on the
 *     servers is watched and reported by the health-watchdog instead. What still applies is a limit
 *     an admin put on the organization's own plan, and the per-IP ceiling for requests WITHOUT a
 *     valid key.
 *   - enforce: the fixed per-key / per-organization / per-IP limits described below.
 *
 * The enforce mode is built entirely on app/rate_limit.php's existing DB-backed sliding-window counter — no Redis, no
 * new limiter mechanism, per this phase's own explicit instruction. Three independent dimensions,
 * same "combine multiple, never rely on just one" philosophy rate_limit.php's own docblock already
 * establishes for login/2FA:
 *   - per API key   (sustained + a short burst window)
 *   - per organization (a higher ceiling, catches one org spraying requests across many keys)
 *   - per source IP (only ever the trusted-proxy-aware client_ip() — forging X-Forwarded-For from
 *     an untrusted peer cannot move which bucket a request lands in, see app/bootstrap.php)
 *
 * Checked in api_key_id-gated order (see api_rate_limit_check()) so an UNAUTHENTICATED request
 * (bad/missing/revoked key) never touches the per-key or per-organization buckets at all — it can
 * only ever be limited by IP. This is deliberate: it's what makes "a revoked key doesn't consume the
 * active key's quota" true by construction, not by a special case.
 */

declare(strict_types=1);

function api_rate_limit_enforced(): bool {
    return strtolower(trim((string)env('API_RATE_LIMIT_MODE', 'alert'))) === 'enforce';
}

/**
 * Counts one request of this key (or, for /sms/url_send.html, of $userId with key 0) in the minute and returns the count, this one included.
 * One statement: LAST_INSERT_ID(expr) hands back the value the UPDATE wrote, so concurrent requests
 * each see their own number. A fresh row has no such value (0), hence the 1.
 */
function api_traffic_record(int $apiKeyId, int $organizationId, string $minuteAt, int $userId = 0): int {
    db()->prepare('INSERT INTO ellsms_api_traffic (minute_at, api_key_id, user_id, organization_id, requests) VALUES (?, ?, ?, ?, 1)
                   ON DUPLICATE KEY UPDATE requests = LAST_INSERT_ID(requests + 1)')
        ->execute([$minuteAt, $apiKeyId, $userId, $organizationId]);
    return max(1, (int)db()->lastInsertId());
}

/**
 * The alert mode: count, and refuse only above a limit set on the organization's plan (the same
 * limits as in enforce mode: per key, and five times that for all the organization's keys together).
 * Fails open like rate_limit_hit(): a counting error (e.g. migration 2026_12_27_api_traffic.sql not
 * applied yet) must not stop customers' sends.
 */
function api_rate_limit_alert_mode(array $principal, bool $buffered = false): array {
    $organizationId = (int)$principal['organization_id'];
    $now = time();
    $minuteAt = date('Y-m-d H:i:00', $now);
    try {
        $planLimit = organization_limit($organizationId, Limits::API_REQUESTS_PER_MINUTE);
        // Nothing depends on the exact count without a plan limit, so a state request only adds to the buffer.
        if ($buffered && $planLimit === null) {
            api_counters_add(['traffic' => [$minuteAt . '|' . (int)$principal['api_key_id'] . '|0|' . $organizationId => 1]]);
            return ['ok' => true];
        }
        $keyCount = api_traffic_record((int)$principal['api_key_id'], $organizationId, $minuteAt);
        if ($planLimit === null) {
            return ['ok' => true];
        }
        $planLimit = max(1, $planLimit);
        $limited = $keyCount > $planLimit;
        if (!$limited) {
            $st = db()->prepare('SELECT SUM(requests) FROM ellsms_api_traffic WHERE minute_at = ? AND organization_id = ?');
            $st->execute([$minuteAt, $organizationId]);
            $limited = (int)$st->fetchColumn() > $planLimit * 5;
        }
        return $limited ? ['ok' => false, 'retry_after' => 60 - $now % 60] : ['ok' => true];
    } catch (Throwable $e) {
        Logger::error('api.traffic_count_failed', ['api_key_id' => $principal['api_key_id'], 'exception' => $e]);
        return ['ok' => true];
    }
}

function api_rate_limit_per_minute(): int {
    return rate_limit_config('API_RATE_LIMIT_PER_MINUTE', 60);
}

function api_rate_limit_burst(): int {
    return rate_limit_config('API_RATE_LIMIT_BURST', 15);
}

/**
 * Phase 13 (STEP 23): the EFFECTIVE per-key rate is the smaller of the system-wide configured
 * ceiling and the organization's plan limit — a plan can only ever LOWER the global safety cap,
 * never raise it above what the operator configured (STEP 23's explicit "do not remove global
 * safety caps"). A plan that doesn't constrain API rate at all simply inherits the system value.
 */
function api_effective_rate_limit(?array $principal): int {
    $systemLimit = api_rate_limit_per_minute();
    if ($principal === null) {
        return $systemLimit;
    }
    return entitlement_effective_cap((int)$principal['organization_id'], Limits::API_REQUESTS_PER_MINUTE, $systemLimit);
}

/**
 * Returns ['ok'=>true] or ['ok'=>false,'retry_after'=>int]. $principal is null for a request that
 * hasn't authenticated yet (or failed to) — such a request is only ever IP-limited.
 * $buffered: count through app/Api/CounterBuffer.php where no limit depends on the count.
 */
function api_rate_limit_check(?array $principal, bool $buffered = false): array {
    if ($principal !== null && !api_rate_limit_enforced()) {
        return api_rate_limit_alert_mode($principal, $buffered);
    }

    $ipBucket = rate_limit_bucket('api', 'ip', client_ip());
    // The IP ceiling is deliberately generous (many legitimate keys can share one egress IP behind
    // NAT/a corporate proxy) — its job is catching a single source hammering the endpoint, not
    // enforcing the real per-key budget, which happens below once a key is known.
    if (!rate_limit_hit($ipBucket, api_rate_limit_per_minute() * 10, 60)) {
        return ['ok' => false, 'retry_after' => 60];
    }

    if ($principal === null) {
        return ['ok' => true];
    }

    // Plan-aware from here down. Resolved once so a plan change takes effect on the very next
    // request (STEP 23: "test plan changes taking effect promptly") — there is no cached rate.
    $effectiveRate = api_effective_rate_limit($principal);

    $burstBucket = rate_limit_bucket('api', 'key_burst', (string)$principal['api_key_id']);
    // The burst window is also bounded by the plan — a plan whose whole minute is smaller than the
    // configured burst allowance must not let a client spend it all in one 10-second window.
    if (!rate_limit_hit($burstBucket, min(api_rate_limit_burst(), $effectiveRate), 10)) {
        return ['ok' => false, 'retry_after' => 10];
    }

    $keyBucket = rate_limit_bucket('api', 'key', (string)$principal['api_key_id']);
    if (!rate_limit_hit($keyBucket, $effectiveRate, 60)) {
        return ['ok' => false, 'retry_after' => 60];
    }

    $orgBucket = rate_limit_bucket('api', 'org', (string)$principal['organization_id']);
    if (!rate_limit_hit($orgBucket, $effectiveRate * 5, 60)) {
        return ['ok' => false, 'retry_after' => 60];
    }

    return ['ok' => true];
}
