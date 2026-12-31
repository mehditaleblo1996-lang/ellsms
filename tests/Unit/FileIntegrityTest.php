<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/FileIntegrity.php';

/** app/FileIntegrity.php: project files changed outside a deploy (docs/file-integrity.md). */
final class FileIntegrityTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ellsms_integrity_' . bin2hex(random_bytes(6));
        foreach (['.git', 'app', 'storage', 'public/assets/img/slides'] as $d) mkdir($this->root . '/' . $d, 0777, true);
        file_put_contents($this->root . '/app/A.php', 'a');
        file_put_contents(\file_integrity_manifest_path($this->root), '100644 blob ' . \file_integrity_hash($this->root . '/app/A.php') . "\tapp/A.php\0");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testUploadsAndRuntimeFilesAreNotChangesButAScriptAmongThemIs(): void
    {
        foreach (['public/assets/img/slides/1.webp', 'storage/x.log', 'notes.txt'] as $f) file_put_contents($this->root . '/' . $f, 'x');
        $this->assertSame([], \file_integrity_changes($this->root));

        foreach (['public/assets/img/slides/1.php', 'public/.htaccess', 'shell.php'] as $f) file_put_contents($this->root . '/' . $f, 'x');
        symlink('/etc/passwd', $this->root . '/public/assets/img/slides/link.png');
        $this->assertSame(['public/.htaccess', 'public/assets/img/slides/1.php', 'public/assets/img/slides/link.png', 'shell.php'],
            array_keys(\file_integrity_changes($this->root)));
    }

    public function testAnAcceptedChangeIsReportedAgainOnlyWhenTheFileChangesOnceMore(): void
    {
        file_put_contents($this->root . '/app/A.php', 'b');
        $this->assertCount(1, \file_integrity_accept($this->root));
        $this->assertSame([], \file_integrity_changes($this->root));
        file_put_contents($this->root . '/app/A.php', 'c');
        $this->assertCount(1, \file_integrity_changes($this->root));
    }

    public function testOneMessagePerChangeThenADailyReminderThenResolved(): void
    {
        $many = [];
        for ($i = 0; $i < 40; $i++) $many["app/f{$i}.php"] = 'changed:x';
        $many['public/shell.php'] = 'added:y';

        [$s, $m] = \file_integrity_fold([], $many, 1000);
        $this->assertNull($m, 'a deploy in progress: wait for the second pass');
        [$s, $m] = \file_integrity_fold($s, $many, 1060);
        $this->assertStringContainsString('41 فایل', $m);
        $this->assertStringContainsString("فایل تازه: public/shell.php\n• تغییرکرده", $m, 'new files first');
        $this->assertStringContainsString('… و 26 فایل دیگر', $m);
        [$s, $m] = \file_integrity_fold($s, $many, 1120);
        $this->assertNull($m, 'told once');

        $many['public/shell.php'] = 'added:z';
        [$s] = \file_integrity_fold($s, $many, 1180);
        [$s, $m] = \file_integrity_fold($s, $many, 1240);
        $this->assertStringContainsString("1 فایل", $m, 'only what is new');

        [$s, $m] = \file_integrity_fold($s, $many, 1240 + 86400);
        $this->assertStringContainsString('هنوز 41 فایل', $m);
        [$s, $m] = \file_integrity_fold($s, [], 90000);
        $this->assertStringContainsString('✅', $m);
        [, $m] = \file_integrity_fold($s, [], 90060);
        $this->assertNull($m);
    }

    public function testAMissingListIsQuietBeforeTheFirstDeployAndAnAlertAfterwards(): void
    {
        [$s, $m] = \file_integrity_fold([], null, 1);
        $this->assertNull($m);
        [$s] = \file_integrity_fold($s, [], 2);
        [$s] = \file_integrity_fold($s, null, 3);
        [, $m] = \file_integrity_fold($s, null, 4);
        $this->assertStringContainsString('.git/ellsms-files.manifest', $m);
    }
}
