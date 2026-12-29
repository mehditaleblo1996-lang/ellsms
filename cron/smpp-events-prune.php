<?php
/**
 * ELLSMS — SMPP event retention (docs/smpp-gateway.md §Shared accounts and foreign receipts).
 *
 * Deletes ellsms_smpp_events rows processed more than SMPP_EVENTS_RETENTION_DAYS (2) days ago.
 * Hourly scheduler job; a run stops after ten minutes and the next one continues.
 *
 *   php cron/smpp-events-prune.php
 */
require_once __DIR__ . '/../app/bootstrap.php';

try {
    $deleted = smpp_events_prune(smpp_events_retention_days());
} catch (PDOException $e) {
    if (($e->errorInfo[1] ?? 0) !== 1146) throw $e;
    $deleted = 0; // 2026_10_06_smpp_gateway.sql not applied yet
}
Logger::info('gateway.smpp_events.pruned', ['deleted' => $deleted, 'retention_days' => smpp_events_retention_days()]);
echo "Deleted {$deleted} processed SMPP event(s).\n";
