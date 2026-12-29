<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The second web container (docs/zero-downtime-deploy.md) must not drift from the first. */
final class WebContainersTest extends TestCase
{
    /** A service's own block of a compose file, '' when the file does not name it. */
    private function block(string $file, string $service): string
    {
        $yaml = (string)file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        return preg_match('/^  ' . preg_quote($service, '/') . ':.*\n(?:(?:    .*|\s*)\n)*/m', $yaml, $m) ? $m[0] : '';
    }

    public function testEverySettingOfAppIsAlsoSetOnApp2(): void
    {
        $base = $this->block('docker-compose.yml', 'app');
        $second = $this->block('docker-compose.yml', 'app2');
        $this->assertStringContainsString('environment: &app_environment', $base);
        $this->assertStringContainsString('environment: *app_environment', $second);
        foreach (['- ./:/var/www/html', '- ellsms_sessions:/var/lib/php/sessions', 'stop_grace_period: 60s', '- backend_net'] as $shared) {
            $this->assertStringContainsString($shared, $base);
            $this->assertStringContainsString($shared, $second);
        }

        foreach (glob(dirname(__DIR__, 2) . '/docker-compose.*.yml') ?: [] as $path) {
            $file = basename($path);
            if ($this->block($file, 'app') === '') continue;
            $this->assertMatchesRegularExpression('/^  app: &(\w+)$/m', $this->block($file, 'app'), $file);
            preg_match('/^  app: &(\w+)$/m', $this->block($file, 'app'), $m);
            $this->assertStringContainsString("  app2: *{$m[1]}\n", $this->block($file, 'app2'), $file);
        }
    }
}
