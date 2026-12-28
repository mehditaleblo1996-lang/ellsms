<?php
/**
 * Persistent report-summary cache worker.
 *
 * Runs independently of HTTP requests. Default cadence is one minute. New outbound rows are folded
 * into daily aggregates incrementally by id; a periodic full reconciliation repairs old backend
 * status mutations without ever making reports.php pay that cost.
 *
 *   php cron/report-summary-worker.php
 *   php cron/report-summary-worker.php --once
 */
require_once __DIR__ . '/../app/backend.php';
require_once __DIR__ . '/../app/Backend/report_summary_cache.php';
require_once __DIR__ . '/../app/Backend/report_dimension_summary.php';
require_once __DIR__ . '/../app/Reports/SendDimensionLog.php';
require_once __DIR__ . '/../app/Reports/OperatorReport.php';

$once = in_array('--once', $argv ?? [], true);
$interval = max(10, (int)(env('REPORT_SUMMARY_WORKER_INTERVAL_SECONDS', '60') ?? '60'));
$chunkRows = max(100, min(50000, (int)(env('REPORT_SUMMARY_CHUNK_ROWS', '5000') ?? '5000')));
$maxRows = max($chunkRows, (int)(env('REPORT_SUMMARY_MAX_ROWS_PER_PASS', '50000') ?? '50000'));
$rebuildEvery = max(300, (int)(env('REPORT_SUMMARY_FULL_REBUILD_SECONDS', '3600') ?? '3600'));
$dimChunkRows = max(100, min(50000, (int)(env('REPORT_DIMENSION_SUMMARY_CHUNK_ROWS', '5000') ?? '5000')));
$dimMaxRows = max($dimChunkRows, (int)(env('REPORT_DIMENSION_SUMMARY_MAX_ROWS_PER_PASS', '50000') ?? '50000'));
$dimRebuildEvery = max(300, (int)(env('REPORT_DIMENSION_SUMMARY_FULL_REBUILD_SECONDS', '3600') ?? '3600'));
$sendLogChunkRows = max(100, min(50000, (int)(env('SEND_DIMENSION_LOG_CHUNK_ROWS', '5000') ?? '5000')));
$sendLogMaxRows = max($sendLogChunkRows, (int)(env('SEND_DIMENSION_LOG_MAX_ROWS_PER_PASS', '50000') ?? '50000'));
$opReportBudget = max(5, (int)(env('OPERATOR_REPORT_PASS_SECONDS', '40') ?? '40'));
$opReportBackfillDays = max(2, (int)(env('OPERATOR_REPORT_BACKFILL_DAYS', '400') ?? '400'));
$opReportFresh = max(60, (int)(env('OPERATOR_REPORT_FRESH_SECONDS', '300') ?? '300'));

$shuttingDown = false;
$shutdownReason = null;
$pcntlAvailable = function_exists('pcntl_async_signals')
    && function_exists('pcntl_signal')
    && defined('SIGTERM')
    && defined('SIGINT');

if ($pcntlAvailable) {
    pcntl_async_signals(true);
    $handler = static function (int $signal) use (&$shuttingDown, &$shutdownReason): void {
        $shuttingDown = true;
        $shutdownReason = 'signal_' . $signal;
        Logger::info('reports.summary_worker.signal_received', ['signal' => $signal]);
    };
    pcntl_signal(SIGTERM, $handler);
    pcntl_signal(SIGINT, $handler);
}

Logger::info('reports.summary_worker.started', [
    'worker_id' => worker_id(),
    'pid' => getmypid(),
    'once' => $once,
    'interval_seconds' => $interval,
    'chunk_rows' => $chunkRows,
    'max_rows_per_pass' => $maxRows,
    'full_rebuild_seconds' => $rebuildEvery,
]);

if (!$once) {
    ServiceReporter::start('report-summary-worker', $interval);
    ServiceReporter::markStoppedOnExit();
}
do {
    // A long-lived worker must survive MySQL dropping its connection (wait_timeout, restart).
    db_ensure_connected();
    ServiceReporter::beat();
    if (maintenance_mode_active()) {
        if ($once) break;
        sleep($interval);
        continue;
    }

    $started = microtime(true);
    try {
        $stats = Metrics::time(
            'reports.summary_worker.pass',
            fn() => report_summary_cache_worker_pass($chunkRows, $maxRows, $rebuildEvery)
        );
        Logger::info('reports.summary_worker.pass_completed', $stats + [
            'elapsed_ms' => (int)round((microtime(true) - $started) * 1000),
            'interval_seconds' => $interval,
        ]);
        Metrics::gauge('reports.summary_worker.processed', (int)($stats['processed'] ?? 0));
    } catch (Throwable $t) {
        Logger::critical('reports.summary_worker.pass_failed', [
            'exception' => $t,
            'elapsed_ms' => (int)round((microtime(true) - $started) * 1000),
        ]);
        Metrics::increment('reports.summary_worker.pass.failed', 1);
    }

    // Issue #12's dimensioned aggregate (tenant/type/provider/sender/operator/status, bulk-scoped —
    // see docs/daily-metadata-aggregation.md) runs as a second, independent pass in the same worker
    // loop: same cadence/signal handling, its own failure never blocks the undimensioned cache above.
    $dimStarted = microtime(true);
    try {
        $dimStats = Metrics::time(
            'reports.dimension_summary_worker.pass',
            fn() => report_dimension_summary_worker_pass($dimChunkRows, $dimMaxRows, $dimRebuildEvery)
        );
        Logger::info('reports.dimension_summary_worker.pass_completed', $dimStats + [
            'elapsed_ms' => (int)round((microtime(true) - $dimStarted) * 1000),
        ]);
        Metrics::gauge('reports.dimension_summary_worker.processed', (int)($dimStats['processed'] ?? 0));
        Metrics::gauge('reports.dimension_summary_worker.backlog_rows', (int)($dimStats['backlog_rows'] ?? 0));
        Metrics::gauge('reports.dimension_summary_worker.backlog_lag_seconds', (int)($dimStats['backlog_lag_seconds'] ?? 0));
    } catch (Throwable $t) {
        Logger::critical('reports.dimension_summary_worker.pass_failed', [
            'exception' => $t,
            'elapsed_ms' => (int)round((microtime(true) - $dimStarted) * 1000),
        ]);
        Metrics::increment('reports.dimension_summary_worker.pass.failed', 1);
    }

    // Issue #12 re-audit: folds app/Reports/SendDimensionLog.php's sidecar rows (direct/scheduled/
    // auto-reply sends -- the previously-undimensioned gap) into their own
    // ellsms_report_daily_send_summary, which the bulk pass's full rebuild above never touches;
    // report_dimension_summary_query() reads the two together. No full rebuild needed here (see that
    // file's docblock: every log row's status is already final at write time, so there is no
    // late-status-change drift to reconcile).
    $sendLogStarted = microtime(true);
    try {
        $sendLogStats = Metrics::time(
            'reports.send_dimension_log_worker.pass',
            fn() => send_dimension_summary_worker_pass($sendLogChunkRows, $sendLogMaxRows)
        );
        Logger::info('reports.send_dimension_log_worker.pass_completed', $sendLogStats + [
            'elapsed_ms' => (int)round((microtime(true) - $sendLogStarted) * 1000),
        ]);
        Metrics::gauge('reports.send_dimension_log_worker.processed', (int)($sendLogStats['processed'] ?? 0));
    } catch (Throwable $t) {
        Logger::critical('reports.send_dimension_log_worker.pass_failed', [
            'exception' => $t,
            'elapsed_ms' => (int)round((microtime(true) - $sendLogStarted) * 1000),
        ]);
        Metrics::increment('reports.send_dimension_log_worker.pass.failed', 1);
    }

    // Operator reports' daily summary (app/Reports/OperatorReport.php): rebuilds the days whose numbers
    // may have moved — today every few minutes, older days less often — within a time budget.
    $opStarted = microtime(true);
    try {
        $opStats = Metrics::time(
            'reports.operator_report_worker.pass',
            fn() => operator_report_worker_pass($opReportBudget, $opReportBackfillDays, $opReportFresh)
        );
        Logger::info('reports.operator_report_worker.pass_completed', $opStats + [
            'elapsed_ms' => (int)round((microtime(true) - $opStarted) * 1000),
        ]);
        Metrics::gauge('reports.operator_report_worker.due_days', (int)($opStats['due'] ?? 0));
    } catch (Throwable $t) {
        Logger::critical('reports.operator_report_worker.pass_failed', [
            'exception' => $t,
            'elapsed_ms' => (int)round((microtime(true) - $opStarted) * 1000),
        ]);
        Metrics::increment('reports.operator_report_worker.pass.failed', 1);
    }

    if ($once || $shuttingDown) break;
    sleep($interval);
} while (!$shuttingDown);

Logger::info('reports.summary_worker.stopped', [
    'worker_id' => worker_id(),
    'pid' => getmypid(),
    'reason' => $once ? 'once_mode_complete' : ($shutdownReason ?? 'loop_exited'),
]);
exit(0);
