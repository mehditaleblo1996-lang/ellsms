<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The designed error pages (app/Support/ErrorPage.php, public/error.php; docs/error-pages.md). */
final class ErrorPageTest extends TestCase
{
    /** Runs PHP code in its own process, since error_page() ends the request. */
    private function runCode(string $code): string
    {
        return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($code) . ' 2>&1');
    }

    private function load(string $file): string
    {
        return 'require ' . var_export(dirname(__DIR__, 2) . $file, true) . ';';
    }

    public function testEachStatusHasItsOwnPageAndUnknownOnesFallBack(): void
    {
        $this->assertStringContainsString('<h1>اینجا هیچی نیست</h1>', \ErrorPage::html(404));
        $this->assertStringContainsString('<span>۴۰۳</span>', \ErrorPage::html(403));
        $this->assertStringContainsString('<span>۴۱۸</span>', \ErrorPage::html(418));
        $this->assertSame(\ErrorPage::defaultMessage(500), \ErrorPage::defaultMessage(599));
    }

    public function testMessageDetailAndRequestIdAreEscaped(): void
    {
        $x = '<script>alert(1)</script>';
        $html = \ErrorPage::html(500, $x, ['title' => $x, 'request_id' => $x, 'detail' => $x, 'action' => ['/"' . $x, $x]]);
        $this->assertStringNotContainsString($x, $html);
        $this->assertStringNotContainsString('/"&lt;', $html);
    }

    public function testABrowserGetsThePageAndOtherClientsTheBareMessage(): void
    {
        $call = $this->load('/app/Support/ErrorPage.php') . 'error_page(404, "پیدا نشد.");';
        $this->assertSame('پیدا نشد.', $this->runCode($call));
        $this->assertStringContainsString('<p class="ep-msg">پیدا نشد.</p>', $this->runCode('$_SERVER["HTTP_ACCEPT"] = "text/html,*/*";' . $call));
    }

    /** @return array<string, array{string, string, string}> */
    public static function apacheErrors(): array
    {
        return [
            'forbidden file'        => ['403', '/.env', 'ep-main'],
            'opened directly'       => ['', '/error.php', '<span>۴۰۴</span>'],
            'rewritten (200)'       => ['200', '/error.php', '<span>۴۰۴</span>'],
            'unknown API address'   => ['404', '/api/nothing', '{"error":{"code":"not_found"'],
        ];
    }

    #[DataProvider('apacheErrors')]
    public function testErrorDocumentTarget(string $redirectStatus, string $uri, string $expected): void
    {
        $code = '$_SERVER["HTTP_ACCEPT"] = "text/html"; $_SERVER["REQUEST_URI"] = ' . var_export($uri, true) . ';'
            . ($redirectStatus !== '' ? '$_SERVER["REDIRECT_STATUS"] = "' . $redirectStatus . '";' : '')
            . $this->load('/public/error.php');
        $this->assertStringContainsString($expected, $this->runCode($code));
    }

    public function testApacheUsesThePageAndItSkipsTheRequestPrelude(): void
    {
        $root = dirname(__DIR__, 2);
        $conf = (string)file_get_contents($root . '/docker/apache-clean-urls.conf');
        foreach ([403, 404, 500, 503] as $status) {
            $this->assertStringContainsString("ErrorDocument {$status} /error.php", $conf);
        }
        $this->assertStringContainsString("!== 'error.php'", (string)file_get_contents($root . '/app/Support/AuditPrepend.php'));
    }

    /** A bare exit('message') after an error status is what these pages replaced; keep it from returning. */
    public function testNoPageEndsOnABareMessage(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (array_merge(glob($root . '/public/*.php') ?: [], glob($root . '/app/*.php') ?: []) as $file) {
            if (preg_match('/http_response_code\([45]\d\d\);\s*exit\([\'"]/', (string)file_get_contents($file))) {
                $found[] = basename($file);
            }
        }
        $this->assertSame([], $found, 'use error_page() instead of http_response_code() + exit()');
    }
}
