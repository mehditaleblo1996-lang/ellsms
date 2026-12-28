<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__.'/../app/backend.php';
require_once __DIR__.'/../app/Api/Handlers/Messages.php';
require_once __DIR__.'/../app/ApiDispatchWorker.php';

/** Reports the container alive (docs/system-status.md): one of its short-lived children every 15 seconds. */
function api_dispatch_report(int $workers): void {
    $file = sys_get_temp_dir().'/ellsms-api-dispatch.reported';
    if (time() - (int)@filemtime($file) < 15) return;
    touch($file);
    clearstatcache(true, $file);
    ServiceReporter::beat('processes='.$workers);
}

/** Works until its few seconds are up or the supervisor closes stdin, which never interrupts a send. */
function api_dispatch_drain(int $workers): void {
    $idleMs = max(50, min(10000, (int)env('API_DISPATCH_IDLE_MS', '200')));
    $heartbeat = sys_get_temp_dir().'/ellsms-api-dispatch.ready';
    $until = microtime(true) + max(API_DISPATCH_PROCESS_SECONDS, $workers / API_DISPATCH_STARTS_PER_SECOND);
    do {
        $worked = api_dispatch_work();
        touch($heartbeat);
        api_dispatch_report($workers);
        if (!empty($GLOBALS['api_dispatch_restart'])) return;
        // A due job that could not be claimed is only waiting for its organization's turn.
        $wait = $worked ? 0 : (api_dispatch_due() ? 20 : $idleMs);
        $read = [STDIN];
        $write = $except = null;
        if (stream_select($read, $write, $except, intdiv($wait, 1000), ($wait % 1000) * 1000) > 0) return;
    } while (microtime(true) < $until);
}

// No argument: one job. --drain (the supervisor's children): job after job from the shared queue, for a
// few seconds only, so request-scoped policy and routing caches stay fresh.
// Exit codes: 0 worked, 2 nothing to do, 4 every concurrency slot is taken, 1 error.
try {
    if (($argv[1] ?? "") === "--reconcile") {
        if (!api_message_is_public_id($argv[2] ?? "")) exit(1);
        api_dispatch_reconcile($argv[2], json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR));
        exit(0);
    }
    // Fail closed before claiming: missing container settings must never turn
    // a pending SMS into a permanent route failure during rollout.
    if (!gateway_transport_enabled() || strlen((string)env('SMS_GATEWAY_MASTER_KEY','')) < 32) {
        throw new RuntimeException('Dispatch transport configuration unavailable');
    }
    if ($argc === 2 && $argv[1] === '--health') {
        $heartbeat = @filemtime(sys_get_temp_dir().'/ellsms-api-dispatch.ready');
        $stats = db()->query("SELECT COUNT(*) AS open_jobs,
            COALESCE(SUM(phase='review'),0) AS review_jobs,
            COALESCE(SUM(phase='sending'),0) AS sending_jobs,
            COALESCE(MAX(IF(phase='ready' AND available_at<=UTC_TIMESTAMP(),
                TIMESTAMPDIFF(SECOND,created_at,UTC_TIMESTAMP()),0)),0) AS ready_lag_seconds,
            COALESCE(SUM(phase IN ('claimed','sending','received') AND available_at<UTC_TIMESTAMP()),0) AS expired_leases
            FROM ellsms_api_dispatch WHERE phase IN ('ready','claimed','sending','received','review')")->fetch(PDO::FETCH_ASSOC);
        $stats = array_map('intval', $stats);
        $stats['heartbeat_age_seconds'] = $heartbeat ? time() - $heartbeat : null;
        $stats['healthy'] = $heartbeat && time() - $heartbeat <= 90
            && $stats['ready_lag_seconds'] <= max(1, (int)env('API_DISPATCH_LAG_SECONDS','300'))
            && $stats['expired_leases'] === 0;
        echo json_encode($stats, JSON_THROW_ON_ERROR), PHP_EOL;
        exit($stats['healthy'] ? 0 : 1);
    }
    $drain = $argc === 2 && $argv[1] === '--drain';
    if ($argc !== 1 && !$drain) exit(1);
    // Session locks are released on process exit, including an abrupt disconnect.
    // Use one shared ceiling even when several containers poll the same database.
    $GLOBALS['api_dispatch_gateway_limits'] = gateway_limits_all() ?? [];
    $limit = gateway_limits_pool_size($GLOBALS['api_dispatch_gateway_limits']);
    // The supervisor has no database connection: this is how it learns the pool size set in the panel.
    if ($drain) {
        ServiceReporter::startFor('api-dispatch-worker', posix_getppid());
        $file = sys_get_temp_dir().'/ellsms-api-dispatch.pool';
        if (@file_get_contents($file) !== (string)$limit) file_put_contents($file, (string)$limit, LOCK_EX);
    }
    $slot = db()->prepare("SELECT GET_LOCK(CONCAT('api:',LEFT(SHA2(DATABASE(),256),32),':',?),0)");
    for ($i=0; $i<$limit; ++$i) {
        $slot->execute([$i]);
        $locked = $slot->fetchColumn();
        $slot->closeCursor();
        if ($locked === null || $locked === false) throw new RuntimeException('Dispatch lock unavailable');
        if ((int)$locked !== 1) continue;
        $GLOBALS['__bale_tps_share'] = $limit;
        $GLOBALS['api_dispatch_slot'] = $i;
        if (!$drain) exit(api_dispatch_work() ? 0 : 2);
        api_dispatch_drain($limit);
        ServiceReporter::flushErrors();
        exit(0);
    }
    exit($drain ? 4 : 2);
} catch (Throwable $e) {
    Logger::error('api.dispatch.worker_error', ['class'=>get_class($e),'code'=>$e->getCode(),'reason'=>$e->getMessage()]);
    ServiceReporter::flushErrors();
    exit(1);
}
