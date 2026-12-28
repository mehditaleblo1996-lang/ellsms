<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * A throwaway `php -S` over public/ for a page test: a separate process with its own database
 * connection, so the test commits its fixtures and removes them in tearDown().
 */
trait HttpServer
{
    private $serverProc = null;
    private int $port = 0;
    private string $sessionDir = '';

    private function startServer(int $basePort): void
    {
        $this->sessionDir = sys_get_temp_dir() . '/ellsms_http_sess_' . bin2hex(random_bytes(6));
        mkdir($this->sessionDir, 0700, true);
        $this->port = $basePort + random_int(0, 90);
        $env = ['APP_ENV' => 'testing'];
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASS'] as $key) {
            $env['BACKEND_DB_' . $key] = (string)getenv('BACKEND_DB_' . $key);
        }
        $this->serverProc = proc_open(
            [PHP_BINARY, '-d', 'session.save_path=' . $this->sessionDir, '-S', "127.0.0.1:{$this->port}", '-t', dirname(__DIR__, 2) . '/public'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env
        );
        for ($i = 0; $i < 60; $i++) {
            usleep(100000);
            $conn = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            if ($conn) { fclose($conn); return; }
        }
        $this->fail('the throwaway server never accepted a connection');
    }

    private function stopServer(): void
    {
        if ($this->serverProc !== null) {
            proc_terminate($this->serverProc);
            proc_close($this->serverProc);
            $this->serverProc = null;
        }
        // Empty when setUp() failed before startServer(): '' . '/*' would unlink the root's /bin, /lib, … symlinks.
        if ($this->sessionDir === '') return;
        foreach (glob($this->sessionDir . '/*') ?: [] as $file) { @unlink($file); }
        @rmdir($this->sessionDir);
        $this->sessionDir = '';
    }

    private function commitUser(string $prefix, bool $isAdmin): int
    {
        db()->prepare('INSERT INTO user_ (username, active, deleted) VALUES (?,1,0)')->execute([$prefix . bin2hex(random_bytes(5))]);
        $id = (int)db()->lastInsertId();
        db()->prepare('INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator) VALUES (?,1,?,?)')->execute([$id, $isAdmin ? 1 : 0, '5000']);
        return $id;
    }

    private function sessionFor(int $userId, ?int $organizationId = null): string
    {
        $data = ['uid' => $userId, '_created_at' => time(), '_last_activity' => time()] + ($organizationId !== null ? ['organization_id' => $organizationId] : []);
        $sid = bin2hex(random_bytes(16));
        $encoded = '';
        foreach ($data as $key => $value) { $encoded .= $key . '|' . serialize($value); }
        file_put_contents($this->sessionDir . '/sess_' . $sid, $encoded);
        return $sid;
    }

    /** @return array{code:int, headers:string, body:string} */
    private function request(string $method, string $path, string $sessionId, array $post = []): array
    {
        $ch = curl_init("http://127.0.0.1:{$this->port}{$path}");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_COOKIE => 'ELLSMS_SESSION=' . $sessionId]
            + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)] : []));
        $raw = (string)curl_exec($ch);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'headers' => substr($raw, 0, $size), 'body' => substr($raw, $size)];
    }
}
