<?php
/**
 * ELLSMS — project files compared with the last deploy (app/FileIntegrity.php, docs/file-integrity.md).
 * The health watchdog does this by itself every minute; this is the same check by hand.
 *
 *   php cron/file-integrity.php           # list the differences; exit 1 when there are any
 *   php cron/file-integrity.php --accept  # they are wanted: do not report them again
 */
declare(strict_types=1);

require_once __DIR__ . '/../app/FileIntegrity.php';

$root = dirname(__DIR__);
$accept = in_array('--accept', $argv ?? [], true);
$changes = $accept ? file_integrity_accept($root) : file_integrity_changes($root);
if ($changes === null) {
    echo "No list of files yet: ./deploy.sh writes it.\n";
    exit(0);
}
foreach ($changes as $path => $change) {
    printf("%-8s %s\n", explode(':', $change)[0], $path);
}
echo $accept ? count($changes) . " difference(s) accepted.\n" : count($changes) . " difference(s) from the last deploy.\n";
exit($accept || $changes === [] ? 0 : 1);
