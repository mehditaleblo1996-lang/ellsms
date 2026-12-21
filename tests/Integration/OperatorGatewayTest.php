<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * A dedicated gateway per operator (ellsms_sms_operator_gateways, docs/operator-gateways.md): recipients of
 * an operator with one go through it whatever the route or the line's pin says; every other recipient keeps
 * the gateway it had. A dedicated gateway that cannot send (an SMPP gateway without a password, sending
 * switched off) is not used. Also checks what 2026_12_22_smpp_armaghan_mtn_rightel.sql created.
 */
final class OperatorGatewayTest extends IntegrationTestCase
{
    private static $serverProcess = null;
    private static string $baseUrl = '';
    private static string $recordFile = '';

    private string $line = '5000900944';
    private string $otherLine = '5000900945';
    private int $userId;
    private int $routeGateway;
    private int $mtnGateway;
    private int $rightelGateway;
    private int $mtnId;
    private int $rightelId;
    /** @var list<array{sender:string,operator_id:int,gateway_id:int}> */
    private array $savedChoices = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if ((string)getenv('ELLSMS_TEST_DB_HOST') === '' || !function_exists('proc_open')) {
            self::markTestSkipped('needs ELLSMS_TEST_DB_HOST and proc_open()');
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name = stream_socket_get_name($socket, false);
        $port = (int)substr($name, strrpos($name, ':') + 1);
        fclose($socket);
        self::$baseUrl = 'http://127.0.0.1:' . $port;
        self::$recordFile = sys_get_temp_dir() . '/ellsms_opgw_' . bin2hex(random_bytes(6)) . '.jsonl';
        $env = getenv();
        $env['ELLSMS_RECORDER_FILE'] = self::$recordFile;
        self::$serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, dirname(__DIR__) . '/fixtures/recording_gateway_server.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env
        );
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($conn) { fclose($conn); return; }
            usleep(50000);
        }
        self::markTestSkipped('Recording receiver did not become reachable in time.');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$serverProcess !== null) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
            self::$serverProcess = null;
        }
        @unlink(self::$recordFile);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        putenv('SMS_GATEWAY_TRANSPORT=1');
        @file_put_contents(self::$recordFile, '');
        $db = db();
        $this->savedChoices = $db->query('SELECT sender, operator_id, gateway_id FROM ellsms_sms_operator_gateways')->fetchAll();
        $db->exec('DELETE FROM ellsms_sms_operator_gateways');

        $this->mtnId = (int)$db->query("SELECT id FROM ellsms_sms_operators WHERE code = 'mtn'")->fetchColumn();
        $this->rightelId = (int)$db->query("SELECT id FROM ellsms_sms_operators WHERE code = 'rightel'")->fetchColumn();

        $this->userId = $this->makeUser(['originator' => $this->line]);
        wallet_credit($this->userId, 100000, 'purchase', 'test', 'seed:' . $this->userId, 'seed:' . $this->userId);
        $this->routeGateway = $this->makeGateway('/vesal/opgw-route', []);
        $this->mtnGateway = $this->makeGateway('/vesal/opgw-mtn', [$this->mtnId]);
        $this->rightelGateway = $this->makeGateway('/vesal/opgw-rightel', [$this->rightelId]);

        $suffix = bin2hex(random_bytes(3));
        $db->prepare('INSERT INTO ellsms_sms_providers (code, name, status) VALUES (?,?,?)')->execute(['p_' . $suffix, 'p', 'active']);
        $providerId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO ellsms_sms_routes (provider_id, code, name, message_type, status, is_default, default_slot, gateway_id) VALUES (?,?,?,?,?,0,NULL,?)')
           ->execute([$providerId, 'r_' . $suffix, 'r', 'default', 'active', $this->routeGateway]);
        $db->prepare('INSERT INTO ellsms_sender_routes (sender, message_type, route_id, status, active_slot) VALUES (?,?,?,?,?)')
           ->execute([$this->line, 'default', (int)$db->lastInsertId(), 'active', $this->line . ':default']);
        $db->prepare('INSERT INTO ellsms_sender_routes (sender, message_type, route_id, status, active_slot) SELECT ?, message_type, route_id, status, ? FROM ellsms_sender_routes WHERE sender = ?')
           ->execute([$this->otherLine, $this->otherLine . ':default', $this->line]);
        $db->prepare('INSERT INTO ellsms_numbers (number, label, assigned_user_id) VALUES (?,?,?)')->execute([$this->line, 'test', $this->userId]);
        $db->prepare('INSERT INTO ellsms_numbers (number, label, assigned_user_id) VALUES (?,?,?)')->execute([$this->otherLine, 'test', $this->userId]);
        $this->resetCaches();
    }

    protected function tearDown(): void
    {
        putenv('SMS_GATEWAY_TRANSPORT');
        $db = db();
        $db->exec('DELETE FROM ellsms_sms_operator_gateways');
        foreach ($this->savedChoices as $row) {
            $db->prepare('INSERT INTO ellsms_sms_operator_gateways (sender, operator_id, gateway_id) VALUES (?,?,?)')->execute([(string)$row['sender'], (int)$row['operator_id'], (int)$row['gateway_id']]);
        }
        $this->resetCaches();
        parent::tearDown();
    }

    private function resetCaches(): void
    {
        sms_pricing_cache_reset();
        gateway_cache_reset();
    }

    /** @param list<int> $operatorIds */
    private function makeGateway(string $path, array $operatorIds): int
    {
        $db = db();
        $code = 'opgw_' . bin2hex(random_bytes(3));
        $db->prepare("INSERT INTO ellsms_sms_gateways (code, name, status, send_mode, send_enabled, status_enabled, is_default, config_version)
                      VALUES (?,?, 'active', 'batch', 1, 0, 0, 1)")->execute([$code, $code]);
        $gatewayId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO ellsms_sms_gateway_send_connectors
                        (gateway_id, endpoint_url, http_method, content_type, connect_timeout_ms, request_timeout_ms, tls_verify, auth_type, success_rule_json, batch_mapping_json)
                      VALUES (?,?, 'POST','application/json',5000,30000,1,'none',?,?)")
           ->execute([$gatewayId, self::$baseUrl . $path,
                      json_encode(['http' => ['min' => 200, 'max' => 299], 'require_json' => true, 'rules' => []]),
                      json_encode(['correlation_mode' => 'position', 'provider_ids_path' => 'references'])]);
        foreach ([['destinations', 'recipients_array', 'string_array', 30], ['contents', 'messages_array', 'string_array', 40]] as [$key, $value, $dataType, $sort]) {
            $db->prepare("INSERT INTO ellsms_sms_gateway_parameters
                            (gateway_id, connector, location, scope, scope_id, param_key, value_type, value, data_type, status, sort_order, active_slot)
                          VALUES (?, 'send', 'body', 'gateway', NULL, ?, 'variable', ?, ?, 'active', ?, ?)")
               ->execute([$gatewayId, $key, $value, $dataType, $sort, "{$gatewayId}:send:body:gateway::{$key}"]);
        }
        foreach ($operatorIds as $operatorId) {
            $db->prepare("INSERT INTO ellsms_sms_gateway_operators (gateway_id, operator_id, status) VALUES (?,?,'active')")->execute([$gatewayId, $operatorId]);
        }
        return $gatewayId;
    }

    private function dedicate(int $operatorId, int $gatewayId, string $sender = ''): void
    {
        $this->assertNull(operator_gateway_set($operatorId, $gatewayId, $sender));
        $this->resetCaches();
    }

    /** @return list<string> the destinations each request to $path carried, flattened */
    private function sentTo(string $path): array
    {
        $out = [];
        foreach (array_filter(explode("\n", (string)file_get_contents(self::$recordFile))) as $line) {
            $hit = json_decode($line, true);
            if (($hit['path'] ?? '') !== $path) continue;
            foreach ((array)(json_decode((string)$hit['body'], true)['destinations'] ?? []) as $d) $out[] = (string)$d;
        }
        sort($out);
        return $out;
    }

    private function user(): array
    {
        return backend_find_user_by_id($this->userId) + ['role' => 'user', 'organization_id' => null];
    }

    private function send(array $to, ?string $line = null): array
    {
        return dispatch_message($this->user(), $line ?? $this->line, $to, 'سلام', null, 'direct_send', 'opgw-' . bin2hex(random_bytes(6)));
    }

    public function testWithoutADedicatedGatewayEverythingGoesThroughTheRoute(): void
    {
        $r = $this->send(['989121290001', '989351290001', '989211290001']);
        $this->assertTrue($r[0], (string)$r[1]);
        $this->assertSame(['989121290001', '989211290001', '989351290001'], $this->sentTo('/vesal/opgw-route'));
        $this->assertSame([], $this->sentTo('/vesal/opgw-mtn'));
    }

    public function testIrancellAndRightelRecipientsGoThroughTheirDedicatedGatewaysAndMciStays(): void
    {
        $this->dedicate($this->mtnId, $this->mtnGateway);
        $this->dedicate($this->rightelId, $this->rightelGateway);

        $r = $this->send(['989121290002', '989351290002', '989211290002', '989361290002']);
        $this->assertTrue($r[0], (string)$r[1]);
        $this->assertSame(['989121290002'], $this->sentTo('/vesal/opgw-route'), 'Hamrah-e Avval keeps the route gateway');
        $this->assertSame(['989351290002', '989361290002'], $this->sentTo('/vesal/opgw-mtn'));
        $this->assertSame(['989211290002'], $this->sentTo('/vesal/opgw-rightel'));

        $this->assertSame($this->mtnGateway, sms_pricing_gateway_for($this->line, 'default', '09351290002'), 'priced on the gateway that carries it');
        $this->assertSame($this->routeGateway, sms_pricing_gateway_for($this->line, 'default', '09121290002'));
    }

    public function testADedicatedGatewayWinsOverTheLinesPin(): void
    {
        db()->prepare('UPDATE ellsms_numbers SET gateway_id = ? WHERE number = ?')->execute([$this->routeGateway, $this->line]);
        $this->dedicate($this->mtnId, $this->mtnGateway);

        $r = $this->send(['989121290003', '989351290003']);
        $this->assertTrue($r[0], (string)$r[1]);
        $this->assertSame(['989121290003'], $this->sentTo('/vesal/opgw-route'));
        $this->assertSame(['989351290003'], $this->sentTo('/vesal/opgw-mtn'));
    }

    public function testALineChoiceAppliesOnlyToThatLine(): void
    {
        $this->dedicate($this->mtnId, $this->mtnGateway, '98' . $this->line);
        $this->dedicate($this->rightelId, $this->rightelGateway, '98' . $this->line);

        $r = $this->send(['989121290006', '989351290006', '989211290006']);
        $this->assertTrue($r[0], (string)$r[1]);
        $this->assertSame(['989121290006'], $this->sentTo('/vesal/opgw-route'));
        $this->assertSame(['989351290006'], $this->sentTo('/vesal/opgw-mtn'), 'the row for 98<line> also matches <line>');
        $this->assertSame(['989211290006'], $this->sentTo('/vesal/opgw-rightel'));

        @file_put_contents(self::$recordFile, '');
        $r = $this->send(['989351290007', '989211290007'], $this->otherLine);
        $this->assertTrue($r[0], (string)$r[1]);
        $this->assertSame(['989211290007', '989351290007'], $this->sentTo('/vesal/opgw-route'), 'another line is not affected');
        $this->assertSame([], $this->sentTo('/vesal/opgw-mtn'));

        $this->assertSame($this->mtnGateway, sms_pricing_gateway_for($this->line, 'default', '09351290008'));
        $this->assertSame($this->routeGateway, sms_pricing_gateway_for($this->otherLine, 'default', '09351290008'));
    }

    public function testALineChoiceWinsOverTheEveryLineChoice(): void
    {
        $this->dedicate($this->mtnId, $this->routeGateway);
        $this->dedicate($this->mtnId, $this->mtnGateway, $this->line);
        $this->assertSame($this->mtnGateway, operator_gateway_id_for_destination('09351290009', $this->line));
        $this->assertSame($this->routeGateway, operator_gateway_id_for_destination('09351290009', $this->otherLine));
        $this->assertNull(operator_gateway_set($this->mtnId, 0, $this->line));
        $this->assertSame(1, (int)db()->query('SELECT COUNT(*) FROM ellsms_sms_operator_gateways')->fetchColumn(), 'clearing a line keeps the every-line row');
    }

    /** «شماره‌ی فرستنده (سورس)»: the provider gets the line with 98 added / removed; the default sends it as is. */
    public function testTheGatewaySendsTheSenderLineWith98AddedOrRemoved(): void
    {
        $db = db();
        $db->prepare("INSERT INTO ellsms_sms_gateway_parameters
                        (gateway_id, connector, location, scope, scope_id, param_key, value_type, value, data_type, status, sort_order, active_slot)
                      VALUES (?, 'send', 'body', 'gateway', NULL, 'from', 'variable', 'sender', 'string', 'active', 10, ?)")
           ->execute([$this->routeGateway, "{$this->routeGateway}:send:body:gateway::from"]);
        $from = function (string $mode): string {
            db()->prepare('UPDATE ellsms_sms_gateways SET source_98 = ?, config_version = config_version + 1 WHERE id = ?')->execute([$mode, $this->routeGateway]);
            $this->resetCaches();
            @file_put_contents(self::$recordFile, '');
            $r = $this->send(['989121290010']);
            $this->assertTrue($r[0], (string)$r[1]);
            $hit = json_decode((string)strtok((string)file_get_contents(self::$recordFile), "\n"), true);
            return (string)(json_decode((string)$hit['body'], true)['from'] ?? '');
        };
        $this->assertSame('as_is', (string)$db->query("SELECT source_98 FROM ellsms_sms_gateways WHERE id = {$this->routeGateway}")->fetchColumn(), 'off by default');
        $this->assertSame($this->line, $from('as_is'));
        $this->assertSame('98' . $this->line, $from('add'));
        $this->assertSame($this->line, $from('strip'));
    }

    /** The numbers page's helpers: one row per line whatever its spelling, replaced across 98… / without 98. */
    public function testSettingALineFromTheNumbersPageReplacesItsOtherSpelling(): void
    {
        $this->dedicate($this->mtnId, $this->routeGateway, '98' . $this->line);
        $this->assertSame([$this->mtnId => $this->routeGateway], operator_gateway_choices_for_line($this->line));

        $this->assertNull(operator_gateway_set_for_line($this->line, $this->mtnId, $this->mtnGateway));
        $this->assertSame([$this->mtnId => $this->mtnGateway], operator_gateway_choices_for_line($this->line));
        $this->assertSame(1, (int)db()->query('SELECT COUNT(*) FROM ellsms_sms_operator_gateways')->fetchColumn(), 'the 98… row was replaced, not kept beside it');

        $this->assertNotNull(operator_gateway_set_for_line($this->line, $this->mtnId, $this->rightelGateway), 'a gateway that does not carry Irancell is refused');
        $this->assertNull(operator_gateway_set_for_line($this->line, $this->mtnId, 0));
        $this->assertSame([], operator_gateway_choices_for_line($this->line));
    }

    public function testADedicatedGatewayThatCannotSendIsNotUsed(): void
    {
        $this->dedicate($this->mtnId, $this->mtnGateway);
        db()->prepare('UPDATE ellsms_sms_gateways SET send_enabled = 0, config_version = config_version + 1 WHERE id = ?')->execute([$this->mtnGateway]);
        $this->resetCaches();

        $r = $this->send(['989351290004']);
        $this->assertTrue($r[0], (string)$r[1]);
        $this->assertSame(['989351290004'], $this->sentTo('/vesal/opgw-route'), 'falls back to the normal choice');
        $this->assertSame([], $this->sentTo('/vesal/opgw-mtn'));
    }

    public function testAGatewayThatDoesNotCarryTheOperatorIsRefused(): void
    {
        $this->assertNotNull(operator_gateway_set($this->mtnId, $this->rightelGateway));
        $this->assertNull(operator_gateway_set($this->mtnId, $this->routeGateway), 'no operator restriction = carries every operator');
        $this->assertNull(operator_gateway_set($this->mtnId, 0));
        $this->assertSame(0, (int)db()->query('SELECT COUNT(*) FROM ellsms_sms_operator_gateways')->fetchColumn());
    }

    public function testTheMigrationCreatedTheIrancellAndRightelSmppGateways(): void
    {
        $db = db();
        $mtn = $db->query("SELECT g.*, c.host, c.port, c.rx_port, c.system_id, c.bind_mode FROM ellsms_sms_gateways g
                           JOIN ellsms_sms_gateway_smpp_connectors c ON c.gateway_id = g.id WHERE g.code = 'smpp_armaghan_mtn'")->fetch();
        $rtl = $db->query("SELECT g.*, c.host, c.port, c.rx_port, c.system_id, c.bind_mode FROM ellsms_sms_gateways g
                           JOIN ellsms_sms_gateway_smpp_connectors c ON c.gateway_id = g.id WHERE g.code = 'smpp_armaghan_rightel'")->fetch();
        $this->assertSame(['smpp', '192.168.111.80', 6663, 15019, 'ArmaghanCo', 'tx_rx', 0],
            [$mtn['protocol'], $mtn['host'], (int)$mtn['port'], (int)$mtn['rx_port'], $mtn['system_id'], $mtn['bind_mode'], (int)$mtn['is_default']]);
        $this->assertSame(['smpp', '192.168.111.80', 5048, 0, 'armaghan', 'trx', 0],
            [$rtl['protocol'], $rtl['host'], (int)$rtl['port'], (int)$rtl['rx_port'], $rtl['system_id'], $rtl['bind_mode'], (int)$rtl['is_default']]);
        $carried = static fn(int $gid): array => array_map('intval', $db->query("SELECT operator_id FROM ellsms_sms_gateway_operators WHERE gateway_id = {$gid}")->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame([$this->mtnId], $carried((int)$mtn['id']));
        $this->assertSame([$this->rightelId], $carried((int)$rtl['id']));
        $choices = [];
        foreach ($this->savedChoices as $row) $choices[(string)$row['sender'] . '|' . (int)$row['operator_id']] = (int)$row['gateway_id'];
        // 2026_12_23 narrowed them to the line 98500040957831: no every-line choice is left.
        $this->assertSame((int)$mtn['id'], $choices['98500040957831|' . $this->mtnId] ?? null);
        $this->assertSame((int)$rtl['id'], $choices['98500040957831|' . $this->rightelId] ?? null);
        $this->assertArrayNotHasKey('|' . $this->mtnId, $choices);
        $this->assertArrayNotHasKey('|' . $this->rightelId, $choices);

        // Without a stored password they are not used: Irancell still goes through the route.
        foreach ($this->savedChoices as $row) {
            $db->prepare('INSERT INTO ellsms_sms_operator_gateways (sender, operator_id, gateway_id) VALUES (?,?,?)')->execute([(string)$row['sender'], (int)$row['operator_id'], (int)$row['gateway_id']]);
        }
        $db->prepare("DELETE FROM ellsms_sms_gateway_secrets WHERE gateway_id IN (?, ?) AND secret_key = 'smpp_password'")->execute([(int)$mtn['id'], (int)$rtl['id']]);
        $this->resetCaches();
        $this->assertSame([], operator_gateway_map());
        $this->assertSame(0, operator_gateway_id_for_destination('09351290005', '98500040957831'));
    }
}
