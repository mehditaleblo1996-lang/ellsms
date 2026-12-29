<?php
/**
 * ELLSMS public API — request counters of the delivery state routes, buffered on the web server.
 *
 * ellsms_api_traffic and ellsms_api_request_metrics hold one row per key and minute, and one per route.
 * Written by every request, those rows are locked by one request at a time and each write waits for the
 * database's disk: concurrent state requests queued behind each other to be counted. Here a request adds
 * to a small local file, and once API_COUNTERS_FLUSH_SECONDS have passed one of them writes the sums.
 *
 * The totals stay exact; they are only late, until the next state request after the interval. What was not
 * written when a container is replaced is lost — these are statistics, nothing is billed from them.
 */

declare(strict_types=1);

const API_COUNTERS_FLUSH_SECONDS = 5;

function api_counters_path(): string {
    $db = env('BACKEND_DB_HOST', '') . '|' . env('BACKEND_DB_PORT', '') . '|' . env('BACKEND_DB_NAME', '');
    return sys_get_temp_dir() . '/ellsms-api-counters-' . substr(hash('sha256', $db), 0, 16) . '.json';
}

/** @param array<string, array<string, int>> $add kind → label → amount */
function api_counters_add(array $add, ?int $now = null): void {
    $now ??= time();
    try {
        $due = api_counters_swap($add, $now);
        if ($due === null) return;
        try {
            api_counters_write($due);
        } catch (Throwable $t) {
            Logger::error('api.counters_flush_failed', ['exception' => $t]);
            api_counters_swap($due, $now); // keep them for the next flush
        }
    } catch (Throwable $t) {
        Logger::error('api.counters_buffer_failed', ['exception' => $t]); // never why a response fails
    }
}

/**
 * Adds to the file under its lock. Returns everything collected, and empties the file, when a flush is due.
 *
 * @return array<string, array<string, int>>|null
 */
function api_counters_swap(array $add, int $now): ?array {
    $file = @fopen(api_counters_path(), 'c+');
    if ($file === false || !flock($file, LOCK_EX)) {
        return $add; // no buffer: write this request's own counts
    }
    try {
        $state = json_decode((string)stream_get_contents($file), true);
        $since = is_int($state['since'] ?? null) ? $state['since'] : $now;
        $counts = is_array($state['counts'] ?? null) ? $state['counts'] : [];
        foreach ($add as $kind => $labels) {
            foreach ($labels as $label => $n) $counts[$kind][$label] = ($counts[$kind][$label] ?? 0) + $n;
        }
        $due = $now - $since >= API_COUNTERS_FLUSH_SECONDS;
        ftruncate($file, 0);
        rewind($file);
        fwrite($file, (string)json_encode($due ? ['since' => $now, 'counts' => []] : ['since' => $since, 'counts' => $counts]));
        fflush($file);
        return $due ? $counts : null;
    } finally {
        flock($file, LOCK_UN);
        fclose($file);
    }
}

/** One transaction, so a failure writes nothing and the counts can be kept for later. */
function api_counters_write(array $counts): void {
    $db = db();
    $db->beginTransaction();
    try {
        // Sorted: two web servers flushing at once lock the rows in the same order.
        foreach (['traffic', 'requests'] as $kind) {
            $counts[$kind] ??= [];
            ksort($counts[$kind]);
        }
        foreach ($counts['traffic'] as $label => $n) {
            [$minuteAt, $keyId, $userId, $organizationId] = explode('|', (string)$label);
            $db->prepare('INSERT INTO ellsms_api_traffic (minute_at, api_key_id, user_id, organization_id, requests) VALUES (?, ?, ?, ?, ?)
                          ON DUPLICATE KEY UPDATE requests = requests + VALUES(requests)')
               ->execute([$minuteAt, $keyId, $userId, $organizationId, $n]);
        }
        foreach ($counts['requests'] as $label => $n) {
            [$route, $method, $bucket] = explode('|', (string)$label);
            $db->prepare('INSERT INTO ellsms_api_request_metrics (route, method, status_bucket, request_count, total_duration_ms) VALUES (?, ?, ?, ?, ?)
                          ON DUPLICATE KEY UPDATE request_count = request_count + VALUES(request_count), total_duration_ms = total_duration_ms + VALUES(total_duration_ms)')
               ->execute([$route, $method, $bucket, $n, $counts['duration_ms'][$label] ?? 0]);
        }
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
}
