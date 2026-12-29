<?php

declare(strict_types=1);

namespace Tests\Integration;

require_once __DIR__ . '/../../app/Api/Response.php';
require_once __DIR__ . '/../../app/Api/Request.php';
require_once __DIR__ . '/../../app/Api/Handlers/Messages.php';
require_once __DIR__ . '/../../app/Api/Handlers/WhatsApp.php';

/**
 * WhatsApp in the public API: the dedicated routes (app/Api/Handlers/WhatsApp.php) and the `whatsapp`
 * field of POST /messages, whose SMS goes through a recording gateway standing in for the provider.
 */
final class WhatsAppApiTest extends IntegrationTestCase
{
    private const LINE = '5000700404';
    private static $server = null;
    private static string $baseUrl = '';
    private static string $record = '';

    private int $userId;
    private array $principal;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if ((string)getenv('ELLSMS_TEST_DB_HOST') === '') self::markTestSkipped('needs ELLSMS_TEST_DB_HOST');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$baseUrl = 'http://' . $address;
        self::$record = sys_get_temp_dir() . '/ellsms_wa_api_' . bin2hex(random_bytes(6)) . '.jsonl';
        self::$server = proc_open([PHP_BINARY, '-S', $address, dirname(__DIR__) . '/fixtures/recording_gateway_server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['ELLSMS_RECORDER_FILE' => self::$record] + getenv());
        for ($i = 0; $i < 100 && !($up = @stream_socket_client('tcp://' . $address)); $i++) usleep(50000);
        self::assertNotFalse($up, 'recording gateway did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        @unlink(self::$record);
        @unlink(self::$record . '.vesal');
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        putenv('SMS_GATEWAY_TRANSPORT=1');
        foreach (['wa_enabled' => '1', 'wa_price_otp' => '5', 'wa_price_text' => '10'] as $key => $value) set_setting($key, $value);
        $this->userId = $this->makeUser(['originator' => self::LINE]);
        $org = (int)create_organization($this->userId, 'WhatsApp API Org')['organization_id'];
        wallet_credit($this->userId, 100000, 'purchase', 'test', 'seed:' . $this->userId, 'seed:' . $this->userId);
        db()->prepare('INSERT INTO ellsms_wa_user_settings (user_id, enabled) VALUES (?, 1)')->execute([$this->userId]);
        db()->prepare("INSERT INTO ellsms_wa_accounts (user_id, phone, status, connected, created_at) VALUES (?, '989120000009', 'active', 1, ?)")->execute([$this->userId, tg_now()]);
        $this->makeLine();
        $this->principal = $this->key($org, [\ApiScopes::MESSAGES_SEND, \ApiScopes::WHATSAPP_SEND, \ApiScopes::WHATSAPP_READ]);
        sms_pricing_cache_reset();
        gateway_cache_reset();
    }

    protected function tearDown(): void
    {
        putenv('SMS_GATEWAY_TRANSPORT');
        set_setting('wa_enabled', '0');
        sms_pricing_cache_reset();
        gateway_cache_reset();
        parent::tearDown();
    }

    private function key(int $org, array $scopes): array
    {
        return api_key_authenticate(api_key_create($org, $this->userId, 'k', $scopes)['raw_key']);
    }

    private function makeLine(): void
    {
        $db = db();
        $code = 'wagw_' . bin2hex(random_bytes(3));
        $db->prepare("INSERT INTO ellsms_sms_gateways (code, name, status, send_mode, send_enabled, status_enabled, is_default, config_version) VALUES (?,?, 'active', 'batch', 1, 0, 0, 1)")->execute([$code, $code]);
        $gatewayId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO ellsms_sms_gateway_send_connectors
                        (gateway_id, endpoint_url, http_method, content_type, connect_timeout_ms, request_timeout_ms, tls_verify, auth_type, success_rule_json, batch_mapping_json)
                      VALUES (?,?, 'POST','application/json',5000,30000,1,'none',?,?)")
           ->execute([$gatewayId, self::$baseUrl . '/vesal/wa', json_encode(['http' => ['min' => 200, 'max' => 299], 'require_json' => true, 'rules' => []]),
                      json_encode(['correlation_mode' => 'position', 'provider_ids_path' => 'references'])]);
        foreach ([['sender', 'sender', 'string', 20], ['destinations', 'recipients_array', 'string_array', 30], ['contents', 'messages_array', 'string_array', 40]] as [$key, $value, $type, $sort]) {
            $db->prepare("INSERT INTO ellsms_sms_gateway_parameters (gateway_id, connector, location, scope, scope_id, param_key, value_type, value, data_type, status, sort_order, active_slot)
                          VALUES (?, 'send', 'body', 'gateway', NULL, ?, 'variable', ?, ?, 'active', ?, ?)")
               ->execute([$gatewayId, $key, $value, $type, $sort, "{$gatewayId}:send:body:gateway::{$key}"]);
        }
        $db->prepare('INSERT INTO ellsms_sms_providers (code, name, status) VALUES (?,?,?)')->execute(['p_' . $code, 'p', 'active']);
        $db->prepare('INSERT INTO ellsms_sms_routes (provider_id, code, name, message_type, status, is_default, default_slot, gateway_id) VALUES (?,?,?,?,?,0,NULL,?)')
           ->execute([(int)$db->lastInsertId(), 'r_' . $code, 'r', 'default', 'active', $gatewayId]);
        $db->prepare('INSERT INTO ellsms_sender_routes (sender, message_type, route_id, status, active_slot) VALUES (?,?,?,?,?)')
           ->execute([self::LINE, 'default', (int)$db->lastInsertId(), 'active', self::LINE . ':default']);
    }

    /** @return array{0:int, 1:array} */
    private function call(string $handler, array $body = [], array $params = [], ?array $principal = null): array
    {
        ob_start();
        $handler(['principal' => $principal ?? $this->principal, 'body' => $body, 'raw' => json_encode($body), 'params' => $params, 'query' => []]);
        return [(int)http_response_code(), json_decode((string)ob_get_clean(), true)];
    }

    private function campaigns(): int
    {
        return (int)db()->query('SELECT COUNT(*) FROM ellsms_wa_campaigns WHERE user_id = ' . $this->userId)->fetchColumn();
    }

    public function testQueueAMessageReadItBackAndReplayIt(): void
    {
        $body = ['to' => '09121111111', 'text' => 'کد: 1234', 'client_message_id' => 'wa-1'];
        [$status, $sent] = $this->call('api_handle_whatsapp_send', $body);
        $this->assertSame(202, $status);
        $this->assertSame(['989121111111', 'queued'], [$sent['data']['to'], $sent['data']['status']]);
        $this->assertSame($sent, $this->call('api_handle_whatsapp_send', $body)[1], 'the same client_message_id sends once');
        $this->assertSame(1, $this->campaigns());
        $this->assertSame($sent['data'], $this->call('api_handle_whatsapp_message_get', [], ['id' => (string)$sent['data']['id']])[1]['data']);
        $this->assertSame(404, $this->call('api_handle_whatsapp_message_get', [], ['id' => '999999999'])[0]);

        [$status, $accounts] = $this->call('api_handle_whatsapp_accounts');
        $this->assertSame([200, 1, true, 5], [$status, count($accounts['data']), $accounts['data'][0]['connected'], $accounts['meta']['price_otp']]);
        $this->assertStringNotContainsString('989120000009', json_encode($accounts), 'the sending number is masked');
    }

    public function testRefusals(): void
    {
        $this->assertSame(422, $this->call('api_handle_whatsapp_send', ['to' => 'x', 'text' => ''])[0]);
        [$status, $body] = $this->call('api_handle_whatsapp_send', ['to' => '09121111111', 'text' => 'x', 'kind' => 'promo']);
        $this->assertSame([422, 'ack_required'], [$status, $body['error']['reason']]);
        db()->prepare("UPDATE ellsms_wa_accounts SET status = 'disconnected' WHERE user_id = ?")->execute([$this->userId]);
        [$status, $body] = $this->call('api_handle_whatsapp_send', ['to' => '09121111111', 'text' => 'x']);
        $this->assertSame([409, 'no_account'], [$status, $body['error']['reason']]);
        set_setting('wa_enabled', '0');
        $this->assertSame(503, $this->call('api_handle_whatsapp_send', ['to' => '09121111111', 'text' => 'x'])[0]);
    }

    public function testAnSmsCanAlsoGoToWhatsApp(): void
    {
        $sms = ['originator' => self::LINE, 'destinations' => ['09121111111'], 'content' => 'سلام'];
        [$status, $plain] = $this->call('api_handle_messages_send', $sms);
        $this->assertSame(201, $status, json_encode($plain, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('whatsapp', $plain['data']);
        $this->assertSame(0, $this->campaigns());

        [$status, $both] = $this->call('api_handle_messages_send', $sms + ['whatsapp' => true, 'whatsapp_kind' => 'otp']);
        $this->assertSame([201, 'queued', 5], [$status, $both['data']['whatsapp']['status'], $both['data']['whatsapp']['max_cost']]);
        $this->assertCount(1, $both['data']['whatsapp']['message_ids']);

        db()->prepare("UPDATE ellsms_wa_accounts SET status = 'disconnected' WHERE user_id = ?")->execute([$this->userId]);
        [$status, $smsOnly] = $this->call('api_handle_messages_send', $sms + ['whatsapp' => true]);
        $this->assertSame([201, 'not_queued', 'no_account'], [$status, $smsOnly['data']['whatsapp']['status'], $smsOnly['data']['whatsapp']['reason']], 'the SMS goes out either way');
    }

    public function testTheWhatsAppFieldIsCheckedBeforeTheSmsIsSent(): void
    {
        $sms = ['originator' => self::LINE, 'destinations' => ['09121111111'], 'content' => 'سلام'];
        $before = wallet_balance($this->userId)['available'];
        $this->assertSame(422, $this->call('api_handle_messages_send', $sms + ['whatsapp' => 'yes'])[0]);
        $this->assertSame(422, $this->call('api_handle_messages_send', $sms + ['whatsapp' => true, 'whatsapp_kind' => 'promo'])[0]);
        $smsOnlyKey = $this->key((int)$this->principal['organization_id'], [\ApiScopes::MESSAGES_SEND]);
        $this->assertSame(403, $this->call('api_handle_messages_send', $sms + ['whatsapp' => true], [], $smsOnlyKey)[0]);
        $this->assertSame($before, wallet_balance($this->userId)['available']);
    }
}
