<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__.'/../app/backend.php';
require_once __DIR__.'/../app/Api/Handlers/Messages.php';
require_once __DIR__.'/../app/ApiDispatchWorker.php';

// One job per process keeps request-scoped policy and routing caches fresh.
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
    if ($argc !== 1) exit(1);
    // Session locks are released on process exit, including an abrupt disconnect.
    // Use one shared ceiling even when several containers poll the same database.
    $limit = filter_var(env('API_DISPATCH_MAX_INFLIGHT','1'), FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1,'max_range'=>64]]);
    if (!$limit) throw new InvalidArgumentException('Invalid dispatch concurrency');
    $slot = db()->prepare("SELECT GET_LOCK(CONCAT('api:',LEFT(SHA2(DATABASE(),256),32),':',?),0)");
    for ($i=0; $i<$limit; ++$i) {
        $slot->execute([$i]);
        $locked = $slot->fetchColumn();
        $slot->closeCursor();
        if ($locked === null || $locked === false) throw new RuntimeException('Dispatch lock unavailable');
        if ((int)$locked === 1) exit(api_dispatch_work() ? 0 : 2);
    }
    exit(2);
} catch (Throwable $e) {
    Logger::error('api.dispatch.worker_error', ['class'=>get_class($e),'code'=>$e->getCode()]);
    exit(1);
}
