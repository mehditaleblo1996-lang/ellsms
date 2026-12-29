<?php
/**
 * ELLSMS scheduler worker.
 * Runs forever inside the `worker` container: dispatches due scheduled
 * messages, processes interactive direct-send queue items, runs the SMS
 * auto-responder (منشی پیامک) pass, and sends a batch of any queued
 * bulk-send job (ارسال نظیر به نظیر / پیامک هوشمند), once per poll interval
 * when idle. While work is actually being processed the next pass starts
 * immediately, so high-volume queues are drained without an artificial sleep
 * between provider batches.
 * Can also run once via cron:
 *   php cron/worker.php --once
 */
require_once __DIR__ . '/../app/backend.php';
require_once __DIR__ . '/../app/DirectSendQueue.php';
require_once __DIR__ . '/../app/BulkFastWorker.php';

$once = in_array('--once', $argv ?? [], true);
// --bulk-only: run ONLY the bulk-send pass. Used by the scalable `bulk-worker` compose service so
// several processes can drain large bulk jobs in parallel (claims are atomic and leased), while
// schedules, the direct-send queue and the auto-responder stay on the single `worker` service.
$bulkOnly = in_array('--bulk-only', $argv ?? [], true);

$gatewayReady = gateway_transport_enabled() && (string)env('SMS_GATEWAY_MASTER_KEY', '') !== '';
if ($bulkOnly) {
    // Never let the extra bulk capacity send through the legacy backend API (a different provider
    // account). It must use exactly the gateway configured for each sender line, like `worker`.
    dispatch_require_gateway(true);
    if (!$gatewayReady) {
        // Stay up but idle instead of exiting: an exit would just be restarted in a loop by Docker.
        Logger::critical('worker.bulk_only.refused', [
            'reason' => 'SMS_GATEWAY_TRANSPORT must be 1 and SMS_GATEWAY_MASTER_KEY set for bulk-worker; it sends nothing until they are',
            'gateway_transport' => gateway_transport_enabled(),
            'gateway_master_key_set' => (string)env('SMS_GATEWAY_MASTER_KEY', '') !== '',
        ]);
        fwrite(STDERR, "bulk-worker: SMS_GATEWAY_TRANSPORT=1 and SMS_GATEWAY_MASTER_KEY are required; not sending.\n");
        ServiceReporter::start('bulk-worker', 60);
        while (true) {
            db_ensure_connected();
            ServiceReporter::error('worker.bulk_only.refused', 'SMS_GATEWAY_TRANSPORT=1 and SMS_GATEWAY_MASTER_KEY are required; it sends nothing');
            ServiceReporter::beat('refused');
            sleep(60);
        }
    }
}
$pollIntervalSeconds = max(1, (int)(env('WORKER_POLL_INTERVAL_SECONDS', '8') ?? '8'));

$shuttingDown = false;
$shutdownReason = null;
$shutdownSignalAt = null;

$pcntlAvailable = function_exists('pcntl_async_signals')
    && function_exists('pcntl_signal')
    && defined('SIGTERM')
    && defined('SIGINT');

if ($pcntlAvailable) {
    pcntl_async_signals(true);
    $onSignal = function (int $signo) use (&$shuttingDown, &$shutdownReason, &$shutdownSignalAt): void {
        $shuttingDown = true;
        $shutdownReason = 'signal_' . $signo;
        $shutdownSignalAt = microtime(true);
        Logger::info('worker.signal_received', ['signal' => $signo]);
    };
    pcntl_signal(SIGTERM, $onSignal);
    pcntl_signal(SIGINT, $onSignal);
}

Logger::info('worker.started', [
    'worker_id'             => worker_id(),
    'once'                  => $once,
    'pid'                   => getmypid(),
    'poll_interval_seconds' => $pollIntervalSeconds,
    'signal_handling'       => $pcntlAvailable ? 'enabled' : 'unavailable',
    'fast_bulk_path'        => true,
    'bulk_only'             => $bulkOnly,
    // Which path sends: 'gateway' = the gateway configured per sender line; 'legacy' = the backend API.
    'send_path'             => $gatewayReady ? 'gateway' : (gateway_transport_enabled() ? 'gateway_without_master_key' : 'legacy'),
]);
if (!$pcntlAvailable) {
    Logger::warning('worker.signal_handling_unavailable', [
        'reason' => 'pcntl extension not loaded — SIGTERM will stop the process immediately instead of a graceful finish-current-pass stop',
    ]);
}

if (!$once) {
    ServiceReporter::start($bulkOnly ? 'bulk-worker' : 'worker', $pollIntervalSeconds);
    ServiceReporter::markStoppedOnExit();
}
do {
    // A long-lived worker must survive MySQL dropping its connection (wait_timeout, restart).
    db_ensure_connected();
    ServiceReporter::beat();
    $loopStartedAt = microtime(true);
    $workProcessed = 0;

    if (maintenance_mode_active()) {
        static $maintenanceLastLoggedAt = 0;
        if (microtime(true) - $maintenanceLastLoggedAt > 60) {
            Logger::info('worker.maintenance_mode.paused', []);
            $maintenanceLastLoggedAt = microtime(true);
        }
        if ($once) break;
        sleep($pollIntervalSeconds);
        continue;
    }

    if (!$bulkOnly) {
        try {
            $n = Metrics::time('worker.pass.schedules', fn() => run_due_schedules());
            if ($n > 0) Logger::info('worker.schedules.processed', ['count' => $n]);
            Metrics::gauge('worker.pass.schedules.processed', $n);
            $workProcessed += max(0, (int)$n);
        } catch (Throwable $t) {
            Logger::critical('worker.schedules.failed', ['exception' => $t]);
            Metrics::increment('worker.pass.failed', 1, ['pass' => 'schedules']);
        }
    }

    if ($shuttingDown) break;

    if (!$bulkOnly) {
        try {
            $d = Metrics::time('worker.pass.direct_send_queue', fn() => run_direct_send_queue_pass());
            if ($d > 0) Logger::info('worker.direct_send_queue.processed', ['count' => $d]);
            Metrics::gauge('worker.pass.direct_send_queue.processed', $d);
            $workProcessed += max(0, (int)$d);
        } catch (Throwable $t) {
            Logger::critical('worker.direct_send_queue.failed', ['exception' => $t]);
            Metrics::increment('worker.pass.failed', 1, ['pass' => 'direct_send_queue']);
        }
    }

    if ($shuttingDown) break;

    if (!$bulkOnly) {
        try {
            $r = Metrics::time('worker.pass.autoreply', fn() => run_autoreply_pass());
            if ($r > 0) Logger::info('worker.autoreply.sent', ['count' => $r]);
            Metrics::gauge('worker.pass.autoreply.sent', $r);
            $workProcessed += max(0, (int)$r);
        } catch (Throwable $t) {
            Logger::critical('worker.autoreply.failed', ['exception' => $t]);
            Metrics::increment('worker.pass.failed', 1, ['pass' => 'autoreply']);
        }

        // Low-credit alerts (#35): a cheap periodic pass, not every tick. Each alert is claimed
        // atomically, so a manual `make low-credit-alerts` alongside this never double-sends.
        static $lowCreditLastRunAt = 0.0;
        $lowCreditEvery = low_credit_alert_check_seconds();
        if ($lowCreditEvery > 0 && microtime(true) - $lowCreditLastRunAt >= $lowCreditEvery) {
            $lowCreditLastRunAt = microtime(true);
            try {
                $lc = Metrics::time('worker.pass.low_credit_alerts', fn() => low_credit_alerts_run());
                if ($lc['sent'] > 0) Logger::info('worker.low_credit_alerts.sent', ['count' => $lc['sent']]);
            } catch (Throwable $t) {
                Logger::error('worker.low_credit_alerts.failed', ['exception' => $t]);
                Metrics::increment('worker.pass.failed', 1, ['pass' => 'low_credit_alerts']);
            }
        }

        // Subscription / trial / grace-period reminders (#41): hourly by default; each reminder is
        // claimed in ellsms_subscription_reminders, so a manual run alongside never double-sends.
        static $subscriptionReminderLastRunAt = 0.0;
        $subscriptionReminderEvery = subscription_reminder_check_seconds();
        if ($subscriptionReminderEvery > 0 && microtime(true) - $subscriptionReminderLastRunAt >= $subscriptionReminderEvery) {
            $subscriptionReminderLastRunAt = microtime(true);
            try {
                $sr = Metrics::time('worker.pass.subscription_reminders', fn() => subscription_reminders_run());
                if ($sr['sent'] > 0) Logger::info('worker.subscription_reminders.sent', ['count' => $sr['sent']]);
            } catch (Throwable $t) {
                Logger::error('worker.subscription_reminders.failed', ['exception' => $t]);
                Metrics::increment('worker.pass.failed', 1, ['pass' => 'subscription_reminders']);
            }
        }

        // Reseller profit (app/CustomerHierarchy.php): pays each finished day once. Hourly is plenty —
        // a day is only processed after it has ended, and a processed day is never redone.
        static $resellerProfitLastRunAt = 0.0;
        $resellerProfitEvery = (int)(env('RESELLER_PROFIT_CHECK_SECONDS', '3600') ?? '3600');
        if ($resellerProfitEvery > 0 && microtime(true) - $resellerProfitLastRunAt >= $resellerProfitEvery) {
            $resellerProfitLastRunAt = microtime(true);
            try {
                $rp = Metrics::time('worker.pass.reseller_profit', fn() => customer_profit_run());
                if ($rp['days'] !== []) Logger::info('worker.reseller_profit.paid', ['days' => $rp['days'], 'paid' => $rp['paid'], 'total' => $rp['total']]);
            } catch (Throwable $t) {
                Logger::error('worker.reseller_profit.failed', ['exception' => $t]);
                Metrics::increment('worker.pass.failed', 1, ['pass' => 'reseller_profit']);
            }
        }

        // Aimed bulk «شمارش شماره‌ها» (app/AimedBulk.php): the page queues a count and polls for it;
        // counted here, up to the per-request limit, on covering indexes. Cheap when nothing is queued.
        try {
            $abc = Metrics::time('worker.pass.aimed_bulk_count', fn() => aimed_bulk_count_pass());
            $workProcessed += $abc['counted'] + $abc['failed'];
        } catch (Throwable $t) {
            Logger::error('worker.aimed_bulk_count.failed', ['exception' => $t]);
            Metrics::increment('worker.pass.failed', 1, ['pass' => 'aimed_bulk_count']);
        }

        // Aimed bulk (app/AimedBulk.php): stage and price requests from the subscriber bank, a few
        // batches per loop so a large request never holds up the rest of this loop.
        try {
            $ab = Metrics::time('worker.pass.aimed_bulk', fn() => aimed_bulk_stage_pass());
            if ($ab['priced'] > 0) Logger::info('worker.aimed_bulk.priced', ['count' => $ab['priced']]);
            $workProcessed += $ab['batches'];
        } catch (Throwable $t) {
            Logger::error('worker.aimed_bulk.failed', ['exception' => $t]);
            Metrics::increment('worker.pass.failed', 1, ['pass' => 'aimed_bulk']);
        }

        // Telegram user-account service (app/TelegramUser.php): charge what the tg-worker container
        // sent or checked, finish and release campaigns/lookups, emit webhooks. Cheap when idle.
        try {
            $tg = Metrics::time('worker.pass.telegram_settle', fn() => tg_settle_pass());
            if ($tg['charged'] > 0 || $tg['finished'] > 0) Logger::info('worker.telegram.settled', $tg);
        } catch (Throwable $t) {
            Logger::error('worker.telegram_settle.failed', ['exception' => $t]);
            Metrics::increment('worker.pass.failed', 1, ['pass' => 'telegram_settle']);
        }

        // WhatsApp service (app/WhatsApp.php): the same for what the wa-worker container sent.
        try {
            $wa = Metrics::time('worker.pass.whatsapp_settle', fn() => wa_settle_pass());
            if ($wa['charged'] > 0 || $wa['finished'] > 0) Logger::info('worker.whatsapp.settled', $wa);
        } catch (Throwable $t) {
            Logger::error('worker.whatsapp_settle.failed', ['exception' => $t]);
            Metrics::increment('worker.pass.failed', 1, ['pass' => 'whatsapp_settle']);
        }

        // Regional bulk (#43): poll Vesal for confirmed requests and settle finished ones. Each request
        // is polled at most once a minute (claimed by last_polled_at), so this pass is cheap when idle.
        static $regionalBulkLastRunAt = 0.0;
        if (microtime(true) - $regionalBulkLastRunAt >= 60) {
            $regionalBulkLastRunAt = microtime(true);
            try {
                $rb = Metrics::time('worker.pass.regional_bulk', fn() => regional_bulk_poll_pass());
                if ($rb['finished'] > 0) Logger::info('worker.regional_bulk.settled', ['count' => $rb['finished']]);
            } catch (Throwable $t) {
                Logger::error('worker.regional_bulk.failed', ['exception' => $t]);
                Metrics::increment('worker.pass.failed', 1, ['pass' => 'regional_bulk']);
            }
        }
    }

    if ($shuttingDown) break;

    try {
        // With the gateway transport on, a bulk item never falls back to the legacy backend API
        // (that API sends through its own provider account, not this sender line's). Scoped to the
        // bulk pass only; schedules, direct sends and auto-replies keep their existing behaviour.
        $requireGatewayBefore = dispatch_require_gateway();
        if ($gatewayReady) dispatch_require_gateway(true);
        try {
            $b = Metrics::time('worker.pass.bulk', fn() => run_bulk_send_pass_fast());
        } finally {
            dispatch_require_gateway($requireGatewayBefore);
        }
        if ($b > 0) Logger::info('worker.bulk.sent', ['count' => $b]);
        Metrics::gauge('worker.pass.bulk.sent', $b);
        $workProcessed += max(0, (int)$b);
    } catch (Throwable $t) {
        Logger::critical('worker.bulk.failed', ['exception' => $t]);
        Metrics::increment('worker.pass.failed', 1, ['pass' => 'bulk']);
    }

    Metrics::timing('worker.loop_duration', (microtime(true) - $loopStartedAt) * 1000);

    if ($once || $shuttingDown) break;

    if ($workProcessed <= 0) {
        $idleStartedAt = microtime(true);
        sleep($pollIntervalSeconds);
        Metrics::timing('worker.idle_duration', (microtime(true) - $idleStartedAt) * 1000);
    }
} while (!$once && !$shuttingDown);

if ($shutdownSignalAt !== null) {
    Metrics::timing('worker.graceful_shutdown_duration', (microtime(true) - $shutdownSignalAt) * 1000);
}

Logger::info('worker.shutdown', [
    'worker_id' => worker_id(),
    'pid'       => getmypid(),
    'reason'    => $once ? 'once_mode_complete' : ($shutdownReason ?? 'loop_exited'),
]);
