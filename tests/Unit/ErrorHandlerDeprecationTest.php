<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** A deprecated call in a loop must not write one log line per iteration (app/Support/ErrorHandler.php). */
final class ErrorHandlerDeprecationTest extends TestCase
{
    public function testADeprecationIsLoggedOncePerPlaceButWarningsEveryTime(): void
    {
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/app/bootstrap.php', true) . ';'
            . 'for ($i = 0; $i < 3; $i++) { ErrorHandler::handleError(E_DEPRECATED, "old call", "a.php", 1); }'
            . 'ErrorHandler::handleError(E_DEPRECATED, "old call", "a.php", 2);'
            . 'for ($i = 0; $i < 3; $i++) { ErrorHandler::handleError(E_WARNING, "bad thing", "a.php", 1); }';
        $out = (string)shell_exec('LOG_LEVEL=debug ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
        $this->assertSame(2, substr_count($out, 'old call'), $out);
        $this->assertSame(3, substr_count($out, 'bad thing'), $out);
    }
}
