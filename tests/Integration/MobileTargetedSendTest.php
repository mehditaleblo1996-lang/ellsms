<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * The Android app's targeted sending (app/MobileRegional.php) over real HTTP: send by postal code
 * (count → request → staged and priced → confirm) and LBA's simple send on a drawn area against the
 * PishgamRayan-shaped fake (tests/fixtures/fake_pishgam_smartsms_server.php): request → audience →
 * send per operator, charged to the wallet. Regional (Vesal) answers «not active» without its setup.
 */
final class MobileTargetedSendTest extends TestCase
{
    private const LINE = '5000900931';
    private const LBA_LINE = '5000900932';
    private const POSTAL = '98765';
    private const PROVINCE = 9877;
    private const MOBILES = ['989129870001', '989129870002', '989129870003'];
    private const MASTER_KEY = 'mobile-targeted-send-test-master-key-0123456789';
    private const PASSWORD = 'Mobile-Target-1!';

    /** @var resource|null */
    private static $app = null;
    /** @var resource|null */
    private static $fake = null;
    private static int $port = 0;
    private static string $tmp = '';
    private static int $userId = 0;
    private static int $adminId = 0;
    private static int $orgId = 0;
    private static int $gatewayId = 0;
    private static string $username = '';
    private static array $saved = [];

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($s, false);
        fclose($s);
        return (int)substr($name, strrpos($name, ':') + 1);
    }

    private static function waitFor(TestCase $t, int $port): void
    {
        for ($i = 0; $i < 60; $i++) {
            $c = @fsockopen('127.0.0.1', $port, $e, $es, 0.2);
            if ($c) { fclose($c); return; }
            usleep(100000);
        }
        $t->fail('server on port ' . $port . ' never came up');
    }

    public static function setUpBeforeClass(): void
    {
        $self = new self('setUpBeforeClass');
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($self);
        IntegrationTestCase::ensureSchemaLoaded();
        putenv('SMS_GATEWAY_MASTER_KEY=' . self::MASTER_KEY);
        unset($GLOBALS['__lba_tables_ready']);
        $db = db();
        self::$tmp = sys_get_temp_dir() . '/ellsms_mobile_target_' . bin2hex(random_bytes(5));
        mkdir(self::$tmp, 0700, true);

        foreach (['aimed_bulk_enabled' => '1', 'kyc_gate.aimed_bulk' => '0', 'aimed_bulk_surcharge_percent' => '0', 'aimed_bulk_max_recipients' => '500000', 'kyc_gate.lba' => '0'] as $k => $v) {
            $st = $db->prepare('SELECT svalue FROM ellsms_settings WHERE skey = ?');
            $st->execute([$k]);
            self::$saved[$k] = $st->fetchColumn();
            set_setting($k, $v);
        }

        self::$username = 'mobtarget_' . bin2hex(random_bytes(4));
        $db->prepare('INSERT INTO user_ (username, password, active, deleted) VALUES (?, ?, 1, 0)')->execute([self::$username, backend_hash_password(self::PASSWORD)]);
        self::$userId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator) VALUES (?, 1, 0, ?)')->execute([self::$userId, self::LINE]);
        self::$orgId = (int)create_organization(self::$userId, 'Mobile Target Org ' . bin2hex(random_bytes(3)))['organization_id'];
        wallet_credit(self::$userId, 2000000, 'purchase', 'test', 'mobtarget:' . self::$userId, 'mobtarget:' . self::$userId);
        $db->prepare('INSERT INTO user_ (username, active, deleted) VALUES (?, 1, 0)')->execute(['mobtadmin_' . bin2hex(random_bytes(4))]);
        self::$adminId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator) VALUES (?, 1, 1, ?)')->execute([self::$adminId, '']);

        $db->prepare('INSERT INTO ellsms_aimed_provinces (code, name, source_id) VALUES (?, ?, NULL) ON DUPLICATE KEY UPDATE name = VALUES(name)')->execute([self::PROVINCE, 'استان موبایل']);
        $ins = $db->prepare("INSERT INTO ellsms_aimed_mobiles (mobile, postal_code, province_code, city_code, sim_type, blocklisted) VALUES (?, ?, ?, NULL, 'prepaid', 0)");
        foreach (self::MOBILES as $m) $ins->execute([$m, self::POSTAL . '00000', self::PROVINCE]);
        $db->exec('DELETE FROM ellsms_aimed_counts');

        $fakePort = self::freePort();
        $fakeEnv = getenv();
        $fakeEnv['ELLSMS_RECORDER_FILE'] = self::$tmp . '/record.jsonl';
        file_put_contents(self::$tmp . '/record.jsonl', '');
        self::$fake = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$fakePort}", dirname(__DIR__) . '/fixtures/fake_pishgam_smartsms_server.php'],
            [1 => ['file', self::$tmp . '/fake.log', 'a'], 2 => ['file', self::$tmp . '/fake.log', 'a']], $pipes, null, $fakeEnv);
        self::waitFor($self, $fakePort);
        $saved = lba_gateway_save(['name' => 'پیشگام موبایل', 'code' => 'pgmob_' . bin2hex(random_bytes(3)), 'base_url' => "http://127.0.0.1:{$fakePort}",
            'enabled' => '1', 'token' => 'test-lba-token', 'price_fa_part' => '300', 'price_en_part' => '500'], self::$adminId);
        $self->assertTrue($saved['ok'], (string)($saved['error'] ?? ''));
        self::$gatewayId = (int)$saved['id'];
        $db->prepare('INSERT INTO ellsms_numbers (number, label, assigned_user_id) VALUES (?,?,?)')->execute([self::LINE, 'mobile aimed', self::$userId]);
        $db->prepare('INSERT INTO ellsms_numbers (number, label, assigned_user_id) VALUES (?,?,?)')->execute([self::LBA_LINE, 'mobile LBA', self::$userId]);
        $self->assertTrue(lba_number_set_gateway((int)$db->lastInsertId(), self::$gatewayId, self::$adminId)['ok']);

        self::$port = self::freePort();
        $env = ['APP_ENV' => 'testing', 'SMS_GATEWAY_MASTER_KEY' => self::MASTER_KEY, 'RATE_LIMIT_LOGIN_MAX' => '1000', 'MOBILE_API_RATE_LIMIT_PER_MINUTE' => '100000', 'PATH' => (string)getenv('PATH')];
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASS'] as $k) $env['BACKEND_DB_' . $k] = (string)getenv('BACKEND_DB_' . $k);
        self::$app = proc_open([PHP_BINARY, '-d', 'session.save_path=' . self::$tmp, '-S', '127.0.0.1:' . self::$port, '-t', dirname(__DIR__, 2) . '/public', dirname(__DIR__) . '/fixtures/mobile_router.php'],
            [1 => ['file', self::$tmp . '/app.log', 'a'], 2 => ['file', self::$tmp . '/app.log', 'a']], $pipes, null, $env);
        self::waitFor($self, self::$port);
    }

    public static function tearDownAfterClass(): void
    {
        foreach ([self::$app, self::$fake] as $p) if ($p !== null) { proc_terminate($p); proc_close($p); }
        if (self::$userId === 0) return;
        $db = db();
        $users = implode(',', [self::$userId, self::$adminId]);
        $jobs = $db->query("SELECT bulk_job_id FROM ellsms_aimed_bulk_requests WHERE user_id IN ({$users}) AND bulk_job_id IS NOT NULL")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($jobs as $j) {
            $db->prepare('DELETE FROM ellsms_bulk_items WHERE job_id = ?')->execute([(int)$j]);
            $db->prepare('DELETE FROM ellsms_bulk_jobs WHERE id = ?')->execute([(int)$j]);
        }
        foreach (['ellsms_aimed_bulk_requests', 'ellsms_lba_sends', 'ellsms_lba_requests', 'ellsms_mobile_tokens', 'ellsms_wallet_transactions', 'ellsms_wallet_reservations', 'ellsms_wallet_accounts', 'ellsms_audit_log', 'ellsms_meta'] as $t) {
            $db->exec("DELETE FROM {$t} WHERE user_id IN ({$users})");
        }
        $db->prepare('DELETE FROM ellsms_aimed_mobiles WHERE mobile IN (?,?,?)')->execute(self::MOBILES);
        $db->prepare('DELETE FROM ellsms_aimed_provinces WHERE code = ?')->execute([self::PROVINCE]);
        $db->exec('DELETE FROM ellsms_aimed_counts');
        $db->prepare('DELETE FROM ellsms_numbers WHERE number IN (?, ?)')->execute([self::LINE, self::LBA_LINE]);
        $db->prepare('DELETE FROM ellsms_lba_gateway_secrets WHERE gateway_id = ?')->execute([self::$gatewayId]);
        $db->prepare('DELETE FROM ellsms_lba_gateways WHERE id = ?')->execute([self::$gatewayId]);
        $db->exec("DELETE FROM ellsms_settings WHERE skey LIKE 'lba\\_cache.%'");
        $db->prepare('DELETE FROM ellsms_organization_memberships WHERE organization_id = ?')->execute([self::$orgId]);
        $db->prepare('DELETE FROM ellsms_organizations WHERE id = ?')->execute([self::$orgId]);
        $db->exec("DELETE FROM user_ WHERE id IN ({$users})");
        foreach (self::$saved as $k => $v) {
            if ($v === false) $db->prepare('DELETE FROM ellsms_settings WHERE skey = ?')->execute([$k]);
            else set_setting($k, (string)$v);
        }
        putenv('SMS_GATEWAY_MASTER_KEY');
        foreach (self::$tmp === '' ? [] : (glob(self::$tmp . '/*') ?: []) as $f) @unlink($f);
        @rmdir(self::$tmp);
    }

    private function api(string $method, string $path, ?array $body = null, ?string $token = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/api/mobile/v1' . $path);
        $headers = ['Accept: application/json'];
        if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CUSTOMREQUEST => $method];
        if ($body !== null) { $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE); $headers[] = 'Content-Type: application/json'; }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = (string)curl_exec($ch);
        return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => json_decode($raw, true) ?? ['raw' => $raw]];
    }

    private function token(): string
    {
        $r = $this->api('POST', '/auth/login', ['username' => self::$username, 'password' => self::PASSWORD]);
        self::assertSame(200, $r['code'], json_encode($r['json'], JSON_UNESCAPED_UNICODE));
        return (string)$r['json']['data']['token'];
    }

    public function testSendByPostalCode(): void
    {
        $t = $this->token();
        $meta = $this->api('GET', '/aimed', null, $t);
        self::assertSame(200, $meta['code'], json_encode($meta['json'], JSON_UNESCAPED_UNICODE));
        self::assertContains(['code' => self::PROVINCE, 'name' => 'استان موبایل'], $meta['json']['data']['provinces']);

        $count = $this->api('POST', '/aimed/count', ['postal_code' => self::POSTAL], $t);
        self::assertSame('counting', $count['json']['data']['status']);
        aimed_bulk_count_pass();
        $count = $this->api('POST', '/aimed/count', ['postal_code' => self::POSTAL], $t);
        self::assertSame(['done', 3], [$count['json']['data']['status'], $count['json']['data']['matched']]);
        self::assertSame(422, $this->api('POST', '/aimed/count', ['sim' => 'prepaid'], $t)['code'], 'the whole bank is not a target');

        $created = $this->api('POST', '/aimed/requests', ['postal_code' => self::POSTAL, 'originator' => self::LINE, 'text' => 'پیام کد پستی از موبایل', 'title' => 'mobile'], $t);
        self::assertSame(201, $created['code'], json_encode($created['json'], JSON_UNESCAPED_UNICODE));
        $id = $created['json']['data']['id'];
        self::assertSame('staging', $created['json']['data']['status']);
        for ($i = 0; $i < 10 && aimed_bulk_stage_pass()['batches'] > 0; $i++) {}
        $priced = $this->api('GET', "/aimed/requests/{$id}", null, $t)['json']['data'];
        self::assertSame('priced', $priced['status']);
        self::assertSame('آماده‌ی تأیید', $priced['status_label']);
        self::assertGreaterThan(0, $priced['total_cost']);

        $confirmed = $this->api('POST', "/aimed/requests/{$id}/confirm", [], $t);
        self::assertSame(200, $confirmed['code'], json_encode($confirmed['json'], JSON_UNESCAPED_UNICODE));
        self::assertSame('confirmed', $confirmed['json']['data']['status']);
        self::assertIsInt($confirmed['json']['data']['bulk_job_id']);
        self::assertSame(409, $this->api('POST', "/aimed/requests/{$id}/confirm", [], $t)['code']);
    }

    public function testRegionalAnswersNotActiveWithoutItsSetup(): void
    {
        $r = $this->api('GET', '/regional', null, $this->token());
        self::assertContains($r['code'], [403, 503], json_encode($r['json'], JSON_UNESCAPED_UNICODE));
    }

    public function testLbaSimpleSendOnADrawnArea(): void
    {
        $t = $this->token();
        $meta = $this->api('GET', '/lba', null, $t);
        self::assertSame(200, $meta['code'], json_encode($meta['json'], JSON_UNESCAPED_UNICODE));
        self::assertSame([self::LBA_LINE], array_column($meta['json']['data']['lines'], 'number'));
        self::assertStringContainsString('{z}', $meta['json']['data']['tile_url']);

        $body = [
            'originator' => self::LBA_LINE, 'title' => 'از موبایل', 'operators' => [1],
            'start' => lba_jalali(time() + 60), 'end' => lba_jalali(time() + 7200),
            'polygons' => [[[51.3753, 35.7448], [51.3760, 35.7440], [51.3745, 35.7432]]], 'gender' => [1],
        ];
        $bad = $this->api('POST', '/lba/requests', ['polygons' => [[[1, 1], [2, 2], [3, 1]]]] + $body, $t);
        self::assertSame(422, $bad['code'], 'an area outside Iran is refused');
        $created = $this->api('POST', '/lba/requests', $body, $t);
        self::assertSame(201, $created['code'], json_encode($created['json'], JSON_UNESCAPED_UNICODE));
        $id = $created['json']['data']['id'];

        $ready = null;
        for ($i = 0; $i < 6; $i++) {
            db()->prepare('UPDATE ellsms_lba_requests SET last_refreshed_at = NULL WHERE id = ?')->execute([$id]);
            $ready = $this->api('GET', "/lba/requests/{$id}", null, $t)['json']['data'];
            if ($ready['can_send']) break;
        }
        self::assertTrue($ready['can_send'], json_encode($ready, JSON_UNESCAPED_UNICODE));
        self::assertNotEmpty($ready['operators']);
        $op = $ready['operators'][0];

        $before = wallet_balance(self::$userId)['available'];
        $sent = $this->api('POST', "/lba/requests/{$id}/send", ['operator' => $op['operator'], 'body' => 'سلام از نقشه'], $t);
        self::assertSame(201, $sent['code'], json_encode($sent['json'], JSON_UNESCAPED_UNICODE));
        self::assertGreaterThan(0, $sent['json']['data']['cost']);
        self::assertSame($before - $sent['json']['data']['cost'], wallet_balance(self::$userId)['available']);
        $after = $this->api('GET', "/lba/requests/{$id}", null, $t)['json']['data'];
        self::assertCount(1, $after['sends']);
        self::assertSame(200, $this->api('DELETE', "/lba/requests/{$id}", null, $t)['code']);
    }
}
