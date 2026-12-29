<?php
/**
 * ELLSMS — Bale worker (app/BaleGateways.php, docs/bale-gateways.md): sends the queued Bale messages
 * through their gateways. Its own container, so a slow provider delays only other Bale messages.
 *
 *   php cron/bale-worker.php          # runs forever (`bale-worker` compose service)
 *   php cron/bale-worker.php --once   # one pass, for tests and manual runs
 *
 * One process is enough: a pass sends a gateway's whole per-second allowance at once. A second copy is
 * safe (claims are atomic) but would double that allowance.
 */
require_once __DIR__ . '/../app/backend.php';

$once = in_array('--once', $argv ?? [], true);
$shuttingDown = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $onSignal = static function () use (&$shuttingDown): void { $shuttingDown = true; };
    pcntl_signal(SIGTERM, $onSignal);
    pcntl_signal(SIGINT, $onSignal);
}
Logger::info('bale_worker.started', ['worker_id' => worker_id(), 'once' => $once]);
if (!$once) {
    ServiceReporter::start('bale-worker', 5);
    ServiceReporter::markStoppedOnExit();
}
do {
    db_ensure_connected();
    ServiceReporter::beat();
    $n = 0;
    if (!maintenance_mode_active()) {
        try {
            unset($GLOBALS['__balegw_ready']);
            $n = Metrics::time('bale_worker.pass', static fn(): int => balegw_worker_pass());
            if ($n > 0) Logger::info('bale_worker.processed', ['count' => $n]);
        } catch (Throwable $t) {
            Logger::critical('bale_worker.pass.failed', ['exception' => $t]);
            if ($once) exit(1);
            sleep(5);
        }
    }
    if ($once || $shuttingDown) break;
    if ($n === 0) sleep(1);
} while (!$shuttingDown);
Logger::info('bale_worker.shutdown', ['worker_id' => worker_id(), 'reason' => $once ? 'once_mode_complete' : 'signal']);
