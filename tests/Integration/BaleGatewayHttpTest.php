<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * The Bale gateways over real HTTP (docs/bale-gateways.md): the admin page, the tariff tab, the report,
 * «به Bale هم ارسال شود» on the send page, and the public API (`bale: true`, /bale/*). Committed
 * fixtures, removed in tearDownAfterClass, because the app runs in separate PHP server processes. A
 * second app server has API_ASYNC_SMS=1, whose /messages is accepted by another code path.
 */
final class BaleGatewayHttpTest extends TestCase
{
    private const MASTER_KEY = 'bale-http-master-key-0123456789abcdef!!';
    private const LINE = '5000700811';

    private static array $procs = [];
    private static string $app;
    private static string $asyncApp;
    private static string $provider;
    private static string $tmp;
    private static int $ownerId;
    private static int $otherId;
    private static int $adminId;
    private static int $orgId;
    private static int $gatewayId;
    private static int $templateId;
    private static string $key;
    private static string $sendOnlyKey;
    private static int $smsGatewayId;

    public static function setUpBeforeClass(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured(new self('setUpBeforeClass'));
        IntegrationTestCase::ensureSchemaLoaded();
        putenv('SMS_GATEWAY_MASTER_KEY=' . self::MASTER_KEY);
        unset($GLOBALS['__balegw_ready']);
        self::$tmp = sys_get_temp_dir() . '/ellsms_bale_http_' . bin2hex(random_bytes(5));
        mkdir(self::$tmp . '/sess', 0700, true);
        file_put_contents(self::$tmp . '/bale.jsonl', '');
        self::$provider = self::serve([dirname(__DIR__) . '/fixtures/fake_pishgam_bale_server.php'], ['ELLSMS_RECORDER_FILE' => self::$tmp . '/bale.jsonl']);
        $sms = self::serve([dirname(__DIR__) . '/fixtures/async_gateway.php'], ['APP_ENV' => 'testing', 'ASYNC_RECORD' => self::$tmp . '/sms.jsonl']);

        self::$ownerId = self::account(0, self::LINE);
        self::$otherId = self::account(0, '5000700812');
        self::$adminId = self::account(1, '');
        self::$orgId = (int)create_organization(self::$ownerId, 'Bale HTTP Org')['organization_id'];
        wallet_credit(self::$ownerId, 1000000, 'purchase', 'test', 'balehttp:' . self::$ownerId, 'balehttp:' . self::$ownerId);
        self::smsLine($sms . '/sms');
        $all = [\ApiScopes::MESSAGES_SEND, \ApiScopes::OTP_SEND, \ApiScopes::BALE_SEND, \ApiScopes::BALE_READ];
        self::$key = api_key_create(self::$orgId, self::$ownerId, 'all', $all)['raw_key'];
        self::$sendOnlyKey = api_key_create(self::$orgId, self::$ownerId, 'sms', [\ApiScopes::MESSAGES_SEND])['raw_key'];
        set_setting('shared_otp_enabled', '1');
        set_setting('shared_otp_lines', self::LINE);
        self::$templateId = shared_otp_template_create(['id' => self::$ownerId, 'organization_id' => self::$orgId], 'ورود', 'کد ورود شما: {code}')['id'];
        shared_otp_template_review(self::$adminId, self::$templateId, 'approve');

        $env = ['APP_ENV' => 'testing', 'SMS_GATEWAY_MASTER_KEY' => self::MASTER_KEY, 'SMS_GATEWAY_TRANSPORT' => '1', 'API_ENABLED' => '1', 'WEBHOOK_MASTER_KEY' => base64_encode(str_repeat('k', 32))];
        foreach (['BACKEND_DB_HOST', 'BACKEND_DB_PORT', 'BACKEND_DB_NAME', 'BACKEND_DB_USER', 'BACKEND_DB_PASS'] as $k) $env[$k] = (string)getenv($k);
        $args = ['-d', 'session.save_path=' . self::$tmp . '/sess', '-t', dirname(__DIR__, 2) . '/public'];
        self::$app = self::serve($args, $env);
        self::$asyncApp = self::serve($args, $env + ['API_ASYNC_SMS' => '1']);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$procs as $p) { proc_terminate($p); proc_close($p); }
        self::$procs = [];
        if (!isset(self::$adminId)) return;
        $users = implode(',', [self::$ownerId, self::$otherId, self::$adminId]);
        $org = self::$orgId;
        db()->exec("DELETE d FROM ellsms_api_dispatch d WHERE d.organization_id = {$org}");
        db()->exec("DELETE FROM ellsms_api_dispatch_turn WHERE organization_id = {$org}");
        db()->exec("DELETE l FROM ellsms_api_message_attempts l JOIN ellsms_api_messages m ON m.id = l.api_message_id WHERE m.organization_id = {$org}");
        foreach (['ellsms_idempotency_keys', 'ellsms_webhook_events'] as $t) db()->exec("DELETE FROM {$t} WHERE organization_id = {$org}");
        db()->exec("DELETE i FROM ellsms_bulk_items i JOIN ellsms_bulk_jobs j ON j.id = i.job_id WHERE j.user_id IN ({$users})");
        foreach (['ellsms_bale_messages', 'ellsms_bale_sends', 'ellsms_bulk_jobs', 'ellsms_bale_user_settings', 'ellsms_api_messages', 'ellsms_message_attempts', 'ellsms_otp_messages', 'ellsms_otp_templates', 'ellsms_schedule',
            'ellsms_wallet_transactions', 'ellsms_wallet_reservations', 'ellsms_wallet_accounts', 'ellsms_audit_log', 'ellsms_meta'] as $t) {
            db()->exec("DELETE FROM {$t} WHERE user_id IN ({$users})");
        }
        db()->exec('DELETE FROM ellsms_bale_gateway_secrets');
        db()->exec('DELETE FROM ellsms_bale_gateways');
        db()->exec("DELETE FROM ellsms_api_keys WHERE organization_id = {$org}");
        db()->exec("DELETE FROM ellsms_organization_memberships WHERE organization_id = {$org}");
        db()->exec("DELETE FROM ellsms_organizations WHERE id = {$org}");
        db()->exec("DELETE FROM user_ WHERE id IN ({$users})");
        db()->exec("DELETE FROM ellsms_settings WHERE skey IN ('shared_otp_enabled', 'shared_otp_lines')");
        $gid = self::$smsGatewayId;
        db()->exec("DELETE s FROM ellsms_sender_routes s JOIN ellsms_sms_routes r ON r.id = s.route_id WHERE r.gateway_id = {$gid}");
        db()->exec("DELETE FROM ellsms_sms_routes WHERE gateway_id = {$gid}");
        foreach (['ellsms_provider_response_audit', 'ellsms_sms_gateway_parameters', 'ellsms_sms_gateway_send_connectors'] as $t) db()->exec("DELETE FROM {$t} WHERE gateway_id = {$gid}");
        db()->exec("DELETE FROM ellsms_sms_gateways WHERE id = {$gid}");
        db()->prepare('DELETE FROM ellsms_numbers WHERE number = ?')->execute([self::LINE]);
        putenv('SMS_GATEWAY_MASTER_KEY');
        foreach (array_merge(glob(self::$tmp . '/sess/*') ?: [], glob(self::$tmp . '/*.jsonl') ?: []) as $f) @unlink($f);
        @rmdir(self::$tmp . '/sess');
        @rmdir(self::$tmp);
    }

    private static function serve(array $args, array $env): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$procs[] = proc_open([PHP_BINARY, '-S', $address, ...$args], [1 => ['file', '/dev/null', 'w'], 2 => ['file', self::$tmp . '/server.jsonl', 'a']], $pipes, null, $env);
        for ($i = 0; $i < 100; $i++) {
            if ($c = @stream_socket_client('tcp://' . $address)) { fclose($c); return 'http://' . $address; }
            usleep(50000);
        }
        self::fail('local test server did not start');
    }

    private static function account(int $admin, string $line): int
    {
        db()->prepare('INSERT INTO user_ (username, active, deleted) VALUES (?, 1, 0)')->execute(['balehttp_' . bin2hex(random_bytes(4))]);
        $id = (int)db()->lastInsertId();
        db()->prepare('INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator) VALUES (?, 1, ?, ?)')->execute([$id, $admin, $line]);
        return $id;
    }

    private static function smsLine(string $url): void
    {
        $db = db();
        $code = 'balehttp_' . bin2hex(random_bytes(3));
        $db->prepare("INSERT INTO ellsms_sms_gateways (code, name, status, send_mode, send_enabled, status_enabled, is_default, config_version) VALUES (?,?, 'active', 'batch', 1, 0, 0, 1)")->execute([$code, $code]);
        $gid = self::$smsGatewayId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO ellsms_sms_gateway_send_connectors
                        (gateway_id, endpoint_url, http_method, content_type, connect_timeout_ms, request_timeout_ms, tls_verify, auth_type, success_rule_json, batch_mapping_json)
                      VALUES (?,?, 'POST','application/json',5000,30000,1,'none',?,?)")
           ->execute([$gid, $url, json_encode(['http' => ['min' => 200, 'max' => 299], 'require_json' => true, 'rules' => []]), json_encode(['correlation_mode' => 'position', 'provider_ids_path' => 'references'])]);
        foreach ([['sender', 'sender', 'string', 20], ['destinations', 'recipients_array', 'string_array', 30], ['contents', 'messages_array', 'string_array', 40]] as [$k, $v, $type, $sort]) {
            $db->prepare("INSERT INTO ellsms_sms_gateway_parameters (gateway_id, connector, location, scope, scope_id, param_key, value_type, value, data_type, status, sort_order, active_slot)
                          VALUES (?, 'send', 'body', 'gateway', NULL, ?, 'variable', ?, ?, 'active', ?, ?)")->execute([$gid, $k, $v, $type, $sort, "{$gid}:send:body:gateway::{$k}"]);
        }
        $db->prepare('INSERT INTO ellsms_sms_providers (code, name, status) VALUES (?,?,?)')->execute([$code, 'p', 'active']);
        $db->prepare('INSERT INTO ellsms_sms_routes (provider_id, code, name, message_type, status, is_default, default_slot, gateway_id) VALUES (?,?,?,?,?,0,NULL,?)')
           ->execute([(int)$db->lastInsertId(), $code, 'r', 'default', 'active', $gid]);
        $routeId = (int)$db->lastInsertId();
        foreach (['default', 'otp'] as $type) {
            $db->prepare('INSERT INTO ellsms_sender_routes (sender, message_type, route_id, status, active_slot) VALUES (?,?,?,?,?)')->execute([self::LINE, $type, $routeId, 'active', self::LINE . ':' . $type]);
        }
        $db->prepare('INSERT INTO ellsms_numbers (number, label, assigned_user_id) VALUES (?,?,?)')->execute([self::LINE, 'Bale HTTP', self::$ownerId]);
    }

    private function session(int $userId, ?int $orgId = null): string
    {
        $sid = bin2hex(random_bytes(16));
        $now = serialize(time());
        file_put_contents(self::$tmp . '/sess/sess_' . $sid, 'uid|' . serialize($userId) . '_created_at|' . $now . '_last_activity|' . $now . ($orgId !== null ? 'organization_id|' . serialize($orgId) : ''));
        return $sid;
    }

    /** @return array{0:int, 1:string} */
    private function page(string $path, string $sid, ?array $form = null): array
    {
        if ($form !== null) {
            preg_match('/name="_csrf" value="([^"]+)"/', $this->page($path, $sid)[1], $m);
            $form['_csrf'] = $m[1] ?? '';
        }
        $ch = curl_init(self::$app . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIE => 'ELLSMS_SESSION=' . $sid, CURLOPT_HEADER => $form !== null]);
        if ($form !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, isset($form['file']) ? $form : http_build_query($form));
        $body = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $body];
    }

    /** @return array{0:int, 1:array} */
    private function api(string $method, string $path, ?array $body = null, ?string $base = null, ?string $key = null): array
    {
        $ch = curl_init(($base ?? self::$app) . '/api/v1' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . ($key ?? self::$key)]]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        $raw = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?? ['raw' => $raw]];
    }

    private function sends(): int
    {
        return (int)db()->query('SELECT COUNT(*) FROM ellsms_bale_sends WHERE user_id = ' . self::$ownerId)->fetchColumn();
    }

    public function testTheWholeWay(): void
    {
        $admin = $this->session(self::$adminId);
        $owner = $this->session(self::$ownerId, self::$orgId);
        $other = $this->session(self::$otherId);

        // Before a gateway exists the option is there but off, and nothing is sold.
        self::assertMatchesRegularExpression('/name="also_bale" value="1" disabled/', $this->page('/new-send.php', $owner)[1]);
        self::assertSame(503, $this->api('POST', '/bale/messages', ['destinations' => ['09121110100'], 'content' => 'x'])[0]);

        // Admin: gateway page.
        foreach (['/bale-gateways.php', '/bale-messages.php', '/sms-pricing.php?tab=bale'] as $p) {
            self::assertSame(200, $this->page($p, $admin)[0], $p);
            self::assertSame(403, $this->page($p, $owner)[0], $p);
        }
        self::assertStringContainsString('پنل قبلی بله', $this->page('/index.php', $admin)[1]);
        self::assertStringNotContainsString('پنل قبلی بله', $this->page('/index.php', $owner)[1]);
        $this->page('/bale-gateways.php', $admin, ['do' => 'save', 'name' => 'پیشگام Bale', 'code' => 'pgbale', 'base_url' => self::$provider, 'token' => 'test-bale-token',
            'sender_otp' => 'pishgamrayan-bale', 'sender_text' => '50003', 'tps' => '20', 'enabled' => '1']);
        self::$gatewayId = (int)db()->query("SELECT id FROM ellsms_bale_gateways WHERE code = 'pgbale' AND is_default = 1")->fetchColumn();
        self::assertGreaterThan(0, self::$gatewayId);
        $edit = '/bale-gateways.php?edit=' . self::$gatewayId;
        self::assertStringContainsString('فایل تأییدشده‌ی پیام متنی تعیین نشده است', $this->page($edit, $admin)[1]);
        self::assertStringContainsString('در انتظار تأیید', $this->page($edit . '&files=1', $admin)[1]);
        $post = ['gateway_id' => self::$gatewayId];
        $this->page($edit, $admin, $post + ['do' => 'use_file', 'file_id' => '23']);
        self::assertNull(balegw_get(self::$gatewayId)['text_file_id'], 'an unapproved file is refused');
        $this->page($edit, $admin, $post + ['do' => 'use_file', 'file_id' => '22']);
        $this->page($edit, $admin, $post + ['do' => 'test']);
        $html = $this->page($edit, $admin)[1];
        self::assertStringContainsString('اتصال برقرار است', $html);
        self::assertStringNotContainsString('test-bale-token', $html, 'the token is never rendered');

        // Tariff tab: gateway prices, then the customer's own.
        $this->page('/sms-pricing.php?tab=bale', $admin, ['do' => 'bale_gateway_prices', 'tab' => 'bale', 'gateway_id' => self::$gatewayId, 'price_otp' => '500', 'price_text' => '300']);
        $this->page('/sms-pricing.php?tab=bale', $admin, ['do' => 'bale_user_save', 'tab' => 'bale', 'user_ref' => (string)self::$ownerId, 'gateway_id' => '', 'price_otp' => '', 'price_text' => '250']);
        self::assertStringContainsString('۲۵۰', $this->page('/my-tariff.php', $owner)[1]);

        // Send page: preview adds the Bale cost, confirm queues the copy.
        $form = ['mode' => 'direct', 'originator' => self::LINE, 'destinations' => "09121110100\n09121110101", 'content' => 'سلام', 'also_bale' => '1'];
        $preview = $this->page('/new-send.php', $owner, $form + ['do' => 'preview'])[1];
        self::assertStringContainsString('۲ گیرنده × ۲۵۰ ریال = ۵۰۰ ریال', $preview);
        self::assertStringContainsString('name="also_bale" value="1"', $preview);
        self::assertSame(0, $this->sends(), 'a preview sends nothing');
        self::assertStringContainsString('ارسال به تلگرام ممکن نیست', $this->page('/new-send.php', $owner, ['also_telegram' => '1', 'do' => 'confirm'] + $form)[1]);
        self::assertSame(0, $this->sends());
        self::assertSame(302, $this->page('/new-send.php', $owner, $form + ['do' => 'confirm'])[0]);
        self::assertSame(1, $this->sends());
        [$y, $m, $d] = gregorian_to_jalali(...array_map('intval', explode('-', date('Y-n-j', time() + 86400))));
        $this->page('/new-send.php', $owner, ['mode' => 'recurring', 'repeat' => 'none', 'send_date_y' => $y, 'send_date_m' => $m, 'send_date_d' => $d, 'send_time_h' => '10', 'send_time_i' => '0', 'do' => 'confirm'] + $form);
        self::assertSame('bale', db()->query('SELECT extra_channels FROM ellsms_schedule WHERE user_id = ' . self::$ownerId)->fetchColumn());

        // «نظیر به نظیر»: every row's own text.
        file_put_contents(self::$tmp . '/p2p.jsonl', "09121110100,یک\n09121110101,دو\n");
        $p2p = $this->page('/p2p-send.php', $owner, ['do' => 'upload', 'originator' => self::LINE, 'also_bale' => '1', 'file' => new \CURLFile(self::$tmp . '/p2p.jsonl', 'text/csv', 'p2p.csv')]);
        self::assertSame(302, $p2p[0], $p2p[1]);
        self::assertSame("یک\nلغو۱۱,دو\nلغو۱۱", db()->query("SELECT GROUP_CONCAT(m.content ORDER BY m.id) FROM ellsms_bale_messages m JOIN ellsms_bale_sends s ON s.id = m.send_id WHERE s.source = 'bulk'")->fetchColumn());
        db()->exec("UPDATE ellsms_bulk_items i JOIN ellsms_bulk_jobs j ON j.id = i.job_id SET i.status = 'failed' WHERE j.user_id = " . self::$ownerId);

        // API: the copy of an SMS, on both acceptance paths.
        self::assertSame(422, $this->api('POST', '/messages', ['destinations' => ['09121110100'], 'content' => 'x', 'bale' => 'yes'])[0]);
        self::assertSame(422, $this->api('POST', '/messages', ['destinations' => ['09121110100'], 'content' => 'x', 'bale' => true, 'channel' => 'bale'])[0]);
        foreach (['sync' => self::$app, 'async' => self::$asyncApp] as $name => $base) {
            $body = ['destinations' => ['09121110100'], 'content' => 'سلام', 'client_message_id' => 'copy-' . $name];
            [$code, $r] = $this->api('POST', '/messages', $body + ['bale' => true], $base);
            self::assertSame(201, $code, $name . json_encode($r, JSON_UNESCAPED_UNICODE));
            self::assertSame(['queued', 1, 250], [$r['data']['bale']['status'], $r['data']['bale']['count'], $r['data']['bale']['max_cost']], $name);
            self::assertSame($r, $this->api('POST', '/messages', $body + ['bale' => true], $base)[1], 'a replay answers the same and sends nothing');
            self::assertArrayNotHasKey('bale', $this->api('POST', '/messages', ['destinations' => ['09121110100'], 'content' => 'y'], $base)[1]['data']);
        }
        self::assertSame(4, $this->sends());
        [$code, $r] = $this->api('POST', '/otp', ['template_id' => self::$templateId, 'destination' => '09121110199', 'parameters' => ['code' => '4821'], 'bale' => true]);
        self::assertSame(201, $code, json_encode($r, JSON_UNESCAPED_UNICODE));
        self::assertSame(['queued', 500], [$r['data']['bale']['status'], $r['data']['bale']['max_cost']]);

        // API: Bale's own routes.
        self::assertSame(403, $this->api('POST', '/bale/otp', ['destination' => '09121110100', 'code' => '1234'], null, self::$sendOnlyKey)[0]);
        self::assertSame(422, $this->api('POST', '/bale/otp', ['destination' => '09121110100', 'code' => 'abcd'])[0]);
        [$code, $r] = $this->api('POST', '/bale/otp', ['destination' => '09121110100', 'code' => '1234', 'client_message_id' => 'otp-1']);
        self::assertSame([201, 'queued'], [$code, $r['data']['status']]);
        [$code, $text] = $this->api('POST', '/bale/messages', ['destinations' => ['09121110100', '09121110001'], 'content' => 'متن']);
        self::assertSame(201, $code);

        // The worker, as its own process.
        exec('SMS_GATEWAY_MASTER_KEY=' . escapeshellarg(self::MASTER_KEY) . ' APP_ENV=testing ' . PHP_BINARY . ' ' . dirname(__DIR__, 2) . '/cron/bale-worker.php --once 2>&1', $out, $exit);
        self::assertSame(0, $exit, implode("\n", $out));
        [$code, $r] = $this->api('GET', '/bale/messages/' . $text['data']['id']);
        self::assertSame(['completed', 250], [$r['data']['status'], $r['data']['cost']]);
        self::assertSame(['accepted', 'failed'], array_column($r['data']['messages'], 'status'));
        self::assertSame('سرویس Bale پیام را نپذیرفت یا پاسخ نداد.', $r['data']['messages'][1]['error']);
        self::assertSame(404, $this->api('GET', '/bale/messages/999999999')[0]);

        // The report: the customer's own without the provider, everyone's with it for the admin.
        $mine = $this->page('/bale-report.php', $owner)[1];
        self::assertStringContainsString('989121110001', $mine);
        self::assertStringNotContainsString('پیشگام', $mine);
        self::assertStringNotContainsString('989121110001', $this->page('/bale-report.php', $other)[1]);
        $all = $this->page('/bale-report.php?gateway=' . self::$gatewayId . '&user=' . self::$ownerId, $admin)[1];
        self::assertStringContainsString('بر اساس سرویس‌دهنده', $all);
        self::assertStringContainsString(LBA_STATUS_MESSAGES[17], $all, 'the admin reads the provider\'s own reason');
        self::assertStringContainsString('در این بازه پیامی', $this->page('/bale-report.php?user=no_such_user', $admin)[1]);
        self::assertStringContainsString('989121110001', $this->page('/bale-report.php?export=csv&status=failed', $admin)[1]);
    }
}
