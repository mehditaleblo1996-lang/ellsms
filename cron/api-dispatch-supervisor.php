<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || $argc !== 1) exit(1);

// Keeps API_DISPATCH_MAX_INFLIGHT workers draining the one shared queue in parallel. A worker is
// replaced every few seconds, not per message.
//
// Only the supervisor receives Docker's TERM. Never forward it to a child that might already be inside
// a non-idempotent provider call: closing the child's stdin asks it to stop after its current job.
$stop = false;
pcntl_async_signals(true);
$drain = static function () use (&$stop): void { $stop = true; };
pcntl_signal(SIGTERM, $drain);
pcntl_signal(SIGINT, $drain);
$size = max(1, min(64, (int)(getenv('API_DISPATCH_MAX_INFLIGHT') ?: 8)));
$heartbeat = sys_get_temp_dir().'/ellsms-api-dispatch.ready';
if (is_file($heartbeat)) unlink($heartbeat);
$slots = array_fill(0, $size, ['process'=>null, 'stdin'=>null, 'errors'=>0, 'not_before'=>0.0]);
try {
    while (!$stop) {
        foreach ($slots as &$slot) {
            if ($slot['process'] !== null) {
                $status = proc_get_status($slot['process']);
                if ($status['running']) continue;
                fclose($slot['stdin']);
                proc_close($slot['process']);
                $slot['process'] = null;
                if ($status['exitcode'] === 0) {
                    $slot['errors'] = 0;
                } elseif ($status['exitcode'] === 4) {
                    $slot['not_before'] = microtime(true) + 5; // another replica holds every slot
                } else {
                    $slot['not_before'] = microtime(true) + (1 << min(5, $slot['errors']++));
                }
            }
            if ($stop || microtime(true) < $slot['not_before']) continue;
            $child = proc_open([PHP_BINARY, __DIR__.'/api-dispatch.php', '--drain'],
                [0=>['pipe','r'], 1=>STDOUT, 2=>STDERR], $pipes);
            if (!is_resource($child)) exit(1);
            $slot['process'] = $child;
            $slot['stdin'] = $pipes[0];
        }
        unset($slot);
        if (!$stop) usleep(20000);
    }
} finally {
    foreach ($slots as $slot) if ($slot['process'] !== null) fclose($slot['stdin']);
    foreach ($slots as $slot) if ($slot['process'] !== null) proc_close($slot['process']);
    if (is_file($heartbeat)) unlink($heartbeat);
}
