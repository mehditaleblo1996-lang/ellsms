<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * /sms/url_send.html (docs/api-traffic-and-pressure.md): the right password is not limited, guessing is.
 * An invalid destination (-4) is answered after the sign-in and before any send, so nothing is sent.
 */
final class UrlSendRateLimitHttpTest extends TestCase
{
    private $server = null;
    private int $port;
    private int $userId;
    private string $username;

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();
        $this->username = 'urlsend_' . bin2hex(random_bytes(4));
        db()->prepare('INSERT INTO user_ (username, password, active, deleted) VALUES (?, ?, 1, 0)')->execute([$this->username, backend_hash_password('right-pass1')]);
        $this->userId = (int)db()->lastInsertId();
        db()->prepare('INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator) VALUES (?, 1, 0, ?)')->execute([$this->userId, '']);
        db()->exec("DELETE FROM ellsms_rate_limits WHERE bucket LIKE 'api_send%'");
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        db()->exec("DELETE FROM ellsms_rate_limits WHERE bucket LIKE 'api_send%'");
        db()->prepare('DELETE FROM ellsms_api_traffic WHERE user_id = ?')->execute([$this->userId]);
        db()->prepare('DELETE FROM ellsms_meta WHERE user_id = ?')->execute([$this->userId]);
        db()->prepare('DELETE FROM user_ WHERE id = ?')->execute([$this->userId]);
    }

    private function start(string $mode): void
    {
        $this->port = random_int(20100, 20900);
        $env = ['APP_ENV' => 'testing', 'API_RATE_LIMIT_MODE' => $mode, 'RATE_LIMIT_API_SEND_MAX' => '3'];
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASS'] as $k) {
            $env["BACKEND_DB_{$k}"] = (string)getenv("BACKEND_DB_{$k}");
        }
        $public = dirname(__DIR__, 2) . '/public';
        // The built-in server would serve .html as a static file; as the router script it runs as PHP.
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $public, $public . '/sms/url_send.html'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
        for ($i = 0; $i < 40; $i++) {
            usleep(100000);
            if ($c = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.2)) {
                fclose($c);
                return;
            }
        }
        $this->fail('server did not start');
    }

    /** @return array{0: int, 1: ?int} HTTP status and error_code */
    private function send(string $password): array
    {
        $ch = curl_init('http://127.0.0.1:' . $this->port . '/sms/url_send.html');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_POSTFIELDS => http_build_query([
            'username' => $this->username, 'password' => $password, 'originator' => '5000', 'destination' => 'x', 'content' => 'hi'])]);
        $body = curl_exec($ch);
        return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode((string)$body, true)['error_code'] ?? null];
    }

    public function testTheRightPasswordIsNotLimitedButGuessingIs(): void
    {
        $this->start('alert');
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame([200, -4], $this->send('right-pass1'));
        }
        $st = db()->prepare('SELECT SUM(requests) FROM ellsms_api_traffic WHERE api_key_id = 0 AND user_id = ?');
        $st->execute([$this->userId]);
        $this->assertSame(10, (int)$st->fetchColumn());
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame([200, -2], $this->send('wrong'));
        }
        $this->assertSame([429, -8], $this->send('wrong'));
        $this->assertSame([429, -8], $this->send('right-pass1'), 'a guess that is right must not be told apart');
    }

    public function testEnforceModeCountsEveryRequest(): void
    {
        $this->start('enforce');
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame([200, -4], $this->send('right-pass1'));
        }
        $this->assertSame([429, -8], $this->send('right-pass1'));
    }
}
