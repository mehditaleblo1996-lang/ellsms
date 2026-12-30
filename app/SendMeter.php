<?php
/**
 * ELLSMS — live send counter («سرعت ارسال لحظه‌ای», docs/send-meter.md).
 *
 * Counts every answered gateway request in small files instead of the database: no query, no table and no
 * extra row, neither when a message is sent nor when an admin watches the page. The files are in
 * storage/send-meter, which every container already shares through the bind mount.
 *
 * One file per day and gateway (g<id>) and one per day and source (s-<source>):
 *   header        two 64-bit totals of the day: accepted, refused
 *   86,400 slots  one per second of the day, two 32-bit counts each
 * A count is one short locked read-add-write of 16 + 8 bytes at a known offset, so a file is at most
 * 700 KB however many messages pass, and reading a window costs the same with ten messages or ten million.
 *
 * app/StateMeter.php counts the API's delivery state requests in the same way (api* files).
 *
 * Best effort: a counting problem is swallowed and never delays or fails a send. The reports stay the
 * source of truth.
 */
declare(strict_types=1);

const SEND_METER_POLL_SECONDS = 2;
const SEND_METER_HEADER_BYTES = 16;
const SEND_METER_SLOT_BYTES = 8;
/** «سرعت لحظه‌ای» is the average of this many finished seconds: one batch answers for hundreds at once. */
const SEND_METER_RATE_SECONDS = 10;
/** How long gateway names are kept in a file before they are read from the database again. */
const SEND_METER_NAMES_TTL = 300;
/** Pseudo gateway id of the legacy backend API. */
const SEND_METER_LEGACY_GATEWAY = 0;

function send_meter_dir(): string {
    return $GLOBALS['__send_meter_dir']
        ?? (app_env() === 'testing' ? sys_get_temp_dir() . '/ellsms-send-meter-test' : APP_ROOT . '/storage/send-meter');
}

/** Runs $fn with its gateway requests counted under $source: 'bulk' or a SEND_CHANNELS key. */
function send_meter_from(string $source, callable $fn): mixed {
    $previous = $GLOBALS['__send_meter_source'] ?? null;
    $GLOBALS['__send_meter_source'] = $source;
    try {
        return $fn();
    } finally {
        $GLOBALS['__send_meter_source'] = $previous;
    }
}

function send_meter_source_label(string $source): string {
    return $source === 'bulk' ? 'ارسال انبوه و کمپین‌ها' : (SEND_CHANNELS[$source] ?? $source);
}

/** One answered (or failed) gateway request: how many of its recipients the gateway took, and how many not. */
function send_meter_record(int $gatewayId, int $accepted, int $refused, ?int $now = null): void {
    $accepted = max(0, $accepted);
    $refused = max(0, $refused);
    if ($accepted + $refused === 0) return;
    try {
        $now ??= time();
        $source = (string)preg_replace('/[^a-z0-9_]/', '', $GLOBALS['__send_meter_source'] ?? send_channel());
        send_meter_add('g' . $gatewayId, $accepted, $refused, $now);
        send_meter_add('s-' . $source, $accepted, $refused, $now);
    } catch (Throwable) {
        // Never let a counter disturb a send.
    }
}

function send_meter_add(string $key, int $accepted, int $refused, int $now): bool {
    $dir = send_meter_dir();
    $path = $dir . '/' . date('Ymd', $now) . '.' . $key . '.bin';
    if (!is_file($path)) {
        if (!is_dir($dir) && @mkdir($dir, 0777, true)) @chmod($dir, 0777);
        send_meter_prune($now);
        // The workers run as root and Apache as www-data; both count into the same files.
        if (@touch($path)) @chmod($path, 0666);
    }
    $file = @fopen($path, 'c+b');
    if ($file === false) return false;
    try {
        // The lock is held for microseconds. If it is not free within 10 ms, the count is dropped, not the send delayed.
        for ($try = 0; !flock($file, LOCK_EX | LOCK_NB); $try++) {
            if ($try >= 20) return false;
            usleep(500);
        }
        foreach ([[0, SEND_METER_HEADER_BYTES, 'P'], [send_meter_offset($now), SEND_METER_SLOT_BYTES, 'V']] as [$offset, $bytes, $format]) {
            fseek($file, $offset);
            $raw = str_pad((string)fread($file, $bytes), $bytes, "\0");
            $old = unpack($format . '2', $raw);
            fseek($file, $offset);
            fwrite($file, pack($format . '2', $old[1] + $accepted, $old[2] + $refused));
        }
        fflush($file);
        return true;
    } finally {
        fclose($file); // releases the lock
    }
}

function send_meter_offset(int $at): int {
    $second = (int)date('G', $at) * 3600 + (int)date('i', $at) * 60 + (int)date('s', $at);
    return SEND_METER_HEADER_BYTES + $second * SEND_METER_SLOT_BYTES;
}

/** Keeps today's and yesterday's files. Runs when a day's file is first created. */
function send_meter_prune(int $now): void {
    $oldest = date('Ymd', $now - 86400);
    foreach (glob(send_meter_dir() . '/*.bin') ?: [] as $path) {
        if (strcmp(substr(basename($path), 0, 8), $oldest) < 0) @unlink($path);
    }
}

/** The per-second counts of $from..$to (inclusive, one day). @return array<int,int> two numbers per second, flat; [] when none */
function send_meter_slots(string $path, int $from, int $to): array {
    $length = send_meter_offset($to) - send_meter_offset($from) + SEND_METER_SLOT_BYTES;
    $raw = @file_get_contents($path, false, null, send_meter_offset($from), $length);
    if ($raw === false || strlen($raw) < SEND_METER_SLOT_BYTES) return [];
    return array_values(unpack('V*', $raw));
}

/** 'buckets': the last hour's accepted count per ten seconds of the clock, keyed by unix time / 10; empty ones are absent. */
function send_meter_empty_row(): array {
    return ['rate' => 0.0, 'minute' => 0, 'minute_refused' => 0, 'hour' => 0, 'hour_refused' => 0, 'today' => 0, 'today_refused' => 0, 'last_at' => null, 'buckets' => []];
}

/**
 * Speed and totals of every counter whose key matches $keys, from the files only. Windows end at the last
 * finished second.
 *
 * @return array<string,array> counter key => row
 */
function send_meter_rows(int $now, string $keys): array {
    $end = $now - 1;
    $start = $end - 3599;
    $today = date('Ymd', $now);
    $midnight = strtotime(date('Y-m-d 00:00:00', $now));
    // Just after midnight the last hour spans two days' files.
    $days = [];
    if ($start < $midnight) $days[date('Ymd', $start)] = [$start, min($end, $midnight - 1)];
    if ($end >= $midnight) $days[$today] = [max($start, $midnight), $end];
    $days += [$today => null];

    $rows = [];
    foreach ($days as $day => $window) {
        foreach (glob(send_meter_dir() . '/' . $day . '.*.bin') ?: [] as $path) {
            $key = explode('.', basename($path))[1];
            if (!preg_match($keys, $key)) continue;
            $row = $rows[$key] ?? send_meter_empty_row();
            if ((string)$day === $today) {
                $head = @file_get_contents($path, false, null, 0, SEND_METER_HEADER_BYTES);
                if ($head !== false && strlen($head) === SEND_METER_HEADER_BYTES) {
                    ['a' => $row['today'], 'r' => $row['today_refused']] = unpack('Pa/Pr', $head);
                }
            }
            $slots = $window !== null ? send_meter_slots($path, $window[0], $window[1]) : [];
            for ($i = 0, $n = count($slots) - 1; $i < $n; $i += 2) {
                $accepted = $slots[$i];
                $refused = $slots[$i + 1];
                if ($accepted + $refused === 0) continue;
                $at = $window[0] + intdiv($i, 2);
                $row['hour'] += $accepted;
                $row['hour_refused'] += $refused;
                if ($at > $end - 60) {
                    $row['minute'] += $accepted;
                    $row['minute_refused'] += $refused;
                }
                if ($at > $end - SEND_METER_RATE_SECONDS) $row['rate'] += $accepted / SEND_METER_RATE_SECONDS;
                $row['last_at'] = max($row['last_at'] ?? 0, $at);
                $bucket = intdiv($at, SEND_METER_RATE_SECONDS);
                $row['buckets'][$bucket] = ($row['buckets'][$bucket] ?? 0) + $accepted;
            }
            $rows[$key] = $row;
        }
    }
    return $rows;
}

/** @param array<int|string,array> $rows */
function send_meter_total(array $rows): array {
    $total = send_meter_empty_row();
    foreach ($rows as $row) {
        $last = max($total['last_at'] ?? 0, $row['last_at'] ?? 0);
        foreach ($row['buckets'] as $bucket => $count) $total['buckets'][$bucket] = ($total['buckets'][$bucket] ?? 0) + $count;
        unset($row['buckets']);
        foreach ($row as $field => $value) $total[$field] += $value;
        $total['last_at'] = $last > 0 ? $last : null;
    }
    return $total;
}

/** uasort() callback: the busiest counter first. */
function send_meter_busiest(array $a, array $b): int {
    return [$b['rate'], $b['hour'], $b['today']] <=> [$a['rate'], $a['hour'], $a['today']];
}

/**
 * The sends: in total, per gateway and per kind of send.
 *
 * @return array{at:int,total:array,gateways:array<int,array>,sources:array<string,array>}
 */
function send_meter_snapshot(?int $now = null): array {
    $now ??= time();
    $gateways = $sources = [];
    foreach (send_meter_rows($now, '/^(g\d+$|s-)/') as $key => $row) {
        if (str_starts_with($key, 's-')) $sources[substr($key, 2)] = $row;
        else $gateways[(int)substr($key, 1)] = $row;
    }
    uasort($gateways, 'send_meter_busiest');
    uasort($sources, 'send_meter_busiest');
    return ['at' => $now, 'total' => send_meter_total($gateways), 'gateways' => $gateways, 'sources' => $sources];
}

/** Gateway id => name. @return array<int,string> */
function send_meter_gateway_names(): array {
    return send_meter_names('gateways', 'SELECT id, name FROM ellsms_sms_gateways');
}

/** Organization id => name. @return array<int,string> */
function send_meter_organization_names(): array {
    return send_meter_names('organizations', 'SELECT id, name FROM ellsms_organizations');
}

/** An id => name list, read from the database at most once per SEND_METER_NAMES_TTL per web container. */
function send_meter_names(string $list, string $sql): array {
    $path = sys_get_temp_dir() . '/ellsms-send-meter-' . $list . '-' . substr(hash('sha256', APP_ROOT . '|' . (string)env('BACKEND_DB_NAME', '')), 0, 12) . '.json';
    $cached = json_decode((string)@file_get_contents($path), true);
    if (is_array($cached) && (int)@filemtime($path) > time() - SEND_METER_NAMES_TTL) return $cached;
    try {
        $names = db()->query($sql)->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) {
        Logger::warning('send_meter.names_failed', ['list' => $list, 'exception' => $e]);
        $names = is_array($cached) ? $cached : [];
    }
    $tmp = $path . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($names, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT)) !== false) @rename($tmp, $path);
    return $names;
}
