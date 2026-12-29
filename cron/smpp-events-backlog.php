<?php
/**
 * ELLSMS — clears a huge ellsms_smpp_events backlog (app/Sms/SmppBacklog.php, docs/smpp-gateway.md).
 *
 *   php cron/smpp-events-backlog.php                      where it stands; changes nothing
 *   php cron/smpp-events-backlog.php --start              swaps the table for an empty one
 *   php cron/smpp-events-backlog.php --run [--minutes=N]  applies the receipts of our messages (default 60; resumable)
 *   php cron/smpp-events-backlog.php --drop               drops the old table once --run has finished it
 */
require_once __DIR__ . '/../app/backend.php';
Logger::setCliMirror(false);

$options = getopt('', ['start', 'run', 'drop', 'minutes:']);
try {
    if (isset($options['start'])) {
        smpp_backlog_start();
        echo "Swapped. New receipts go to an empty table; next: --run\n";
    } elseif (isset($options['run'])) {
        if ((int)db()->query("SELECT GET_LOCK('ellsms_smpp_backlog', 0)")->fetchColumn() !== 1) {
            throw new RuntimeException('another --run is working on it');
        }
        $lastPrint = microtime(true);
        $stats = smpp_backlog_run(max(0.1, (float)($options['minutes'] ?? 60)) * 60, function (array $s, int $left) use (&$lastPrint): void {
            if (microtime(true) - $lastPrint < 10) return;
            $lastPrint = microtime(true);
            printf("scanned %d  ours %d  updated %d  foreign %d  ids left %d\n", $s['scanned'], $s['ours'], $s['updated'], $s['foreign'], max(0, $left));
        });
        foreach ($stats as $key => $n) echo str_pad($key, 10), $n, "\n";
        echo smpp_backlog_state()['done'] ? "Finished; next: --drop\n" : "Time is up; run --run again to continue.\n";
    } elseif (isset($options['drop'])) {
        smpp_backlog_drop();
        echo "Dropped.\n";
    } else {
        $state = smpp_backlog_state();
        echo !$state['exists'] ? "No backlog table. --start creates it.\n"
            : ($state['done'] ? "Finished; --drop removes the old table.\n"
                : sprintf("In progress: ids below %d of %d are left.\n", $state['cursor'], $state['max_id']));
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
