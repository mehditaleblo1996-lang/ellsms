<?php
/**
 * ELLSMS — clearing a huge ellsms_smpp_events backlog (cron/smpp-events-backlog.php,
 * docs/smpp-gateway.md §Shared accounts and foreign receipts).
 *
 * The table is swapped for an empty one, so new receipts are applied at once and the old ones are worked
 * through beside them, newest first: receipts of our messages are applied as the status-worker would, and
 * received messages are copied back as `stale_mo` (kept, never answered). What is left belongs to nobody
 * here and goes with the old table: one DROP instead of tens of millions of deletes.
 */

declare(strict_types=1);

const SMPP_BACKLOG_TABLE = 'ellsms_smpp_events_backlog';
/** Ids left free above the old table's last one, so an event id is never used twice (it keys stored messages). */
const SMPP_BACKLOG_ID_GAP = 1000000;

/** @return array{exists: bool, max_id: int, cursor: int, done: bool} cursor: ids at or above it are finished */
function smpp_backlog_state(): array {
    $db = db();
    if (!$db->query("SHOW TABLES LIKE '" . SMPP_BACKLOG_TABLE . "'")->fetchColumn()) {
        return ['exists' => false, 'max_id' => 0, 'cursor' => 0, 'done' => false];
    }
    [$min, $max] = array_map('intval', $db->query('SELECT COALESCE(MIN(id), 0), COALESCE(MAX(id), 0) FROM ' . SMPP_BACKLOG_TABLE)->fetch(PDO::FETCH_NUM));
    $stored = setting_fresh('smpp_backlog_cursor', '');
    $cursor = $stored === '' || $stored === null ? $max + 1 : (int)$stored;
    return ['exists' => true, 'max_id' => $max, 'cursor' => $cursor, 'done' => $cursor <= $min];
}

/** Swaps the live table for an empty one. The rename is atomic: the bridge never sees a missing table. */
function smpp_backlog_start(): void {
    if (smpp_backlog_state()['exists']) {
        throw new RuntimeException(SMPP_BACKLOG_TABLE . ' already exists: finish it (--run, --drop) first');
    }
    $db = db();
    $db->exec('SET SESSION lock_wait_timeout = 10'); // give up rather than queue every receipt behind a long read
    $db->exec('DROP TABLE IF EXISTS ellsms_smpp_events_new');
    $db->exec('CREATE TABLE ellsms_smpp_events_new LIKE ellsms_smpp_events');
    $next = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM ellsms_smpp_events')->fetchColumn() + SMPP_BACKLOG_ID_GAP;
    $db->exec("ALTER TABLE ellsms_smpp_events_new AUTO_INCREMENT = {$next}");
    set_setting('smpp_backlog_cursor', '');
    $db->exec('RENAME TABLE ellsms_smpp_events TO ' . SMPP_BACKLOG_TABLE . ', ellsms_smpp_events_new TO ellsms_smpp_events');
}

/**
 * Works through the old table from the newest id down, from where the last run stopped.
 *
 * @return array{scanned: int, ours: int, updated: int, foreign: int, mo_kept: int, failed: int}
 */
function smpp_backlog_run(float $budgetSeconds, ?callable $progress = null, int $chunk = 5000): array {
    $stats = ['scanned' => 0, 'ours' => 0, 'updated' => 0, 'foreign' => 0, 'mo_kept' => 0, 'failed' => 0];
    $db = db();
    $state = smpp_backlog_state();
    if (!$state['exists']) throw new RuntimeException('no backlog table: run --start first');
    $min = (int)$db->query('SELECT COALESCE(MIN(id), 0) FROM ' . SMPP_BACKLOG_TABLE)->fetchColumn();
    $deadline = microtime(true) + $budgetSeconds;
    $cursor = $state['cursor'];
    while ($cursor > $min && microtime(true) < $deadline) {
        $from = $cursor - $chunk;
        // 'processing' = claimed at the moment of the swap; applying a receipt again changes nothing.
        $where = "id >= {$from} AND id < {$cursor} AND (processed_at IS NULL OR result = 'processing')";
        $events = $db->query('SELECT id, gateway_id, event_type, message_id, dlr_stat, done_at FROM ' . SMPP_BACKLOG_TABLE . " WHERE {$where} ORDER BY id")->fetchAll();
        $matches = smpp_match_receipts($events);
        foreach ($events as $event) {
            $stats['scanned']++;
            if ($event['event_type'] === 'mo') continue;
            $rows = $matches[(int)$event['id']] ?? null;
            if ($rows === null) {
                $stats['foreign']++;
                continue;
            }
            $stats['ours']++;
            try {
                if (smpp_apply_receipt($event, $rows) === 'updated') $stats['updated']++;
            } catch (Throwable $t) {
                $stats['failed']++;
                Logger::error('gateway.smpp.backlog_event_failed', ['event_id' => $event['id'], 'exception' => $t]);
            }
        }
        $columns = 'id, gateway_id, event_type, source, destination, content, received_at, attempts, created_at';
        $stats['mo_kept'] += (int)$db->exec("INSERT IGNORE INTO ellsms_smpp_events ({$columns}, processed_at, result)
            SELECT {$columns}, NOW(), 'stale_mo' FROM " . SMPP_BACKLOG_TABLE . " WHERE {$where} AND event_type = 'mo'");
        $cursor = $from;
        set_setting('smpp_backlog_cursor', (string)$cursor);
        if ($progress !== null) $progress($stats, $cursor - $min);
        usleep(20000); // leave the database room for sends
    }
    return $stats;
}

/** Drops the old table, only once every row of it has been looked at. */
function smpp_backlog_drop(): void {
    $state = smpp_backlog_state();
    if (!$state['exists']) throw new RuntimeException('no backlog table');
    if (!$state['done']) throw new RuntimeException('not finished: --run it to the end first');
    db()->exec('DROP TABLE ' . SMPP_BACKLOG_TABLE);
    set_setting('smpp_backlog_cursor', '');
}
