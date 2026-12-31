<?php
/**
 * ELLSMS — error-500 summaries on Telegram (docs/server-error-alerts.md).
 *
 * Every web or API request that ends in a 500 leaves one line in storage/server-errors/spool.jsonl.
 * Nothing is sent from the request itself: the health watchdog reads the file every pass, groups the
 * errors by the place in the code they came from, and sends ONE message, however many there were.
 *
 * A file rather than a table, because the most common cause of many 500s is the database being down.
 */

declare(strict_types=1);

const SERVER_ERRORS_SPOOL_MAX_BYTES = 2_000_000;
const SERVER_ERRORS_GROUPS_MAX = 50;
const SERVER_ERRORS_SHOWN = 5;
/** Longest wait between two summaries while the same known errors go on. */
const SERVER_ERRORS_MAX_GAP = 3600;

final class ServerErrors
{
    private static string $what = '';
    private static string $at = '';
    private static bool $uncaught = false;

    /** Called by Logger for every error / critical entry: the last one explains the 500. $context is already redacted. */
    public static function note(string $event, array $context): void
    {
        $e = is_array($context['exception'] ?? null) ? $context['exception'] : [];
        $message = $e['message'] ?? $context['message'] ?? $context['error'] ?? '';
        $file = (string)($e['file'] ?? $context['file'] ?? '');
        $line = $e['line'] ?? $context['line'] ?? null;
        self::$what = trim((string)($e['exception'] ?? $event) . ': ' . (is_scalar($message) ? (string)$message : ''), ': ');
        self::$at = $file === '' ? '' : str_replace(dirname(__DIR__) . '/', '', $file) . ($line !== null ? ':' . $line : '');
        self::$uncaught = self::$uncaught || in_array($event, ['app.uncaught_exception', 'app.fatal_error'], true);
    }

    /** Web requests only. After ErrorHandler::register(), whose shutdown handler logs a fatal error first. */
    public static function register(): void
    {
        register_shutdown_function(static function (): void {
            // An exception after the page has started leaves a 200 behind, but it is a broken page all the same.
            if (http_response_code() === 500 || self::$uncaught) {
                self::record((string)($_SERVER['REQUEST_METHOD'] ?? ''), (string)($_SERVER['REQUEST_URI'] ?? ''), Logger::currentRequestId());
            }
        });
    }

    public static function record(string $method, string $uri, string $requestId): void
    {
        $file = server_errors_spool();
        $dir = dirname($file);
        if ((!is_dir($dir) && !@mkdir($dir, 0750, true)) || (int)@filesize($file) > SERVER_ERRORS_SPOOL_MAX_BYTES) {
            return;
        }
        $line = json_encode([
            't' => time(), 'method' => substr($method, 0, 10), 'path' => server_errors_clean(explode('?', $uri)[0], 100),
            'what' => server_errors_clean(self::$what, 220), 'at' => server_errors_clean(self::$at, 120), 'rid' => $requestId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
    }
}

function server_errors_spool(): string {
    return (string)env('SERVER_ERRORS_SPOOL', dirname(__DIR__) . '/storage/server-errors/spool.jsonl');
}

/** One line, without phone numbers, codes or passwords: the text leaves the server. */
function server_errors_clean(string $text, int $max): string {
    $text = mb_scrub($text, 'UTF-8');
    $text = preg_replace('/(password|token|secret|key)[^\s,)]*\s*[:=]\s*\S+/i', '$1=***', $text) ?? '';
    $text = preg_replace('/\d{5,}/', '***', $text) ?? '';
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
}

/** Takes everything out of the spool. @return list<array> */
function server_errors_drain(): array {
    $fp = @fopen(server_errors_spool(), 'r+');
    if ($fp === false) {
        return [];
    }
    flock($fp, LOCK_EX);
    $raw = (string)stream_get_contents($fp);
    ftruncate($fp, 0); // truncated, not deleted: the file stays the web server's own
    flock($fp, LOCK_UN);
    fclose($fp);
    $records = [];
    foreach (explode("\n", $raw) as $line) {
        $r = json_decode($line, true);
        if (is_array($r) && isset($r['t'])) {
            $records[] = $r;
        }
    }
    return $records;
}

/**
 * Pure: adds the new errors to the state and returns the summary when one is due. The first error is
 * told at once; after that at most one summary per $interval seconds. While only already reported
 * errors go on, the wait doubles up to an hour; a new kind of error shortens it to $interval again.
 *
 * @param array{groups?:array,known?:array<string,int>,last_sent?:int,gap?:int} $state
 * @param list<array> $records
 * @return array{0:array, 1:?string}
 */
function server_errors_fold(array $state, array $records, int $now, int $interval): array {
    $groups = $state['groups'] ?? [];
    $known = array_filter($state['known'] ?? [], static fn(int $t): bool => $now - $t < 86400);
    foreach ($records as $r) {
        $at = (string)($r['at'] ?? '');
        $path = (string)($r['path'] ?? '');
        $what = (string)($r['what'] ?? '');
        $key = substr(sha1($at !== '' ? $at . '|' . explode(':', $what)[0] : $what . '|' . preg_replace('/\d+/', '#', $path)), 0, 16);
        if (!isset($groups[$key]) && count($groups) >= SERVER_ERRORS_GROUPS_MAX) {
            $key = 'other';
            [$what, $at] = ['خطاهای دیگر', ''];
        }
        $groups[$key] ??= ['count' => 0, 'first' => (int)$r['t'], 'new' => !isset($known[$key]), 'what' => $what, 'at' => $at];
        $groups[$key]['count']++;
        $groups[$key]['last'] = (int)$r['t'];
        $groups[$key]['path'] = trim((string)($r['method'] ?? '') . ' ' . $path);
        $groups[$key]['rid'] = (string)($r['rid'] ?? '');
    }
    $state = ['groups' => $groups, 'known' => $known] + $state;
    if ($groups === []) {
        return [$state, null];
    }
    $anyNew = in_array(true, array_column($groups, 'new'), true);
    $gap = max($interval, (int)($state['gap'] ?? $interval));
    if ($now - (int)($state['last_sent'] ?? 0) < ($anyNew ? $interval : $gap)) {
        return [$state, null];
    }

    $total = array_sum(array_column($groups, 'count'));
    uasort($groups, static fn(array $a, array $b): int => [$b['new'], $b['count']] <=> [$a['new'], $a['count']]);
    $span = $now - min(array_column($groups, 'first'));
    $text = '🔥 ' . ($total === 1 ? 'یک خطای ۵۰۰' : "{$total} خطای ۵۰۰") . ' در ' . telegram_duration(max(60, $span)) . ' گذشته';
    foreach (array_slice($groups, 0, SERVER_ERRORS_SHOWN) as $g) {
        $text .= "\n\n" . ($g['new'] ? '🆕 ' : '🔁 ') . "{$g['count']} بار، " . ($g['what'] !== '' ? $g['what'] : 'بدون توضیح')
            . ($g['at'] !== '' ? "\nمحل: {$g['at']}" : '') . "\nصفحه: {$g['path']}\nکد پیگیری: {$g['rid']}";
    }
    if (count($groups) > SERVER_ERRORS_SHOWN) {
        $text .= "\n\n… و " . (count($groups) - SERVER_ERRORS_SHOWN) . ' نوع خطای دیگر (در storage/logs)';
    }
    foreach ($groups as $key => $g) {
        $known[$key] = $now;
    }
    return [['groups' => [], 'known' => $known, 'last_sent' => $now, 'gap' => $anyNew ? $interval : min(SERVER_ERRORS_MAX_GAP, $gap * 2)], $text];
}
