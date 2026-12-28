<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/app/TotpMfa.php';

/**
 * The Android app's API (/api/mobile/v1, public/api/mobile.php, docs/mobile-app.md) end to end over
 * real HTTP against a throwaway `php -S`: sign-in (password, then Google Authenticator), the device
 * token and what ends it (sign-out, removal, password change), the account, menu, dashboard, lines,
 * contacts, tickets, notifications, wallet, reports, scheduling, the one-time web-view hand-off and
 * the admin-only routes.
 */
final class MobileApiHttpTest extends TestCase
{
    private const LINE = '50004000777';
    private const PASSWORD = 'Mobile-Test-Pass-1!';

    /** @var resource|null */
    private static $proc = null;
    private static int $port = 0;
    private static string $tmp = '';
    private static int $userId = 0;
    private static int $adminId = 0;
    private static int $mfaUserId = 0;
    private static int $orgId = 0;
    private static string $username = '';
    private static string $adminName = '';
    private static string $mfaName = '';
    private static string $totpSecret = '';

    public static function setUpBeforeClass(): void
    {
        $self = new self('setUpBeforeClass');
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($self);
        IntegrationTestCase::ensureSchemaLoaded();
        putenv('MFA_MASTER_KEY=' . str_repeat('k', 40));
        $db = db();
        $hash = backend_hash_password(self::PASSWORD);

        $make = static function (string $prefix, int $isAdmin) use ($db, $hash): array {
            $name = $prefix . bin2hex(random_bytes(4));
            $db->prepare('INSERT INTO user_ (username, password, firstname, lastname, mobile, active, deleted) VALUES (?, ?, ?, ?, ?, 1, 0)')
               ->execute([$name, $hash, 'آزمون', 'موبایل', '09120000000']);
            $id = (int)$db->lastInsertId();
            $db->prepare('INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator) VALUES (?, 1, ?, ?)')->execute([$id, $isAdmin, '']);
            return [$id, $name];
        };
        [self::$userId, self::$username] = $make('mob_', 0);
        [self::$adminId, self::$adminName] = $make('mobadm_', 1);
        [self::$mfaUserId, self::$mfaName] = $make('mobmfa_', 0);
        self::$orgId = (int)create_organization(self::$userId, 'Mobile Org ' . bin2hex(random_bytes(3)))['organization_id'];
        $db->prepare('INSERT INTO ellsms_numbers (number, assigned_user_id) VALUES (?, ?)')->execute([self::LINE, self::$userId]);
        wallet_credit(self::$userId, 500000, 'purchase', 'test', 'mobile:' . self::$userId, 'mobile:' . self::$userId);
        $db->prepare('INSERT INTO ellsms_notifications (user_id, organization_id, event_key, title, body, action_url, severity) VALUES (?, ?, ?, ?, ?, ?, ?)')
           ->execute([self::$userId, self::$orgId, 'test.event', 'اعلان آزمایشی', 'متن اعلان', '/index.php', 'info']);
        self::$totpSecret = totp_generate_secret();
        totp_enable_for_user(self::$mfaUserId, self::$totpSecret);

        self::$tmp = sys_get_temp_dir() . '/ellsms_mobile_api_' . bin2hex(random_bytes(5));
        mkdir(self::$tmp, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $sockName = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int)substr($sockName, strrpos($sockName, ':') + 1);
        $env = ['APP_ENV' => 'testing', 'MOBILE_API_ENABLED' => '1', 'SMS_SYNC_MAX_RECIPIENTS' => '5', 'PAYMENT_DEFAULT_GATEWAY' => 'fake', 'MOBILE_API_RATE_LIMIT_PER_MINUTE' => '100000', 'ELLSMS_FAKE_PAYMENT_GATEWAY_ENABLED' => '1', 'MFA_MASTER_KEY' => str_repeat('k', 40), 'RATE_LIMIT_LOGIN_MAX' => '1000'];
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASS'] as $k) $env['BACKEND_DB_' . $k] = (string)getenv('BACKEND_DB_' . $k);
        self::$proc = proc_open(
            [PHP_BINARY, '-d', 'session.save_path=' . self::$tmp, '-S', '127.0.0.1:' . self::$port, '-t', dirname(__DIR__, 2) . '/public', dirname(__DIR__) . '/fixtures/mobile_router.php'],
            // To a file, not pipes nobody reads: a full pipe would block the server mid-suite.
            [1 => ['file', self::$tmp . '/server.log', 'a'], 2 => ['file', self::$tmp . '/server.log', 'a']], $pipes, null, $env + ['PATH' => (string)getenv('PATH')]
        );
        for ($i = 0; $i < 60; $i++) {
            $conn = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.2);
            if ($conn) { fclose($conn); return; }
            usleep(100000);
        }
        $self->fail('mobile API server never came up');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$proc !== null) { proc_terminate(self::$proc); proc_close(self::$proc); }
        if (self::$userId === 0) return;
        $db = db();
        $ids = [self::$userId, self::$adminId, self::$mfaUserId];
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $tickets = $db->prepare("SELECT id FROM ellsms_tickets WHERE user_id IN ({$ph})");
        $tickets->execute($ids);
        foreach ($tickets->fetchAll(\PDO::FETCH_COLUMN) as $t) {
            $db->prepare('DELETE FROM ellsms_ticket_replies WHERE ticket_id = ?')->execute([(int)$t]);
            $db->prepare('DELETE FROM ellsms_tickets WHERE id = ?')->execute([(int)$t]);
        }
        $jobs = $db->prepare("SELECT id FROM ellsms_bulk_jobs WHERE user_id IN ({$ph})");
        $jobs->execute($ids);
        foreach ($jobs->fetchAll(\PDO::FETCH_COLUMN) as $jid) {
            $db->prepare('DELETE FROM ellsms_bulk_items WHERE job_id = ?')->execute([(int)$jid]);
            $db->prepare('DELETE FROM ellsms_bulk_jobs WHERE id = ?')->execute([(int)$jid]);
        }
        $inv = $db->prepare("SELECT id FROM ellsms_invoices WHERE user_id IN ({$ph})");
        $inv->execute($ids);
        foreach ($inv->fetchAll(\PDO::FETCH_COLUMN) as $iid) {
            foreach (['ellsms_invoice_items' => 'invoice_id', 'ellsms_invoices' => 'id'] as $t => $col) {
                try { $db->prepare("DELETE FROM {$t} WHERE {$col} = ?")->execute([(int)$iid]); } catch (\Throwable) {}
            }
        }
        foreach (['ellsms_import_jobs', 'ellsms_mobile_uploads', 'ellsms_payments'] as $t) {
            try { $db->prepare("DELETE FROM {$t} WHERE user_id IN ({$ph})")->execute($ids); } catch (\Throwable) {}
        }
        foreach (['ellsms_mobile_web_codes', 'ellsms_mobile_tokens', 'ellsms_mobile_challenges', 'ellsms_schedule', 'ellsms_contacts', 'ellsms_notifications',
                  'ellsms_wallet_transactions', 'ellsms_wallet_reservations', 'ellsms_wallet_accounts', 'ellsms_audit_log', 'ellsms_totp_mfa', 'ellsms_meta'] as $t) {
            $db->prepare("DELETE FROM {$t} WHERE user_id IN ({$ph})")->execute($ids);
        }
        $db->prepare('DELETE FROM ellsms_numbers WHERE number = ?')->execute([self::LINE]);
        foreach (['ellsms_webhook_events', 'ellsms_organization_memberships', 'ellsms_wallet_accounts'] as $t) {
            $db->prepare("DELETE FROM {$t} WHERE organization_id = ?")->execute([self::$orgId]);
        }
        $db->prepare('DELETE FROM ellsms_organizations WHERE id = ?')->execute([self::$orgId]);
        $db->prepare("DELETE FROM user_ WHERE id IN ({$ph})")->execute($ids);
        foreach (self::$tmp === '' ? [] : (glob(self::$tmp . '/*') ?: []) as $f) @unlink($f);
        @rmdir(self::$tmp);
    }

    /** @return array{code:int, json:array, headers:string} */
    private function call(string $method, string $path, ?array $body = null, ?string $token = null, string $ua = 'Mozilla/5.0 EllsmsApp/1.0 (test)'): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        $headers = ['Accept: application/json', 'User-Agent: ' . $ua];
        if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HEADER => true];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $text = substr($raw, $headerSize);
        return ['code' => $code, 'json' => json_decode($text, true) ?? ['raw' => $text], 'headers' => substr($raw, 0, $headerSize)];
    }

    private function api(string $method, string $path, ?array $body = null, ?string $token = null): array
    {
        return $this->call($method, '/api/mobile/v1' . $path, $body, $token);
    }

    private function login(string $username): string
    {
        $r = $this->api('POST', '/auth/login', ['username' => $username, 'password' => self::PASSWORD, 'device_name' => 'Pixel Test', 'app_version' => '1.0.0']);
        self::assertSame(200, $r['code'], json_encode($r['json'], JSON_UNESCAPED_UNICODE));
        self::assertSame('ok', $r['json']['data']['status']);
        return (string)$r['json']['data']['token'];
    }

    public function testInfoAndPasswordSignIn(): void
    {
        $info = $this->api('GET', '/info');
        self::assertSame(200, $info['code']);
        self::assertNotSame('', $info['json']['data']['name']);

        $bad = $this->api('POST', '/auth/login', ['username' => self::$username, 'password' => 'wrong']);
        self::assertSame(401, $bad['code']);
        self::assertSame('unauthenticated', $bad['json']['error']['code']);

        $missing = $this->api('GET', '/me');
        self::assertSame(401, $missing['code']);

        $token = $this->login(self::$username);
        self::assertMatchesRegularExpression('/^ellm_[0-9a-f]{64}$/', $token);
        $me = $this->api('GET', '/me', null, $token);
        self::assertSame(200, $me['code']);
        self::assertSame(self::$username, $me['json']['data']['username']);
        self::assertFalse($me['json']['data']['is_admin']);
        self::assertSame(500000, $me['json']['data']['balance']['available']);
        self::assertTrue($me['json']['data']['features']['contacts']);
        self::assertTrue($me['json']['data']['features']['tickets']);

        $menu = $this->api('GET', '/menu', null, $token);
        self::assertSame(200, $menu['code']);
        $keys = [];
        foreach ($menu['json']['data']['groups'] as $g) foreach ($g['items'] as $item) $keys[] = $item['key'];
        self::assertContains('dashboard', $keys);
        self::assertContains('contacts', $keys);
        self::assertNotContains('users', $keys, 'a customer never sees admin menus');
    }

    public function testAccountScreens(): void
    {
        $token = $this->login(self::$username);

        $dash = $this->api('GET', '/dashboard', null, $token);
        self::assertSame(200, $dash['code'], json_encode($dash['json'], JSON_UNESCAPED_UNICODE));
        self::assertCount(7, $dash['json']['data']['days']);
        $month = $this->api('GET', '/dashboard?days=30', null, $token);
        self::assertSame(200, $month['code']);
        self::assertCount(30, $month['json']['data']['days'], 'the chart\'s 30-day range');
        self::assertCount(7, $this->api('GET', '/dashboard?days=9999', null, $token)['json']['data']['days'], 'other ranges fall back to 7');

        $lines = $this->api('GET', '/lines', null, $token);
        self::assertSame(200, $lines['code']);
        self::assertContains(self::LINE, array_column($lines['json']['data']['lines'], 'number'));

        $wallet = $this->api('GET', '/wallet', null, $token);
        self::assertSame(200, $wallet['code'], json_encode($wallet['json'], JSON_UNESCAPED_UNICODE));
        self::assertSame(500000, $wallet['json']['data']['balance']['available']);

        $notes = $this->api('GET', '/notifications', null, $token);
        self::assertSame(200, $notes['code']);
        self::assertSame('اعلان آزمایشی', $notes['json']['data']['notifications'][0]['title']);
        self::assertSame(1, $notes['json']['meta']['unread']);
        $poll = $this->api('GET', '/poll?notification_id=0&inbound_id=0', null, $token);
        self::assertSame(200, $poll['code']);
        self::assertGreaterThan(0, $poll['json']['data']['notification_id']);
        self::assertSame(200, $this->api('POST', '/notifications/read-all', [], $token)['code']);
        self::assertSame(0, $this->api('GET', '/me', null, $token)['json']['data']['unread_notifications']);

        $sent = $this->api('GET', '/messages/sent?from=' . date('Y-m-d', strtotime('-7 days')) . '&to=' . date('Y-m-d'), null, $token);
        self::assertSame(200, $sent['code'], json_encode($sent['json'], JSON_UNESCAPED_UNICODE));
        self::assertIsArray($sent['json']['data']['messages']);
        $received = $this->api('GET', '/messages/received', null, $token);
        self::assertSame(200, $received['code'], json_encode($received['json'], JSON_UNESCAPED_UNICODE));

        $devices = $this->api('GET', '/devices', null, $token);
        self::assertSame(200, $devices['code']);
        self::assertContains(true, array_column($devices['json']['data']['devices'], 'current'));
    }

    public function testContactsAndTickets(): void
    {
        $token = $this->login(self::$username);
        $add = $this->api('POST', '/contacts', ['name' => 'علی', 'mobile' => '۰۹۱۲۳۴۵۶۷۸۹', 'group' => 'مشتریان'], $token);
        self::assertSame(201, $add['code'], json_encode($add['json'], JSON_UNESCAPED_UNICODE));
        $id = (int)$add['json']['data']['id'];
        self::assertSame(409, $this->api('POST', '/contacts', ['name' => 'علی', 'mobile' => '09123456789', 'group' => 'مشتریان'], $token)['code']);
        self::assertSame(422, $this->api('POST', '/contacts', ['name' => 'x', 'mobile' => '123'], $token)['code']);

        $list = $this->api('GET', '/contacts?q=0912345', null, $token);
        self::assertSame(200, $list['code']);
        self::assertSame($id, $list['json']['data']['contacts'][0]['id']);
        self::assertSame('مشتریان', $list['json']['data']['groups'][0]['name']);

        self::assertSame(200, $this->api('PATCH', '/contacts/' . $id, ['name' => 'علی رضایی', 'mobile' => '09123456789', 'group' => 'ویژه'], $token)['code']);
        self::assertSame(200, $this->api('DELETE', '/contacts/' . $id, null, $token)['code']);
        self::assertSame(404, $this->api('DELETE', '/contacts/' . $id, null, $token)['code']);

        $ticket = $this->api('POST', '/tickets', ['subject' => 'سؤال', 'body' => 'متن تیکت'], $token);
        self::assertSame(201, $ticket['code'], json_encode($ticket['json'], JSON_UNESCAPED_UNICODE));
        $tid = (int)$ticket['json']['data']['id'];
        self::assertSame(201, $this->api('POST', "/tickets/{$tid}/reply", ['body' => 'پاسخ دوم'], $token)['code']);
        $detail = $this->api('GET', "/tickets/{$tid}", null, $token);
        self::assertSame(200, $detail['code']);
        self::assertCount(2, $detail['json']['data']['replies']);
        self::assertTrue($detail['json']['data']['replies'][0]['mine']);
        self::assertSame(403, $this->api('POST', "/tickets/{$tid}/status", ['status' => 'closed'], $token)['code'], 'only admins set a status');

        $admin = $this->login(self::$adminName);
        self::assertSame(200, $this->api('POST', "/tickets/{$tid}/status", ['status' => 'closed'], $admin)['code']);
        self::assertSame(200, $this->api('GET', "/tickets/{$tid}", null, $admin)['code'], 'admins read every ticket');

        // A platform admin's reply never shows the admin's name.
        self::assertSame(201, $this->api('POST', "/tickets/{$tid}/reply", ['body' => 'پاسخ مدیر'], $admin)['code']);
        $reply = $this->api('GET', "/tickets/{$tid}", null, $token)['json']['data']['replies'][2];
        self::assertTrue($reply['is_support']);
        self::assertSame('واحد پشتیبانی', $reply['username']);
        self::assertSame('', $reply['role']);
    }

    public function testSendingValidationAndScheduling(): void
    {
        $token = $this->login(self::$username);
        $empty = $this->api('POST', '/send', ['originator' => self::LINE, 'destinations' => ['09121111111'], 'content' => ''], $token);
        self::assertSame(422, $empty['code']);
        self::assertSame('متن پیام خالی است.', $empty['json']['error']['message']);
        $noDest = $this->api('POST', '/send', ['originator' => self::LINE, 'destinations' => ['12'], 'content' => 'سلام'], $token);
        self::assertSame(422, $noDest['code']);

        $at = (new \DateTimeImmutable('+2 days', new \DateTimeZone('Asia/Tehran')))->format('Y-m-d H:i');
        $scheduled = $this->api('POST', '/send', ['originator' => self::LINE, 'destinations' => ['09121111111', '09122222222'], 'content' => 'پیام زمان‌بندی‌شده', 'schedule_at' => $at], $token);
        self::assertContains($scheduled['code'], [201, 403], json_encode($scheduled['json'], JSON_UNESCAPED_UNICODE));
        if ($scheduled['code'] === 201) {
            self::assertSame('scheduled', $scheduled['json']['data']['status']);
            $list = $this->api('GET', '/schedules', null, $token);
            self::assertSame(200, $list['code']);
            $sid = (int)$list['json']['data']['schedules'][0]['id'];
            self::assertSame(2, $list['json']['data']['schedules'][0]['recipients']);
            self::assertSame(200, $this->api('POST', "/schedules/{$sid}/cancel", [], $token)['code']);
            self::assertSame(404, $this->api('POST', "/schedules/{$sid}/cancel", [], $token)['code']);
        }
        $past = $this->api('POST', '/send', ['originator' => self::LINE, 'destinations' => ['09121111111'], 'content' => 'x', 'schedule_at' => '2020-01-01 10:00'], $token);
        self::assertContains($past['code'], [422, 403]);
    }

    public function testWebHandOffOpensThePanelOnceOnly(): void
    {
        $token = $this->login(self::$username);
        $grant = $this->api('POST', '/web-session', ['path' => '/contacts.php'], $token);
        self::assertSame(200, $grant['code']);
        $url = (string)$grant['json']['data']['url'];
        self::assertStringStartsWith('/mobile/sso?code=', $url);

        // An ordinary browser (no EllsmsApp/ marker) is refused, and the code stays unused.
        $browser = $this->call('GET', $url, null, null, 'Mozilla/5.0 (Linux; Android 14) Chrome/130');
        self::assertSame(302, $browser['code']);
        self::assertMatchesRegularExpression('#Location: \S*/login#i', $browser['headers']);

        $first = $this->call('GET', $url);
        self::assertSame(302, $first['code']);
        self::assertMatchesRegularExpression('#Location: (/contacts\.php|http://127\.0\.0\.1:\d+/contacts\.php)#i', $first['headers']);
        self::assertStringContainsString('ELLSMS_SESSION=', $first['headers']);

        $again = $this->call('GET', $url);
        self::assertSame(302, $again['code']);
        self::assertMatchesRegularExpression('#Location: \S*/login#i', $again['headers']);

        $offsite = $this->api('POST', '/web-session', ['path' => 'https://evil.example/x'], $token);
        $code = substr((string)$offsite['json']['data']['url'], strlen('/mobile/sso?code='));
        $row = db()->prepare('SELECT target FROM ellsms_mobile_web_codes WHERE code_hash = ?');
        $row->execute([hash('sha256', $code)]);
        self::assertSame('/dashboard', $row->fetchColumn(), 'only local paths are opened');
    }

    public function testTotpSecondStep(): void
    {
        $r = $this->api('POST', '/auth/login', ['username' => self::$mfaName, 'password' => self::PASSWORD, 'device_name' => 'Galaxy']);
        self::assertSame(200, $r['code'], json_encode($r['json'], JSON_UNESCAPED_UNICODE));
        self::assertSame('mfa_required', $r['json']['data']['status']);
        self::assertSame('totp', $r['json']['data']['method']);
        $challenge = (string)$r['json']['data']['challenge'];

        $wrong = $this->api('POST', '/auth/mfa/verify', ['challenge' => $challenge, 'method' => 'totp', 'code' => '000000']);
        self::assertSame(422, $wrong['code']);
        $code = totp_code_for_step(self::$totpSecret, intdiv(time(), 30));
        $ok = $this->api('POST', '/auth/mfa/verify', ['challenge' => $challenge, 'method' => 'totp', 'code' => $code]);
        self::assertSame(200, $ok['code'], json_encode($ok['json'], JSON_UNESCAPED_UNICODE));
        $token = (string)$ok['json']['data']['token'];
        self::assertSame(self::$mfaName, $this->api('GET', '/me', null, $token)['json']['data']['username']);
        $reuse = $this->api('POST', '/auth/mfa/verify', ['challenge' => $challenge, 'method' => 'totp', 'code' => $code]);
        self::assertSame(401, $reuse['code'], 'a challenge signs in once');
    }

    public function testWhatEndsAToken(): void
    {
        $a = $this->login(self::$username);
        $b = $this->login(self::$username);
        self::assertSame(200, $this->api('POST', '/auth/logout', [], $a)['code']);
        self::assertSame(401, $this->api('GET', '/me', null, $a)['code']);

        $devices = $this->api('GET', '/devices', null, $b)['json']['data']['devices'];
        $c = $this->login(self::$username);
        $cId = 0;
        foreach ($this->api('GET', '/devices', null, $c)['json']['data']['devices'] as $d) if ($d['current']) $cId = $d['id'];
        self::assertSame(200, $this->api('DELETE', '/devices/' . $cId, null, $b)['code']);
        self::assertSame(401, $this->api('GET', '/me', null, $c)['code']);
        self::assertNotEmpty($devices);

        // A password change (app/PasswordSecurity.php bumps password_version) ends every device.
        db()->prepare('UPDATE ellsms_meta SET password_version = password_version + 1 WHERE user_id = ?')->execute([self::$userId]);
        self::assertSame(401, $this->api('GET', '/me', null, $b)['code']);
    }

    public function testAdminRoutes(): void
    {
        $customer = $this->login(self::$username);
        self::assertSame(403, $this->api('GET', '/admin/overview', null, $customer)['code']);
        self::assertSame(403, $this->api('GET', '/admin/users', null, $customer)['code']);

        $admin = $this->login(self::$adminName);
        $me = $this->api('GET', '/me', null, $admin);
        self::assertTrue($me['json']['data']['is_admin']);
        $overview = $this->api('GET', '/admin/overview', null, $admin);
        self::assertSame(200, $overview['code'], json_encode($overview['json'], JSON_UNESCAPED_UNICODE));
        self::assertGreaterThanOrEqual(3, $overview['json']['data']['counts']['users']);
        $users = $this->api('GET', '/admin/users?q=' . urlencode(self::$username), null, $admin);
        self::assertSame(200, $users['code']);
        self::assertSame(self::$username, $users['json']['data']['users'][0]['username']);
        self::assertSame(200, $this->api('GET', '/admin/alerts', null, $admin)['code']);
        $menu = $this->api('GET', '/menu', null, $admin);
        $keys = [];
        foreach ($menu['json']['data']['groups'] as $g) foreach ($g['items'] as $item) $keys[] = $item['key'];
        self::assertContains('users', $keys);
        self::assertContains('settings', $keys);
    }

    public function testAdminMonitorsAndAlerts(): void
    {
        $customer = $this->login(self::$username);
        $target = '/admin/users/' . self::$mfaUserId;
        foreach ([['GET', '/admin/api-monitor'], ['GET', '/admin/queues'], ['GET', $target], ['POST', $target . '/credit'], ['POST', $target . '/password'],
                  ['POST', $target . '/settings'], ['POST', $target . '/min-purchase'], ['POST', $target . '/revoke'], ['POST', '/admin/alerts/1/ack']] as [$method, $path]) {
            self::assertSame(403, $this->api($method, $path, $method === 'POST' ? ['x' => 1] : null, $customer)['code'], "{$method} {$path}");
        }

        $admin = $this->login(self::$adminName);
        $monitor = $this->api('GET', '/admin/api-monitor?range=24h&options=1', null, $admin);
        self::assertSame(200, $monitor['code'], json_encode($monitor['json'], JSON_UNESCAPED_UNICODE));
        self::assertFalse($monitor['json']['data']['available'], 'no reader in the test environment');
        self::assertSame('disabled', $monitor['json']['data']['state']);
        self::assertSame('24h', $monitor['json']['data']['filters']['range']);
        self::assertContains('/api/v1/messages', $monitor['json']['data']['options']['routes']);
        self::assertArrayNotHasKey('options', $this->api('GET', '/admin/api-monitor', null, $admin)['json']['data']);

        $queues = $this->api('GET', '/admin/queues', null, $admin);
        self::assertSame(200, $queues['code'], json_encode($queues['json'], JSON_UNESCAPED_UNICODE));
        self::assertSame(array_keys(queue_monitor_definitions()), array_column($queues['json']['data']['queues'], 'key'));

        $key = 'mobile_test_' . bin2hex(random_bytes(5));
        \AlertManager::fire($key, \AlertManager::SEVERITY_WARNING, 'هشدار آزمون', 'متن');
        $find = db()->prepare('SELECT id, status, acknowledged_by FROM ellsms_alert_incidents WHERE alert_key = ?');
        $find->execute([$key]);
        $id = (int)$find->fetch()['id'];
        try {
            self::assertSame(200, $this->api('POST', "/admin/alerts/{$id}/ack", [], $admin)['code']);
            $find->execute([$key]);
            $row = $find->fetch();
            self::assertSame(['acknowledged', self::$adminId], [$row['status'], (int)$row['acknowledged_by']]);
            self::assertSame(409, $this->api('POST', "/admin/alerts/{$id}/ack", [], $admin)['code'], 'already acknowledged');
        } finally {
            db()->prepare('DELETE FROM ellsms_alert_incidents WHERE id = ?')->execute([$id]);
        }
    }

    public function testAdminManagesAUser(): void
    {
        $admin = $this->login(self::$adminName);
        $db = db();
        $name = 'mobtgt_' . bin2hex(random_bytes(4));
        $db->prepare('INSERT INTO user_ (username, password, firstname, lastname, mobile, active, deleted) VALUES (?, ?, ?, ?, ?, 1, 0)')
           ->execute([$name, backend_hash_password(self::PASSWORD), 'کاربر', 'هدف', '09120000001']);
        $id = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator) VALUES (?, 1, 0, ?)')->execute([$id, '']);
        $path = '/admin/users/' . $id;
        $post = fn(string $action, array $body): array => $this->api('POST', "{$path}/{$action}", $body, $admin);
        try {
            $token = $this->login($name);
            $user = $this->api('GET', $path, null, $admin);
            self::assertSame(200, $user['code'], json_encode($user['json'], JSON_UNESCAPED_UNICODE));
            self::assertSame([$name, 'کاربر هدف', false, true], [$user['json']['data']['username'], $user['json']['data']['full_name'], $user['json']['data']['is_admin'], $user['json']['data']['active']]);
            self::assertSame(['admin', 'twofa', 'vip', 'p2p_auto_send', 'optout_suffix'], array_column($user['json']['data']['settings'], 'key'));
            self::assertSame(404, $this->api('GET', '/admin/users/999999999', null, $admin)['code']);

            // Credit: a repeated request_id is applied once; taking back more than there is stops at zero.
            $body = ['amount' => '۲۵۰,۰۰۰', 'reason' => 'هدیه', 'request_id' => 'app-request-00000001'];
            self::assertSame(250000, $post('credit', $body)['json']['data']['user']['credit']);
            self::assertSame(250000, $post('credit', $body)['json']['data']['user']['credit'], 'the same request twice');
            self::assertSame(1, (int)$db->query("SELECT COUNT(*) FROM ellsms_audit_log WHERE action = 'user.credit' AND details LIKE '#{$id} %'")->fetchColumn());
            self::assertSame(0, $post('credit', ['amount' => -900000, 'request_id' => 'app-request-00000002'])['json']['data']['user']['credit']);
            foreach ([['amount' => 0, 'request_id' => 'app-request-00000003'], ['amount' => 'x', 'request_id' => 'app-request-00000003'], ['amount' => 1000], ['amount' => 999999999999, 'request_id' => 'app-request-00000003']] as $bad) {
                self::assertSame(422, $post('credit', $bad)['code'], (string)json_encode($bad));
            }

            foreach (['vip', 'p2p_auto_send', 'optout_suffix', 'twofa', 'admin'] as $key) {
                foreach ([true, true, false] as $on) {
                    $r = $post('settings', ['key' => $key, 'on' => $on]);
                    self::assertSame(200, $r['code'], json_encode($r['json'], JSON_UNESCAPED_UNICODE));
                    self::assertSame($on, array_column($r['json']['data']['user']['settings'], 'on', 'key')[$key], $key);
                }
            }
            self::assertSame(422, $post('settings', ['key' => 'vip', 'on' => 'yes'])['code']);
            self::assertSame(422, $post('settings', ['key' => 'panel_access', 'on' => false])['code']);
            $own = '/admin/users/' . self::$adminId;
            self::assertSame(403, $this->api('POST', "{$own}/settings", ['key' => 'admin', 'on' => false], $admin)['code']);
            self::assertSame(403, $this->api('POST', "{$own}/revoke", [], $admin)['code']);

            self::assertSame(5000, $post('min-purchase', ['count' => '۵٬۰۰۰'])['json']['data']['user']['min_purchase']['count']);
            self::assertSame(422, $post('min-purchase', ['count' => 0])['code']);
            self::assertNull($post('min-purchase', ['count' => null])['json']['data']['user']['min_purchase']['count']);

            self::assertSame(422, $post('password', ['password' => '123'])['code']);
            self::assertSame(200, $this->api('GET', '/me', null, $token)['code']);
            self::assertSame(200, $post('password', ['password' => 'Another-Good-Pass-9!'])['code']);
            self::assertSame(401, $this->api('GET', '/me', null, $token)['code'], 'signed out everywhere');

            self::assertSame(200, $post('revoke', [])['code']);
            self::assertSame(404, $this->api('GET', $path, null, $admin)['code']);
            $listed = $this->api('GET', '/admin/users?q=' . urlencode($name), null, $admin)['json']['data']['users'];
            self::assertCount(1, $listed, 'a revoked account stays in the list');
            self::assertSame([$id, false, false], [$listed[0]['id'], $listed[0]['active'], $listed[0]['panel_access']]);
        } finally {
            foreach (['ellsms_mobile_tokens', 'ellsms_wallet_transactions', 'ellsms_wallet_accounts', 'ellsms_audit_log', 'ellsms_meta'] as $t) {
                $db->prepare("DELETE FROM {$t} WHERE user_id = ?")->execute([$id]);
            }
            $db->prepare('DELETE FROM user_ WHERE id = ?')->execute([$id]);
        }
    }

    private function upload(string $token, string $csv, string $name = 'list.csv'): array
    {
        $file = self::$tmp . '/' . $name;
        file_put_contents($file, $csv);
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/api/mobile/v1/uploads');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['file' => new \CURLFile($file, 'text/csv', $name)],
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json']]);
        $raw = (string)curl_exec($ch);
        return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => json_decode($raw, true) ?? ['raw' => $raw]];
    }

    public function testBulkSendFromAFile(): void
    {
        $token = $this->login(self::$username);
        $up = $this->upload($token, "mobile,name,code\n09121110001,Ali,A1\n09121110002,Sara,B2\nnot-a-number,X,Y\n");
        self::assertSame(201, $up['code'], json_encode($up['json'], JSON_UNESCAPED_UNICODE));
        self::assertSame(['mobile', 'name', 'code'], $up['json']['data']['headers']);
        self::assertSame(3, $up['json']['data']['rows']);
        $uploadId = $up['json']['data']['id'];

        $bad = $this->upload($token, "x", 'evil.php');
        self::assertSame(422, $bad['code'], 'only csv / txt / xlsx are accepted');

        $body = ['kind' => 'smart', 'originator' => self::LINE, 'upload_id' => $uploadId, 'template' => 'سلام {name} کد {code}'];
        $preview = $this->api('POST', '/bulk', $body + ['preview' => true], $token);
        self::assertSame(200, $preview['code'], json_encode($preview['json'], JSON_UNESCAPED_UNICODE));
        self::assertFalse($preview['json']['data']['large']);
        self::assertSame(2, $preview['json']['data']['rows']);
        self::assertSame(1, $preview['json']['data']['skipped']);
        self::assertStringStartsWith('سلام Ali کد A1', $preview['json']['data']['sample'][0]['content']);

        $sent = $this->api('POST', '/bulk', $body, $token);
        self::assertSame(201, $sent['code'], json_encode($sent['json'], JSON_UNESCAPED_UNICODE));
        $jobId = (int)$sent['json']['data']['bulk_job_id'];
        self::assertGreaterThan(0, $jobId);
        self::assertSame(404, $this->api('POST', '/bulk', $body, $token)['code'], 'an upload is used once');

        $list = $this->api('GET', '/bulk-jobs', null, $token);
        self::assertSame(200, $list['code']);
        self::assertContains($jobId, array_column($list['json']['data']['jobs'], 'id'));
        $job = $this->api('GET', "/bulk-jobs/{$jobId}", null, $token);
        self::assertSame(200, $job['code']);
        self::assertSame(2, $job['json']['data']['total']);
        self::assertSame(2, $job['json']['data']['breakdown']['pending']);

        $other = $this->login(self::$mfaName === '' ? self::$adminName : self::$adminName);
        self::assertSame(200, $this->api('GET', "/bulk-jobs/{$jobId}", null, $other)['code'], 'admins see every bulk send');
        $cancel = $this->api('POST', "/bulk-jobs/{$jobId}/cancel", [], $token);
        self::assertSame(200, $cancel['code'], json_encode($cancel['json'], JSON_UNESCAPED_UNICODE));
        self::assertSame('cancelled', $this->api('GET', "/bulk-jobs/{$jobId}", null, $token)['json']['data']['status']);
    }

    public function testLargeBulkSendBecomesAnImportToConfirm(): void
    {
        $token = $this->login(self::$username);
        $numbers = array_map(static fn(int $i): string => '0912222' . str_pad((string)$i, 4, '0', STR_PAD_LEFT), range(1, 8));
        $body = ['kind' => 'simple', 'originator' => self::LINE, 'content' => 'پیام گروهی', 'destinations' => $numbers, 'mode' => 'gradual', 'throttle_count' => 3, 'throttle_minutes' => 2];
        $preview = $this->api('POST', '/bulk', $body + ['preview' => true], $token);
        self::assertSame(200, $preview['code']);
        self::assertTrue($preview['json']['data']['large'], 'more than SMS_SYNC_MAX_RECIPIENTS rows go through the import analysis');
        $sent = $this->api('POST', '/bulk', $body, $token);
        self::assertSame(201, $sent['code'], json_encode($sent['json'], JSON_UNESCAPED_UNICODE));
        $importId = (int)$sent['json']['data']['import_id'];
        $import = $this->api('GET', "/imports/{$importId}", null, $token);
        self::assertSame(200, $import['code']);
        self::assertSame('uploaded', $import['json']['data']['status']);
        self::assertSame(8, $import['json']['data']['total_rows']);
        self::assertFalse($import['json']['data']['can_confirm']);
        self::assertSame(422, $this->api('POST', "/imports/{$importId}/confirm", [], $token)['code'], 'not before the analysis');
        self::assertSame(200, $this->api('POST', "/imports/{$importId}/cancel", [], $token)['code']);
        self::assertSame('cancelled', $this->api('GET', "/imports/{$importId}", null, $token)['json']['data']['status']);
    }

    public function testCreditPurchaseThroughTheGatewayInTheWebView(): void
    {
        $token = $this->login(self::$username);
        $meta = $this->api('GET', '/purchase', null, $token);
        self::assertSame(200, $meta['code'], json_encode($meta['json']));
        $min = (int)$meta['json']['data']['min'];
        self::assertGreaterThan(0, $min);

        $minCount = (int)$meta['json']['data']['min_count'];
        self::assertGreaterThan(0, $minCount);
        self::assertSame(40, $meta['json']['data']['public_revenue_per_sms']);

        $tooSmall = $this->api('POST', '/purchase', ['count' => $minCount - 1], $token);
        self::assertSame(422, $tooSmall['code']);

        $preview = $this->api('POST', '/purchase', ['count' => $minCount, 'preview' => true], $token);
        self::assertSame(200, $preview['code']);
        $total = (int)$preview['json']['data']['total'];
        self::assertSame($min, (int)$preview['json']['data']['credits']);
        self::assertSame($minCount * 40, (int)$preview['json']['data']['public_revenue']);
        self::assertSame($min + (int)$preview['json']['data']['tax'] + $minCount * 40, $total);
        // An installed app version asks for a Rial amount: the same purchase, the same invoice.
        $legacy = $this->api('POST', '/purchase', ['credits' => $min, 'preview' => true], $token);
        self::assertSame($preview['json']['data'], $legacy['json']['data']);
        self::assertSame(0, (int)db()->query('SELECT COUNT(*) FROM ellsms_payments WHERE user_id = ' . self::$userId)->fetchColumn(), 'a preview creates nothing');

        $before = wallet_balance(self::$userId)['available'];
        $started = $this->api('POST', '/purchase', ['count' => $minCount], $token);
        self::assertSame(201, $started['code'], json_encode($started['json']));
        $pid = (int)$started['json']['data']['payment_id'];
        self::assertSame($total, (int)$started['json']['data']['total']);
        self::assertSame('pending', $this->api('GET', '/purchase/' . $pid, null, $token)['json']['data']['status']);

        // The app opens the pay page through the one-time hand-off; the signed-in web view follows the
        // gateway (the test gateway answers straight to the callback), which verifies and credits.
        $grant = $this->api('POST', '/web-session', ['path' => (string)$started['json']['data']['pay_path']], $token);
        $sso = $this->call('GET', (string)$grant['json']['data']['url']);
        self::assertSame(302, $sso['code']);
        preg_match('/ELLSMS_SESSION=([^;\s]+)/', $sso['headers'], $m);
        $cookie = 'ELLSMS_SESSION=' . $m[1];
        $web = function (string $path) use ($cookie): array {
            $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => ['Cookie: ' . $cookie, 'User-Agent: Mozilla/5.0 EllsmsApp/1.0 (test)']]);
            $raw = (string)curl_exec($ch);
            $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'headers' => substr($raw, 0, $size)];
        };
        $pay = $web('/mobile/pay?payment_id=' . $pid);
        self::assertSame(302, $pay['code']);
        self::assertMatchesRegularExpression('#Location: (\S*)/zarinpal-callback\.php\?payment_id=\d+&Authority=#', $pay['headers']);
        preg_match('#Location: \S*?(/zarinpal-callback\.php\?\S+)#', $pay['headers'], $loc);
        $callback = $web($loc[1]);
        self::assertSame(200, $callback['code']);

        $done = $this->api('GET', '/purchase/' . $pid, null, $token);
        self::assertSame('paid', $done['json']['data']['status']);
        self::assertSame($before + $min, wallet_balance(self::$userId)['available']);
        // A paid payment cannot be sent to the gateway again, nor someone else's.
        self::assertMatchesRegularExpression('#Location: \S*/buy-credit\.php#', $web('/mobile/pay?payment_id=' . $pid)['headers']);
        self::assertSame(404, $this->api('GET', '/purchase/' . $pid, null, $this->login(self::$adminName))['code']);
    }

    public function testOperatorReport(): void
    {
        $token = $this->login(self::$username);
        $r = $this->api('GET', '/reports/operators?from=' . date('Y-m-d', strtotime('-7 day')) . '&to=' . date('Y-m-d'), null, $token);
        self::assertSame(200, $r['code'], json_encode($r['json']));
        self::assertArrayHasKey('operators', $r['json']['data']);
        self::assertArrayHasKey('sent', $r['json']['data']['total']);
        self::assertSame([], $r['json']['data']['statuses'], 'status breakdown is for platform admins');
        foreach ($r['json']['data']['operators'] as $op) self::assertStringNotContainsString('<', $op['name'], 'plain operator names');
        $admin = $this->api('GET', '/reports/operators', null, $this->login(self::$adminName));
        self::assertSame(200, $admin['code']);
    }

    public function testUnknownRouteAndBadBody(): void
    {
        self::assertSame(404, $this->api('GET', '/nope')['code']);
        $token = $this->login(self::$username);
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/api/mobile/v1/contacts');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{bad',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
        curl_exec($ch);
        self::assertSame(400, (int)curl_getinfo($ch, CURLINFO_HTTP_CODE));
    }
}
