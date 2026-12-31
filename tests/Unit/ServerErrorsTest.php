<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/HealthWatchdog.php';

/** app/ServerErrors.php: many 500s, few Telegram messages (docs/server-error-alerts.md). */
final class ServerErrorsTest extends TestCase
{
    private function errors(int $n, string $at, int $t, string $path = '/messages/new'): array
    {
        return array_fill(0, $n, ['t' => $t, 'method' => 'GET', 'path' => $path, 'what' => 'PDOException: gone away', 'at' => $at, 'rid' => 'abc123']);
    }

    public function testAHundredErrorsMakeOneMessage(): void
    {
        [$s, $m] = \server_errors_fold([], [...$this->errors(97, 'app/a.php:1', 990), ...$this->errors(3, 'app/b.php:2', 995)], 1000, 600);
        $this->assertStringContainsString('100 خطای ۵۰۰', $m);
        $this->assertStringContainsString('97 بار، PDOException: gone away', $m);
        $this->assertStringContainsString("محل: app/a.php:1\nصفحه: GET /messages/new\nکد پیگیری: abc123", $m);
        $this->assertSame([], $s['groups']);
    }

    /** A page failing every minute for a day: the messages thin out to one an hour. */
    public function testAKnownErrorThatGoesOnIsToldLessAndLessOften(): void
    {
        $s = [];
        $sent = [];
        for ($t = 0; $t < 86400; $t += 60) {
            [$s, $m] = \server_errors_fold($s, $this->errors(5, 'app/a.php:1', 100000 + $t), 100000 + $t, 600);
            if ($m !== null) $sent[] = $t;
        }
        $this->assertSame([0, 600, 1800, 4200, 7800], array_slice($sent, 0, 5));
        $this->assertLessThan(30, count($sent));

        // A new kind does not wait for the hour.
        $now = 100000 + end($sent) + 660;
        [, $m] = \server_errors_fold(['last_sent' => $now - 660] + $s, $this->errors(1, 'app/new.php:9', $now), $now, 600);
        $this->assertStringContainsString('🆕 1 بار', $m);
    }

    public function testErrorsWithoutAPlaceAreGroupedByAddressAndTheListIsBounded(): void
    {
        $records = [...$this->errors(1, '', 1, '/x/12'), ...$this->errors(1, '', 1, '/x/13')];
        [, $m] = \server_errors_fold([], $records, 1000, 600);
        $this->assertStringContainsString('2 بار', $m);

        $records = [];
        for ($i = 0; $i < 300; $i++) $records = [...$records, ...$this->errors(1, "app/f.php:{$i}", 1)];
        [, $m] = \server_errors_fold([], $records, 1000, 600);
        $this->assertStringContainsString('300 خطای', $m);
        $this->assertLessThan(3500, mb_strlen($m));
    }

    public function testTheLineHasNoPhoneNumberOrPasswordAndIsReadOnce(): void
    {
        $spool = sys_get_temp_dir() . '/ellsms_500_' . bin2hex(random_bytes(6)) . '/spool.jsonl';
        putenv('SERVER_ERRORS_SPOOL=' . $spool);
        try {
            \ServerErrors::note('app.x', ['exception' => ['exception' => 'PDOException', 'message' => "Duplicate entry '09121234567' password=abc", 'file' => APP_ROOT . '/app/x.php', 'line' => 7]]);
            \ServerErrors::record('POST', '/contacts?mobile=0912', 'rid1');
            [$r] = \server_errors_drain();
            $this->assertSame(['/contacts', "PDOException: Duplicate entry '***' password=***", 'app/x.php:7'], [$r['path'], $r['what'], $r['at']]);
            $this->assertSame([], \server_errors_drain());
        } finally {
            putenv('SERVER_ERRORS_SPOOL');
            @unlink($spool);
            @rmdir(dirname($spool));
        }
    }
}
