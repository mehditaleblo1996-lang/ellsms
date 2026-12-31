<?php
/**
 * ELLSMS — alerts when a project file changes outside a deploy (docs/file-integrity.md).
 *
 * deploy.sh writes `git ls-tree -r -z HEAD` (plus the hash of .env) to .git/ellsms-files.manifest as
 * soon as it has checked the new code out. The health watchdog compares the files on disk with it every
 * pass and tells Telegram about a file that was changed, deleted or added since: an edited page, or a
 * PHP file somebody managed to upload.
 *
 * The list comes from git, not from the disk, so a file already tampered with before a deploy is still
 * reported after it. The web server (www-data) can write neither the code nor .git, so a break-in
 * through the site cannot rewrite the list; somebody with root on the server can.
 */

declare(strict_types=1);

const FILE_INTEGRITY_REMIND_SECONDS = 86400;
const FILE_INTEGRITY_LIST_MAX = 15;
/** Directories searched for files that are not in the list. */
const FILE_INTEGRITY_CODE_DIRS = ['app', 'public', 'cron', 'db', 'docker', 'ops', 'mock'];
/** Where the panel stores what admins upload: pictures and videos may appear there, nothing else. */
const FILE_INTEGRITY_UPLOAD_DIRS = ['public/assets/img/slides/', 'public/assets/video/', 'public/assets/img/landing-video-posters/'];
const FILE_INTEGRITY_UPLOAD_TYPES = '/\.(?:jpe?g|png|webp|gif|mp4|webm|ogv|mov)$/i';

function file_integrity_manifest_path(string $root): string {
    return $root . '/.git/ellsms-files.manifest';
}

function file_integrity_accepted_path(string $root): string {
    return $root . '/.git/ellsms-files.accepted';
}

/** Git's own id of a file's content; '-' when it does not exist, '?' when it cannot be read. */
function file_integrity_hash(string $path): string {
    if (is_link($path)) {
        $content = readlink($path);
    } elseif (is_file($path)) {
        $content = @file_get_contents($path);
    } else {
        return '-';
    }
    return $content === false ? '?' : sha1('blob ' . strlen($content) . "\0" . $content);
}

/** @return array<string,string>|null path => blob id; null when no deploy has written the list yet */
function file_integrity_manifest(string $root): ?array {
    $raw = @file_get_contents(file_integrity_manifest_path($root));
    if ($raw === false || $raw === '') {
        return null;
    }
    $files = [];
    foreach (explode("\0", $raw) as $entry) {
        if (preg_match('/^\d+ blob ([0-9a-f]{40})\t(.+)$/s', $entry, $m)) {
            $files[$m[2]] = $m[1];
        }
    }
    return $files === [] ? null : $files;
}

/** @return list<string> code files on disk that the list does not know, relative to $root */
function file_integrity_unknown_files(string $root, array $manifest): array {
    $found = [];
    foreach (scandir($root) ?: [] as $name) {
        // At the top level only what could run or change how PHP / Compose runs; notes and dumps are not code.
        if (!isset($manifest[$name]) && !is_dir($root . '/' . $name)
            && preg_match('/^\.(?:htaccess|user\.ini)$|\.(?:php\d?|phtml|phar|sh|ya?ml)$/i', $name)) {
            $found[] = $name;
        }
    }
    foreach (FILE_INTEGRITY_CODE_DIRS as $dir) {
        if (!is_dir($root . '/' . $dir)) {
            continue;
        }
        $walk = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($walk as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if (isset($manifest[$path]) || ($dir !== 'public' && str_ends_with($path, '.pyc'))) {
                continue;
            }
            foreach (FILE_INTEGRITY_UPLOAD_DIRS as $uploads) {
                if (str_starts_with($path, $uploads) && !$file->isLink() && preg_match(FILE_INTEGRITY_UPLOAD_TYPES, $path)) {
                    continue 2;
                }
            }
            $found[] = $path;
        }
    }
    return $found;
}

/**
 * What differs from the last deploy, without the changes an operator accepted.
 *
 * @return array<string,string>|null path => "changed:<id>" | "deleted:-" | "added:<id>"; null: no list
 */
function file_integrity_changes(string $root): ?array {
    clearstatcache();
    $manifest = file_integrity_manifest($root);
    if ($manifest === null) {
        return null;
    }
    $changes = [];
    foreach ($manifest as $path => $id) {
        $now = file_integrity_hash($root . '/' . $path);
        if ($now !== $id && $path !== 'vendor') { // vendor: a developer's symlink, replaced by composer
            $changes[$path] = ($now === '-' ? 'deleted:' : 'changed:') . $now;
        }
    }
    foreach (file_integrity_unknown_files($root, $manifest) as $path) {
        $changes[$path] = 'added:' . file_integrity_hash($root . '/' . $path);
    }
    $accepted = json_decode((string)@file_get_contents(file_integrity_accepted_path($root)), true);
    foreach (is_array($accepted) ? $accepted : [] as $path => $change) {
        if (($changes[$path] ?? null) === $change) {
            unset($changes[$path]);
        }
    }
    ksort($changes);
    return $changes;
}

/** Records today's differences as wanted: they are not reported again unless they change once more. */
function file_integrity_accept(string $root): array {
    $changes = file_integrity_changes($root) ?? [];
    $file = file_integrity_accepted_path($root);
    $old = json_decode((string)@file_get_contents($file), true);
    $all = $changes + (is_array($old) ? $old : []);
    if (@file_put_contents($file, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
        throw new RuntimeException("cannot write {$file} (run it as root)");
    }
    return $changes;
}

/** @param array<string,string> $changes */
function file_integrity_list_text(array $changes): string {
    $labels = ['added' => 'فایل تازه', 'changed' => 'تغییرکرده', 'deleted' => 'حذف‌شده'];
    $lines = [];
    // New files first: an uploaded PHP file is the usual sign of a break-in.
    foreach ($labels as $kind => $label) {
        foreach ($changes as $path => $change) {
            if (str_starts_with($change, $kind . ':')) {
                $lines[] = "• {$label}: {$path}";
            }
        }
    }
    $more = count($lines) - FILE_INTEGRITY_LIST_MAX;
    return implode("\n", array_slice($lines, 0, FILE_INTEGRITY_LIST_MAX)) . ($more > 0 ? "\n… و {$more} فایل دیگر" : '');
}

/**
 * Pure: folds one pass into the state and returns the message to send, if any. A change is reported
 * once, after two passes in a row have seen it (a deploy writes its files a moment before the list);
 * all the files of one pass share one message. What stays different is repeated once a day.
 *
 * @param array{seen?:array,known?:array,last_sent?:int,listed?:bool} $state
 * @param array<string,string>|null $changes file_integrity_changes()
 * @return array{0:array, 1:?string}
 */
function file_integrity_fold(array $state, ?array $changes, int $now): array {
    if ($changes === null) {
        if (empty($state['listed'])) {
            return [$state, null]; // no deploy with this feature yet
        }
        $changes = ['.git/ellsms-files.manifest' => 'deleted:-'];
    } else {
        $state['listed'] = true;
    }
    $seen = $state['seen'] ?? [];
    $known = array_intersect_key($state['known'] ?? [], $changes);
    $new = array_filter($changes, static fn(string $c, string $p): bool => ($seen[$p] ?? null) === $c && ($known[$p] ?? null) !== $c, ARRAY_FILTER_USE_BOTH);
    $hadKnown = ($state['known'] ?? []) !== [];
    $state['seen'] = $changes;
    $state['known'] = $new + $known;

    if ($new !== []) {
        $state['last_sent'] = $now;
        return [$state, '🚨 تغییر فایل‌های پروژه بیرون از دیپلوی' . "\n" . count($new) . " فایل بدون دیپلوی عوض شده است.\n\n"
            . file_integrity_list_text($new)
            . "\n\nاگر کار خودتان نبوده، احتمال نفوذ هست: رمزها را عوض کنید و فایل‌ها را بررسی کنید."
            . "\nاگر کار خودتان بوده، دستور make integrity-accept آن را تأیید می‌کند."];
    }
    if ($hadKnown && $changes === []) {
        return [$state, "✅ دیگر تغییر تأییدنشده‌ای در فایل‌های پروژه نیست"];
    }
    if ($state['known'] !== [] && $now - (int)($state['last_sent'] ?? 0) >= FILE_INTEGRITY_REMIND_SECONDS) {
        $state['last_sent'] = $now;
        return [$state, '🚨 هنوز ' . count($state['known']) . " فایل پروژه با آخرین دیپلوی فرق دارد\n" . file_integrity_list_text($state['known'])
            . "\n\nاگر کار خودتان بوده، دستور make integrity-accept آن را تأیید می‌کند."];
    }
    return [$state, null];
}
