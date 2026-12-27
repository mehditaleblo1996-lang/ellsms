<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || $argc !== 1) exit(1);

// Only the supervisor receives Docker's TERM. Never forward it to a child
// that might already be inside a non-idempotent provider call.
$stop = false;
pcntl_async_signals(true);
$drain = static function () use (&$stop): void { $stop = true; };
pcntl_signal(SIGTERM, $drain);
pcntl_signal(SIGINT, $drain);
$idle = max(50, min(10000, (int)(getenv('API_DISPATCH_IDLE_MS') ?: 500)));
$heartbeat = sys_get_temp_dir().'/ellsms-api-dispatch.ready';
if (is_file($heartbeat)) unlink($heartbeat);
$errors = 0;
try {
    while (!$stop) {
        $child = proc_open([PHP_BINARY, __DIR__.'/api-dispatch.php'],
            [0=>['file','/dev/null','r'], 1=>STDOUT, 2=>STDERR], $pipes);
        if (!is_resource($child)) exit(1);
        $code = proc_close($child);
        if ($stop) break;
        if ($code === 0 || $code === 2) {
            $errors = 0;
            touch($heartbeat);
            if ($code === 2) usleep($idle * 1000);
        } else {
            if (is_file($heartbeat)) unlink($heartbeat);
            sleep(1 << min(5, $errors++));
        }
    }
} finally {
    if (is_file($heartbeat)) unlink($heartbeat);
}
