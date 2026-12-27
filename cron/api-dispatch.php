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
    if ($argc !== 1) exit(1);
    exit(api_dispatch_work() ? 0 : 2);
} catch (Throwable $e) {
    Logger::error('api.dispatch.worker_error', ['class'=>get_class($e),'code'=>$e->getCode()]);
    exit(1);
}
