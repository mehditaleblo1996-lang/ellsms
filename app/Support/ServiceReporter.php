<?php
/**
 * ELLSMS — how a background service reports that it is alive (docs/system-status.md).
 *
 * A worker calls start() once and beat() at the top of every loop. Metrics::time() adds what each pass
 * did and Logger adds errors, so a worker needs nothing else. Everything here is best effort: a missing
 * table or a lost database never disturbs the work itself.
 */
declare(strict_types=1);

final class ServiceReporter
{
    private const BEAT_SECONDS = 15;
    private const MAX_PASSES = 30;

    private static string $service = '';
    private static string $instance = '';
    private static int $interval = 60;
    private static int $ownerPid = 0;
    private static bool $keepsConnection = true;
    private static bool $announced = false;
    private static bool $onBehalf = false;
    private static float $lastBeat = 0.0;
    private static float $startedAt = 0.0;
    private static string $codeRev = '';
    private static string $detail = '';
    /** @var array<string, array{at:int, ms:int, ok:bool, fails:int}> */
    private static array $passes = [];
    private static int $newErrors = 0;
    private static string $lastError = '';
    private static bool $writing = false;

    private function __construct() {}

    /**
     * @param int  $interval        seconds the service sleeps between passes at most
     * @param bool $keepsConnection false when the process closes its database connection between beats
     *                              (a supervisor that forks), so the connection says nothing about it
     * @param ?float $startedAt     when the service itself started, if not now
     */
    public static function start(string $service, int $interval = 60, bool $keepsConnection = true, ?float $startedAt = null): void
    {
        self::$service = $service;
        self::$instance = substr((string)gethostname(), 0, 80);
        self::$interval = max(1, $interval);
        self::$keepsConnection = $keepsConnection;
        self::$startedAt = $startedAt ?? microtime(true);
        self::$ownerPid = (int)getmypid();
        self::$announced = false;
        self::$onBehalf = false;
        self::$lastBeat = 0.0;
        self::$passes = [];
        self::$newErrors = 0;
        self::$lastError = '';
        self::$detail = '';
        self::$codeRev = self::codeRevision(dirname(__DIR__, 2));
    }

    /**
     * For a short-lived child that reports for its supervisor $pid (the API dispatcher, whose supervisor has
     * no database connection): the row is the supervisor's, and is a restart only when that one is new.
     */
    public static function startFor(string $service, int $pid, int $interval = 60): void
    {
        self::start($service, $interval, false, self::processStartedAt($pid));
        self::$ownerPid = $pid;
        self::$onBehalf = true;
    }

    /** Marks a normal end when the process exits; a killed or crashed one leaves the row unmarked. */
    public static function markStoppedOnExit(): void
    {
        register_shutdown_function(static function (): void {
            $e = error_get_last();
            if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                self::error('fatal', (string)$e['message']);
                self::write(static fn(PDO $db) => self::flush($db));
                return;
            }
            self::stopped();
        });
    }

    public static function active(): bool
    {
        return self::$service !== '';
    }

    /** Called at the top of every loop, and inside long passes; writes at most every 15 seconds. */
    public static function beat(?string $detail = null): void
    {
        if (self::$service === '') {
            return;
        }
        if ($detail !== null && $detail !== self::$detail) {
            self::$detail = mb_substr($detail, 0, 255);
            self::$lastBeat = 0.0;
        }
        if (microtime(true) - self::$lastBeat < self::BEAT_SECONDS) {
            return;
        }
        self::$lastBeat = microtime(true);
        self::write(static fn(PDO $db) => self::flush($db));
    }

    /** One finished pass; called by Metrics::time(). */
    public static function pass(string $name, float $ms, bool $ok): void
    {
        if (self::$service === '' || (!isset(self::$passes[$name]) && count(self::$passes) >= self::MAX_PASSES)) {
            return;
        }
        self::$passes[$name] = ['at' => time(), 'ms' => (int)round($ms), 'ok' => $ok,
            'fails' => $ok ? 0 : (self::$passes[$name]['fails'] ?? 0) + 1];
    }

    /** One logged error; called by Logger. Written with the next beat. */
    public static function error(string $event, string $message = ''): void
    {
        if (self::$service === '' || self::$writing) {
            return;
        }
        self::$newErrors++;
        self::$lastError = mb_substr($event . ($message !== '' ? ': ' . $message : ''), 0, 500);
    }

    /** A normal stop (SIGTERM from a deploy). */
    public static function stopped(): void
    {
        if (self::$service === '' || self::$onBehalf || !self::$announced || (int)getmypid() !== self::$ownerPid) {
            return;
        }
        self::write(static function (PDO $db): void {
            self::flush($db);
            $db->prepare('UPDATE ellsms_service_status SET stopped_at = UTC_TIMESTAMP() WHERE service = ? AND instance = ?')
               ->execute([self::$service, self::$instance]);
        });
    }

    private static function write(callable $work): void
    {
        if (self::$writing) {
            return;
        }
        self::$writing = true;
        try {
            $db = db();
            if (!$db->inTransaction()) { // never inside the service's own transaction
                $work($db);
            }
        } catch (\Throwable) {
            // no table yet, or no database: the next beat tries again
        } finally {
            self::$writing = false;
        }
    }

    private static function flush(PDO $db): void
    {
        $connId = self::$keepsConnection ? (int)$db->query('SELECT CONNECTION_ID()')->fetchColumn() : null;
        $memory = (int)round(memory_get_usage(true) / 1048576);
        // A forked child (AI and forwarding workers) only adds its errors and passes to the supervisor's row.
        $child = !self::$onBehalf && (int)getmypid() !== self::$ownerPid;
        if (!$child && !self::$announced) {
            // The previous process of this container did not say it stopped: it was killed or crashed.
            // Three of those within ten minutes of each other are a restart loop.
            $same = self::$onBehalf ? '(ABS(TIMESTAMPDIFF(SECOND, started_at, VALUES(started_at))) <= 5)' : '(0 = 1)';
            $db->prepare(
                "INSERT INTO ellsms_service_status (service, instance, pid, started_at, seen_at)
                 VALUES (?, ?, ?, UTC_TIMESTAMP() - INTERVAL ? SECOND, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE
                   crashes  = IF({$same} OR stopped_at IS NOT NULL, crashes, IF(crash_at > UTC_TIMESTAMP() - INTERVAL 10 MINUTE, crashes + 1, 1)),
                   crash_at = IF({$same} OR stopped_at IS NOT NULL, crash_at, UTC_TIMESTAMP()),
                   errors = IF({$same}, errors, 0), passes = IF({$same}, passes, NULL), detail = '', stopped_at = NULL,
                   pid = VALUES(pid), started_at = VALUES(started_at), seen_at = VALUES(seen_at)"
            )->execute([self::$service, self::$instance, self::$ownerPid, max(0, (int)(microtime(true) - self::$startedAt))]);
            self::$announced = true;
        }
        if (!$child) {
            $db->prepare(
                'UPDATE ellsms_service_status SET seen_at = UTC_TIMESTAMP(), stopped_at = NULL, conn_id = ?, interval_s = ?, memory_mb = ?,
                        code_rev = ?, detail = ?, passes = IF(? = 1, passes, ?) WHERE service = ? AND instance = ?'
            )->execute([$connId, self::$interval, $memory, self::$codeRev, self::$detail, self::$passes === [] ? 1 : 0,
                json_encode(self::$passes), self::$service, self::$instance]);
        } elseif (self::$passes !== []) {
            $db->prepare('UPDATE ellsms_service_status SET passes = ? WHERE service = ? AND instance = ?')
               ->execute([json_encode(self::$passes), self::$service, self::$instance]);
        }
        self::writeErrors($db);
    }

    /** Errors of a process that ends before its next beat. */
    public static function flushErrors(): void
    {
        if (self::$service !== '' && self::$newErrors > 0) {
            self::write(static fn(PDO $db) => self::writeErrors($db));
        }
    }

    private static function writeErrors(PDO $db): void
    {
        if (self::$newErrors > 0) {
            $db->prepare('UPDATE ellsms_service_status SET errors = errors + ?, last_error = ?, last_error_at = UTC_TIMESTAMP() WHERE service = ? AND instance = ?')
               ->execute([self::$newErrors, self::$lastError, self::$service, self::$instance]);
            self::$newErrors = 0;
        }
    }

    /** The checked-out commit when the process started (every container mounts the checkout). '' if unknown. */
    public static function codeRevision(string $root): string
    {
        $head = trim((string)@file_get_contents($root . '/.git/HEAD'));
        if (preg_match('/^ref: (\S+)$/', $head, $m)) {
            $ref = trim((string)@file_get_contents($root . '/.git/' . $m[1]));
            if ($ref === '' && preg_match('/^([0-9a-f]{40}) ' . preg_quote($m[1], '/') . '$/m', (string)@file_get_contents($root . '/.git/packed-refs'), $p)) {
                $ref = $p[1];
            }
            $head = $ref;
        }
        return preg_match('/^[0-9a-f]{40}$/', $head) ? substr($head, 0, 8) : '';
    }

    /** When process $pid started, from /proc; null when unknown. */
    public static function processStartedAt(int $pid): ?float
    {
        $stat = (string)@file_get_contents("/proc/{$pid}/stat");
        $fields = explode(' ', substr($stat, (int)strrpos($stat, ')') + 2));
        if (!isset($fields[19]) || !preg_match('/^btime (\d+)$/m', (string)@file_get_contents('/proc/stat'), $m)) {
            return null;
        }
        return (int)$m[1] + (int)$fields[19] / 100;
    }
}
