<?php
declare(strict_types=1);
namespace Tests\Integration;

final class ApiDispatchHttpTest extends \PHPUnit\Framework\TestCase
{
    private static string $baseUrl;
    private string $api;
    private string $key;
    private string $responseBytes;
    private array $procs = [];

    private function makeLine(string $line, string $path): void
    {
        $db = db();
        $code = 'dsgw_' . bin2hex(random_bytes(3));
        $db->prepare("INSERT INTO ellsms_sms_gateways (code, name, status, send_mode, send_enabled, status_enabled, is_default, config_version)
                      VALUES (?,?, 'active', 'batch', 1, 0, 0, 1)")->execute([$code, $code]);
        $gatewayId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO ellsms_sms_gateway_send_connectors
                        (gateway_id, endpoint_url, http_method, content_type, connect_timeout_ms, request_timeout_ms, tls_verify, auth_type, success_rule_json, batch_mapping_json)
                      VALUES (?,?, 'POST','application/json',5000,30000,1,'none',?,?)")
           ->execute([$gatewayId, self::$baseUrl . $path,
                      json_encode(['http' => ['min' => 200, 'max' => 299], 'require_json' => true, 'rules' => []]),
                      json_encode(['correlation_mode' => 'position', 'provider_ids_path' => 'references'])]);
        foreach ([['sender', 'sender', 'string', 20], ['destinations', 'recipients_array', 'string_array', 30], ['contents', 'messages_array', 'string_array', 40]] as [$key, $value, $dataType, $sort]) {
            $db->prepare("INSERT INTO ellsms_sms_gateway_parameters
                            (gateway_id, connector, location, scope, scope_id, param_key, value_type, value, data_type, status, sort_order, active_slot)
                          VALUES (?, 'send', 'body', 'gateway', NULL, ?, 'variable', ?, ?, 'active', ?, ?)")
               ->execute([$gatewayId, $key, $value, $dataType, $sort, "{$gatewayId}:send:body:gateway::{$key}"]);
        }
        $suffix = bin2hex(random_bytes(3));
        $db->prepare('INSERT INTO ellsms_sms_providers (code, name, status) VALUES (?,?,?)')->execute(['p_' . $suffix, 'p', 'active']);
        $providerId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO ellsms_sms_routes (provider_id, code, name, message_type, status, is_default, default_slot, gateway_id) VALUES (?,?,?,?,?,0,NULL,?)')
           ->execute([$providerId, 'r_' . $suffix, 'r', 'default', 'active', $gatewayId]);
        $db->prepare('INSERT INTO ellsms_sender_routes (sender, message_type, route_id, status, active_slot) VALUES (?,?,?,?,?)')
           ->execute([$line, 'default', (int)$db->lastInsertId(), 'active', $line . ':default']);
        $db->prepare('INSERT INTO ellsms_numbers (number, label) VALUES (?,?)')->execute([$line, 'delivery state']);
    }

    /** @return array{0:int, 1:array} [http status, decoded body] */
    private function serve(array $args): string {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->procs[] = proc_open([PHP_BINARY,'-S',$address,...$args], [1=>STDERR,2=>STDERR], $pipes);
        for ($i=0; $i<100; ++$i) {
            if ($s = @stream_socket_client('tcp://'.$address)) {
                fclose($s);
                return 'http://'.$address;
            }
            usleep(50000);
        }
        self::fail('Local test server did not start');
    }

    private function request(string $path, ?array $body=null, ?string $key=null): array {
        $ch=curl_init($this->api.'/api/v1/messages'.$path);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>10,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.($key ?? $this->key)]]);
        if ($body !== null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body));
        $raw=curl_exec($ch);
        $this->responseBytes=$raw;
        return [curl_getinfo($ch,CURLINFO_HTTP_CODE),json_decode($raw,true,flags:JSON_THROW_ON_ERROR)];
    }

    private function tenant(): array {
        $db=db();
        $db->prepare('INSERT INTO user_ (username,active,deleted) VALUES (?,1,0)')->execute(['async_'.bin2hex(random_bytes(5))]);
        $uid=(int)$db->lastInsertId();
        $db->prepare('INSERT INTO ellsms_meta(user_id,panel_access,is_admin,originator) VALUES (?,1,0,?)')->execute([$uid,'5000700303']);
        $org=(int)create_organization($uid,'API queue fixture')['organization_id'];
        $key=api_key_create($org,$uid,'test',[\ApiScopes::MESSAGES_SEND,\ApiScopes::MESSAGES_READ]);
        return [$uid,$key['raw_key'],$org,$key['id']];
    }

    private function assertReceipt(array $data, string $channel='sms'): void {
        self::assertSame(['id','status','sent_count','total_count','channel','sent_by_channel','message','recipients'],array_keys($data));
        self::assertSame('ارسال شد',$data['message']);
        self::assertSame('sent',$data['status']);
        self::assertSame($channel,$data['channel']);
        self::assertSame(['bale'=>0,'sms'=>0],$data['sent_by_channel']);
        self::assertCount($data['total_count'],$data['recipients']);
        foreach ($data['recipients'] as $recipient) self::assertSame(['destination','id'],array_keys($recipient));
    }

    public function testAsyncHttp(): void {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        if (getenv('ELLSMS_ISOLATED_DISPATCH_TEST') !== '1' || getenv('BACKEND_DB_HOST') !== '127.0.0.1') {
            self::markTestSkipped('Use an empty disposable local database exclusively for this test.');
        }
        IntegrationTestCase::ensureSchemaLoaded();
        foreach (['Dashboard','Statement','QueueMonitor','HealthWatchdog','Reports/OperatorReport'] as $file) require_once __DIR__.'/../../app/'.$file.'.php';
        self::assertSame(0,(int)db()->query('SELECT COUNT(*) FROM ellsms_api_dispatch')->fetchColumn());
        self::assertSame(0,(int)db()->query('SELECT COUNT(*) FROM user_')->fetchColumn());
        $record=tempnam(sys_get_temp_dir(),'dispatch');
        foreach (['BILLING_ENABLED'=>'1','API_ENABLED'=>'1','API_ASYNC_SMS'=>'1','SMS_GATEWAY_TRANSPORT'=>'1','ASYNC_RECORD'=>$record,
                  'SMS_GATEWAY_MASTER_KEY'=>bin2hex(random_bytes(32)), 'API_RATE_LIMIT_BURST'=>'1000','API_RATE_LIMIT_PER_MINUTE'=>'1000','WEBHOOK_MASTER_KEY'=>base64_encode(random_bytes(32))] as $k=>$v) putenv("$k=$v");
        self::$baseUrl=$this->serve([__DIR__.'/../fixtures/async_gateway.php']);
        $this->api=$this->serve(['-t',__DIR__.'/../../public']);
        [$uid,$this->key,$org,$keyId]=$this->tenant();
        [, $other]=$this->tenant();
        wallet_credit($uid,10000000,'purchase','test','seed:'.$uid,'seed:'.$uid);
        $this->makeLine('5000700303','/sms');
        $body=['destinations'=>array_map(fn($i)=>sprintf('0912111%04d',$i),range(1,100)),
               'content'=>'slow','client_message_id'=>'first'];
        $t=microtime(true);
        [$code,$raw]=$this->request('',$body);
        $elapsed=microtime(true)-$t;
        self::assertSame(201,$code,json_encode($raw,JSON_UNESCAPED_UNICODE));
        self::assertLessThan(2,$elapsed);
        $receiptBytes=$this->responseBytes;
        $data=$raw['data'];
        $this->assertReceipt($data);
        self::assertSame(100,$data['sent_count']);
        self::assertMatchesRegularExpression('/^[0-9]{16}$/D',$data['id']);
        self::assertSame('sent',$data['status']);
        self::assertSame(100,$data['total_count']);
        self::assertCount(100,array_unique(array_column($data['recipients'],'id')));
        self::assertSame([$code,$raw],$this->request('',$body));
        self::assertSame($receiptBytes,$this->responseBytes);
        self::assertSame(409,$this->request('',array_replace($body,['content'=>'other']))[0]);
        // Fresh fixture only. Model an unexpired receipt issued before the contract change.
        $oldBody=array_replace($body,['client_message_id'=>'legacy-receipt']);
        $legacy=$raw;
        $legacy['data']+=['accepted_count'=>100,'gateway_accepted_count'=>0,'invalid_count'=>0];
        foreach ($legacy['data']['recipients'] as $i=>$row) $legacy['data']['recipients'][$i]['state']='queued';
        $oldBytes=json_encode($legacy,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $lock=idempotency_begin($org,$keyId,'POST /api/v1/messages','legacy-receipt',
            idempotency_request_hash(json_encode($oldBody)),IDEMPOTENCY_CLIENT_MESSAGE_ID_WINDOW_HOURS);
        idempotency_complete($lock['id'],201,$oldBytes,'api_message',$data['id']);
        self::assertSame([201,$legacy],$this->request('',$oldBody));
        self::assertSame($oldBytes,$this->responseBytes);
        self::assertSame(1,(int)db()->query('SELECT COUNT(*) FROM ellsms_api_dispatch')->fetchColumn());
        $path='/'.$data['id'].'/state';
        $one='/'.$data['recipients'][99]['id'].'/state';
        $writeOnly=api_key_create($org,$uid,'send only',[\ApiScopes::MESSAGES_SEND])['raw_key'];
        foreach ([$path,$one] as $p) {
            self::assertSame(403,$this->request($p,null,$writeOnly)[0]);
            self::assertSame(404,$this->request($p,null,$other)[0]);
            $initial=$this->request($p)[1]['data'];
            self::assertSame('sending',$initial['state']);
            self::assertFalse($initial['final']);
        }
        // Only preallocated ID rows exist. No provider result or delivery status exists yet.
        self::assertSame(100,(int)db()->query("SELECT COUNT(*) FROM ellsms_message_attempts
            WHERE status='queued' AND provider_message_id IS NULL AND gateway_id IS NULL
            AND delivery_status IS NULL AND completed_at IS NULL")->fetchColumn());
        $this->assertRecipientStates($data,array_fill(0,100,'queued'));
        self::assertSame('',file_get_contents($record));
        // The waiting queue is visible to the customer, the admin and the watchdog.
        self::assertSame(100,dashboard_queued_count([$uid]));
        self::assertSame(1,queue_monitor_compute()['queues']['api']['ready']);
        $watch=array_column(health_watchdog_check_api_queue(db(),['api_queue_stale_seconds'=>-1]),null,'key');
        self::assertFalse($watch['queue:api']['ok']);
        self::assertStringContainsString('api-dispatch-worker',$watch['queue:api']['detail']);
        self::assertTrue($watch['api_unknown']['ok']);
        self::assertSame(['queued'=>100],$this->reportStatuses($uid));
        self::assertSame(2,(int)db()->query("SELECT COUNT(*) FROM ellsms_usage_reservations
            WHERE reference_type='api_dispatch' AND status='active' AND expires_at IS NULL")->fetchColumn());
        putenv('SMS_GATEWAY_TRANSPORT=0');
        $this->worker(1);
        putenv('SMS_GATEWAY_TRANSPORT=1');
        putenv('API_DISPATCH_MAX_INFLIGHT=1');
        $slot="CONCAT('api:',LEFT(SHA2(DATABASE(),256),32),':0')";
        self::assertSame(1,(int)db()->query("SELECT GET_LOCK($slot,0)")->fetchColumn());
        try {
            $this->worker(2);
            self::assertSame('ready',db()->query('SELECT phase FROM ellsms_api_dispatch')->fetchColumn());
            self::assertSame('',file_get_contents($record));
        } finally {
            db()->query("SELECT RELEASE_LOCK($slot)")->fetchColumn();
        }
        $dispatchStart=microtime(true);
        // Admission has stopped. The supervisor must finish this in-flight call on TERM.
        putenv('API_ASYNC_SMS=0');
        $supervisor=$this->supervisor();
        try {
            for ($i=0;$i<100 && file_get_contents($record)==='';++$i) usleep(30000);
            self::assertSame("100\n",file_get_contents($record));
            self::assertSame(1,$this->health(1)['sending_jobs']);
            $this->worker(2);
        } finally {
            proc_terminate($supervisor,SIGTERM);
            self::assertSame(0,proc_close($supervisor));
            putenv('API_ASYNC_SMS=1');
        }
        self::assertSame(0,$this->health(1)['open_jobs']);
        $supervisor=$this->supervisor();
        try {
            for ($i=0;$i<100 && !is_file(sys_get_temp_dir().'/ellsms-api-dispatch.ready');++$i) usleep(30000);
            self::assertTrue($this->health(0)['healthy']);
            // The Apache image's default stop signal leaves this CLI supervisor polling.
            $heartbeat=sys_get_temp_dir().'/ellsms-api-dispatch.ready';
            $before=filemtime($heartbeat);
            self::assertTrue(proc_terminate($supervisor,SIGWINCH));
            for ($i=0;$i<100;++$i) {
                usleep(30000);
                clearstatcache(true,$heartbeat);
                if (is_file($heartbeat) && filemtime($heartbeat)>$before) break;
            }
            self::assertLessThan(100,$i,'Expected another completed poll after WINCH');
            self::assertTrue($this->health(0)['healthy']);
        } finally {
            $stop=microtime(true);
            proc_terminate($supervisor,SIGTERM);
            self::assertSame(0,proc_close($supervisor));
            fwrite(STDOUT,"idle_term_ms=".round(1000*(microtime(true)-$stop))."\n");
        }
        self::assertFalse($this->health(1)['healthy']);
        putenv('API_DISPATCH_MAX_INFLIGHT=3');
        $dispatchSeconds=microtime(true)-$dispatchStart;
        self::assertGreaterThanOrEqual(2,$dispatchSeconds);
        fwrite(STDOUT,"worker_s=$dispatchSeconds\n");
        self::assertSame("100\n",file_get_contents($record));
        $state=$this->request($path,[])[1]['data'];
        self::assertSame(98,$state['summary']['sent'],json_encode($state['summary']));
        self::assertSame(2,$state['summary']['failed']);
        self::assertSame('undelivered',$this->request($one)[1]['data']['state']);
        self::assertSame(array_column($data['recipients'],'id'),array_column($state['recipients'],'id'));
        self::assertStringNotContainsString('-20',json_encode($state));
        fwrite(STDOUT,"admission_s=$elapsed\n");
        self::assertSame(['available'=>9882400,'reserved'=>0,'total'=>9882400],wallet_balance($uid));
        $db=db();
        self::assertSame(2,(int)$db->query("SELECT COUNT(*) FROM ellsms_message_attempts WHERE error_code='-20'")->fetchColumn());
        self::assertSame(1,(int)$db->query("SELECT COUNT(*) FROM ellsms_webhook_events WHERE event_type='message.sent'")->fetchColumn());
        // The two refusals are failed messages in every report, and an alert for the admin.
        self::assertSame(['failed_send'=>2,'sent'=>98],$this->reportStatuses($uid));
        $counts=dashboard_today_counts([$uid]);
        self::assertSame([98,2],[$counts['sent'],$counts['failed']]);
        [$from,$to]=[gmdate('Y-m-d H:i:s',time()-3600),gmdate('Y-m-d H:i:s',time()+3600)];
        self::assertSame(2,statement_messages($uid,$from,$to)['failed']);
        self::assertSame(0,dashboard_queued_count([$uid]));
        self::assertSame(1,(int)$db->query("SELECT COUNT(*) FROM ellsms_alert_incidents WHERE alert_key LIKE 'gateway_rejected:%:-20'")->fetchColumn());
        $expected=array_merge(array_fill(0,98,'sent'),['failed','failed']);
        $this->assertRecipientStates($data,$expected);
        $attempts=$db->query("SELECT id FROM ellsms_message_attempts WHERE status='accepted' ORDER BY id LIMIT 2")->fetchAll(\PDO::FETCH_COLUMN);
        $providerTime=gateway_status_delivered_at_value(['items'=>['delivered_at_key'=>'done']],
            ['item'=>['done'=>'2026-12-27T21:15:00+03:30']],'delivered');
        self::assertSame('2026-12-27 17:45:00',$providerTime);
        self::assertTrue(gateway_status_record('attempt',(int)$attempts[0],'sent','delivered',$providerTime,'DELIVRD'));
        self::assertTrue(gateway_status_record('attempt',(int)$attempts[1],'sent','undelivered',null,'UNDELIV'));
        $expected[0]='delivered';
        $expected[1]='undelivered';
        $this->assertRecipientStates($data,$expected);
        self::assertSame([$code,$raw],$this->request('',$body));
        self::assertSame($receiptBytes,$this->responseBytes);
        self::assertSame("100\n",file_get_contents($record));
        $summary=$this->request($path)[1]['data']['summary'];
        self::assertSame(1,$summary['delivered']);
        self::assertSame(1,$summary['undelivered']);
        $single=['destinations'=>['09121110001'],'content'=>'reject'];
        self::assertSame(422,$this->request('',['destinations'=>['invalid'],'content'=>'invalid'])[0]);
        self::assertSame(402,$this->request('',$single,$other)[0]);
        $db->exec("INSERT INTO ellsms_line_optouts(originator,mobile) VALUES ('5000700303','989121110002')");
        $reject=$this->request('',array_replace($single,['destinations'=>['09121110001','09121110002','invalid']]))[1]['data'];
        $this->assertReceipt($reject);
        self::assertSame(1,$reject['sent_count']);
        self::assertSame(2,$reject['total_count']);
        $optout=$this->request('/'.$reject['recipients'][1]['id'].'/state')[1]['data'];
        self::assertSame('undelivered',$optout['state']);
        self::assertSame('failed',$optout['recipients'][0]['state']);
        $this->assertLegacyState($optout);
        $this->worker();
        self::assertSame('undelivered',$this->request('/'.$reject['id'].'/state')[1]['data']['state']);
        self::assertSame(9882400,wallet_balance($uid)['available']);
        self::assertSame("100\n1\n",file_get_contents($record));
        $db->exec("CREATE TRIGGER admission_error BEFORE INSERT ON ellsms_api_dispatch FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
        $retry=$single+['client_message_id'=>'retry'];
        self::assertSame(500,$this->request('',$retry)[0]);
        self::assertSame(0,wallet_balance($uid)['reserved']);
        $db->exec('DROP TRIGGER admission_error');
        self::assertSame(201,$this->request('',$retry)[0]);
        $db->exec("UPDATE ellsms_api_dispatch SET phase='claimed',available_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE phase='ready'");
        $this->worker();
        self::assertSame(0,wallet_balance($uid)['reserved']);
        $times=[];
        for ($i=0;$i<20;++$i) {
            $start=microtime(true);
            self::assertSame(201,$this->request('',array_replace($single,['content'=>'fast','client_message_id'=>'job'.$i]))[0]);
            $times[]=(microtime(true)-$start)*1000;
        }
        sort($times);
        fwrite(STDOUT,"n=20 p50_ms={$times[9]} p95_ms={$times[18]}\n");
        self::assertSame(24000,wallet_balance($uid)['reserved']);
        // Three parallel workers drain the one shared queue; every message leaves exactly once.
        $supervisor=$this->supervisor();
        try {
            for ($i=0;$i<200 && wallet_balance($uid)['reserved']>0;++$i) usleep(50000);
        } finally {
            proc_terminate($supervisor,SIGTERM);
            self::assertSame(0,proc_close($supervisor));
        }
        self::assertSame(0,wallet_balance($uid)['reserved']);
        self::assertSame(23,count(file($record)));
        self::assertSame(9858400,wallet_balance($uid)['total']);
        $crash=$this->request('',$single)[1]['data'];
        $db->exec("UPDATE ellsms_api_dispatch SET phase='sending',available_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE phase='ready'");
        $this->worker();
        self::assertSame('unknown',$this->request('/'.$crash['id'].'/state')[1]['data']['state']);
        self::assertSame(23,count(file($record)));
        $unknown=$this->request('',array_replace($single,['content'=>'unknown']))[1]['data'];
        $this->worker();
        self::assertSame('unknown',$this->request('/'.$unknown['id'].'/state')[1]['data']['state']);
        self::assertSame(24,count(file($record)));
        // An unknown outcome is charged at once: nothing stays reserved.
        self::assertSame(['available'=>9856000,'reserved'=>0,'total'=>9856000],wallet_balance($uid));
        $watch=array_column(health_watchdog_check_api_queue($db,['api_queue_stale_seconds'=>120]),null,'key');
        self::assertTrue($watch['queue:api']['ok']);
        self::assertFalse($watch['api_unknown']['ok']);
        self::assertSame(2,$this->reportStatuses($uid)['unknown']);
        self::assertSame(2,(int)$db->query("SELECT COUNT(*) FROM ellsms_api_dispatch WHERE phase='review'")->fetchColumn());
        // A pair of independent PHP HTTP servers forces contention on the same INSERT.
        $parallel=$this->serve(['-t',__DIR__.'/../../public']);
        $multi=curl_multi_init();
        $handles=[];
        foreach ([$parallel,$this->api] as $base) {
            $h=curl_init($base.'/api/v1/messages');
            curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$this->key,'Idempotency-Key: simultaneous'],
                CURLOPT_POSTFIELDS=>json_encode($single)]);
            $handles[]=$h;
            curl_multi_add_handle($multi,$h);
        }
        do {
            curl_multi_exec($multi,$running);
            if ($running) curl_multi_select($multi,0.1);
        } while ($running);
        foreach ($handles as $h) self::assertSame(201,curl_getinfo($h,CURLINFO_HTTP_CODE));
        self::assertSame(curl_multi_getcontent($handles[0]),curl_multi_getcontent($handles[1]));
        self::assertSame(1200,wallet_balance($uid)['reserved']);
        $this->worker();
        self::assertSame(25,count(file($record)));
        self::assertSame(0,wallet_balance($uid)['reserved']);
        // New admissions revert to synchronous. Existing IDs and receipts survive rollback.
        putenv('API_ASYNC_SMS=0');
        $this->api=$this->serve(['-t',__DIR__.'/../../public']);
        self::assertSame([$code,$raw],$this->request('',$body));
        self::assertSame('undelivered',$this->request($one)[1]['data']['state']);
        self::assertSame(402,$this->request('',$single)[0]);
        self::assertSame(26,count(file($record)));
        foreach ([$crash,$unknown] as $i=>$message) {
            $p=proc_open([PHP_BINARY,__DIR__.'/../../cron/api-dispatch.php','--reconcile',$message['id']],
                [0=>['pipe','r'],1=>STDERR,2=>STDERR],$pipes);
            fwrite($pipes[0],json_encode([$message['recipients'][0]['id']=>$i
                ? ['state'=>'accepted','provider_id'=>'7777777777777'] : ['state'=>'rejected']]));
            fclose($pipes[0]);
            self::assertSame(0,proc_close($p));
        }
        self::assertSame(26,count(file($record)));
        self::assertSame(0,wallet_balance($uid)['reserved']);
        // The one proven unsent got its money back, once; the accepted one stays charged.
        self::assertSame(9857200,wallet_balance($uid)['total']);
        self::assertSame(1,(int)$db->query("SELECT COUNT(*) FROM ellsms_wallet_transactions WHERE type='refund' AND reference_type='api_dispatch'")->fetchColumn());
        self::assertSame(0,(int)$db->query("SELECT COUNT(*) FROM ellsms_usage_reservations WHERE reference_type='api_dispatch' AND status='active'")->fetchColumn());
        $this->api=$this->serveAsync();
        $db->exec("CREATE TRIGGER settlement_error BEFORE INSERT ON ellsms_webhook_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
        $receipt=$this->request('',array_replace($single,['content'=>'fast']))[1]['data'];
        $this->worker(1);
        self::assertSame(1200,wallet_balance($uid)['reserved']);
        self::assertSame(27,count(file($record)));
        $db->exec('DROP TRIGGER settlement_error');
        $db->exec("UPDATE ellsms_api_dispatch SET available_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE phase='received'");
        $this->worker();
        self::assertSame(27,count(file($record)));
        self::assertSame(0,wallet_balance($uid)['reserved']);
        self::assertSame('sent',$this->request('/'.$receipt['id'].'/state')[1]['data']['state']);
        $db->exec("UPDATE ellsms_sms_gateway_send_connectors SET request_timeout_ms=500 WHERE endpoint_url LIKE 'http://127.0.0.1:%'");
        $late=$this->request('',array_replace($single,['content'=>'slow']))[1]['data'];
        $this->worker();
        self::assertSame('unknown',$this->request('/'.$late['id'].'/state')[1]['data']['state']);
        self::assertSame(28,count(file($record)));
        $this->worker(2);
        self::assertSame(28,count(file($record)));
        usleep(1700000);
        set_setting('bale_enabled','1');
        set_setting('bale_bot_id','1234');
        set_setting('bale_base_url',self::$baseUrl);
        set_setting('bale_price_credits','1800');
        putenv('BALE_API_ACCESS_KEY=local-test-only');
        $this->api=$this->serveAsync();
        $before=wallet_balance($uid);
        foreach (['bale'=>'accepted','bale_sms'=>'fallback'] as $channel=>$text) {
            $request=['channel'=>$channel,'content'=>$text]+$single;
            [$status,$response]=$this->request('',$request);
            self::assertSame(201,$status);
            $this->assertReceipt($response['data'],$channel);
            self::assertSame($before['reserved']+1800,wallet_balance($uid)['reserved']);
            $this->worker();
            self::assertSame($before['reserved'],wallet_balance($uid)['reserved']);
            self::assertSame($before['total']-($channel==='bale'?1800:1200),wallet_balance($uid)['total']);
            $before=wallet_balance($uid);
        }
        self::assertSame(31,count(file($record)));
        $ambiguous=$this->request('',['content'=>'ambiguous','channel'=>'bale_sms']+$single)[1]['data'];
        $this->worker();
        self::assertSame('unknown',$this->request('/'.$ambiguous['id'].'/state')[1]['data']['state']);
        self::assertSame(32,count(file($record)));
        $this->assertLostReceipt($record,$uid);
        $gateway=(int)$db->query("SELECT gateway_id FROM ellsms_sms_gateway_send_connectors WHERE endpoint_url LIKE 'http://127.0.0.1:%/sms'")->fetchColumn();
        // A changed route prevents dispatch. There can be no negative delivery report.
        $balance=wallet_balance($uid);
        $failed=$this->request('',['destinations'=>['09121110008'],'content'=>'route-change'])[1]['data'];
        $db->prepare("UPDATE ellsms_sms_gateways SET config_version=config_version+1 WHERE id=?")->execute([$gateway]);
        $this->worker();
        foreach ([$failed['id'],$failed['recipients'][0]['id']] as $ref) {
            $state=$this->request('/'.$ref.'/state')[1]['data'];
            self::assertSame('undelivered',$state['state']);
            $this->assertLegacyState($state);
            self::assertTrue($state['final']);
            self::assertSame('failed',$state['recipients'][0]['state']);
            self::assertSame(0,$state['summary']['undelivered']);
        }
        self::assertSame($balance,wallet_balance($uid));
        self::assertCount(33,file($record));
        $db->prepare("INSERT INTO ellsms_sms_gateway_smpp_connectors (gateway_id,host) VALUES (?,'127.0.0.1')")->execute([$gateway]);
        $db->prepare("UPDATE ellsms_sms_gateways SET protocol='smpp',config_version=config_version+1 WHERE id=?")->execute([$gateway]);
        putenv('SMPP_BRIDGE_URL='.self::$baseUrl);
        putenv('SMPP_BRIDGE_TOKEN=test-only');
        $bridge=$this->request('',['destinations'=>['09121110003','09121110004'],'content'=>'bridge'])[1]['data'];
        $this->assertReceipt($bridge);
        $this->worker();
        $summary=$this->request('/'.$bridge['id'].'/state')[1]['data']['summary'];
        self::assertSame(1,$summary['sent']);
        self::assertSame(1,$summary['failed']);
        self::assertSame(34,count(file($record)));
        // A number repeated in one request goes out once; in a new request it is a new message, always.
        $db->prepare("UPDATE ellsms_sms_gateways SET protocol='http',config_version=config_version+1 WHERE id=?")->execute([$gateway]);
        for ($i=1;$i<=3;++$i) {
            [$status,$again]=$this->request('',['destinations'=>['09121110009','+989121110009'],'content'=>'fast']);
            self::assertSame(201,$status);
            self::assertSame(1,$again['data']['total_count']);
            $this->worker();
            self::assertSame(34+$i,count(file($record)));
        }
        // «whatsapp»: the copy is admitted in the same transaction, and a copy that cannot be paid for leaves the SMS alone.
        foreach (['wa_enabled'=>'1','wa_price_text'=>'10'] as $k=>$v) set_setting($k,$v);
        $db->prepare('INSERT INTO ellsms_wa_user_settings (user_id,enabled) VALUES (?,1)')->execute([$uid]);
        $db->prepare("INSERT INTO ellsms_wa_accounts (user_id,phone,status,created_at) VALUES (?,'989120000009','active',NOW())")->execute([$uid]);
        $waKey=api_key_create($org,$uid,'wa',[\ApiScopes::MESSAGES_SEND,\ApiScopes::WHATSAPP_SEND])['raw_key'];
        [$status,$both]=$this->request('',['destinations'=>['09121110010'],'content'=>'fast','whatsapp'=>true],$waKey);
        self::assertSame([201,'queued',10],[$status,$both['data']['whatsapp']['status'],$both['data']['whatsapp']['max_cost']]);
        $db->prepare('UPDATE ellsms_wa_user_settings SET price_text=100000000 WHERE user_id=?')->execute([$uid]);
        [$status,$both]=$this->request('',['destinations'=>['09121110011'],'content'=>'fast','whatsapp'=>true],$waKey);
        self::assertSame([201,'insufficient_credit'],[$status,$both['data']['whatsapp']['reason']]);
        self::assertSame(1,(int)$db->query('SELECT COUNT(*) FROM ellsms_wa_campaigns')->fetchColumn());
        $this->assertTehranTimes($data,(int)$attempts[0],$uid,$org);
        unlink($record);
    }

    private function assertTehranTimes(array $data,int $attempt,int $uid,int $org): void {
        $db=db();
        $created=strtotime('2026-12-27 17:45:37 UTC');
        $delivered=$created-37;
        $checked=strtotime('2026-12-27 21:40:01 UTC');
        $db->prepare('UPDATE ellsms_api_messages SET created_at=FROM_UNIXTIME(?) WHERE public_id=?')
            ->execute([$created,$data['id']]);
        $db->prepare('UPDATE ellsms_message_attempts SET attempted_at=FROM_UNIXTIME(?),delivered_at=FROM_UNIXTIME(?),delivery_checked_at=NULL WHERE id=?')
            ->execute([$created,$delivered,$attempt]);
        foreach ([$data['id'],$data['recipients'][0]['id'],'D'.$attempt] as $ref) {
            $path='/'.$ref.'/state';
            $get=$this->request($path)[1]['data'];
            $this->assertLegacyState($get);
            self::assertSame('2026-12-27 21:15:37',$get['created_at']);
            self::assertSame('2026-12-27 21:15:00',$get['recipients'][0]['delivered_at']);
            self::assertNull($get['recipients'][0]['checked_at']);
            self::assertSame($get,$this->request($path,[])[1]['data']);
        }
        $db->prepare("INSERT INTO ellsms_bulk_jobs (user_id,organization_id,type,title,originator,status,total_rows)
            VALUES (?,?,'p2p','local time','5000700303','done',1)")->execute([$uid,$org]);
        $job=$db->lastInsertId();
        $db->prepare("INSERT INTO ellsms_bulk_items (job_id,mobile,content,status,delivery_status,created_at,delivered_at,delivery_checked_at)
            VALUES (?,'989121110001','fixture','sent','delivered',FROM_UNIXTIME(?),FROM_UNIXTIME(?),FROM_UNIXTIME(?))")
            ->execute([$job,$created,$delivered,$checked]);
        $item=(int)$db->lastInsertId();
        foreach (['B'.$item,message_public_id('bulk',$item)] as $ref) {
            $get=$this->request('/'.$ref.'/state')[1]['data'];
            $this->assertLegacyState($get);
            self::assertSame('2026-12-27 21:15:37',$get['created_at']);
            self::assertSame('2026-12-27 21:15:00',$get['recipients'][0]['delivered_at']);
            self::assertSame('2026-12-28 01:10:01',$get['recipients'][0]['checked_at']);
        }
    }

    private function assertLegacyState(array $data): void {
        self::assertSame(['id','send_status','state','final','summary','recipients','created_at'],array_keys($data));
        self::assertContains($data['send_status'],['sent','partially_sent','failed']);
        self::assertContains($data['state'],['delivered','partially_delivered','sent','undelivered','sending','cancelled','unknown','not_available']);
        $summary=array_fill_keys(['delivered','undelivered','sent','failed','unknown','not_available','queued','cancelled'],0);
        foreach ($data['recipients'] as $recipient) {
            self::assertSame(['id','destination','state','delivered_at','checked_at'],array_keys($recipient));
            self::assertArrayHasKey($recipient['state'],$summary);
            ++$summary[$recipient['state']];
        }
        self::assertSame($summary,$data['summary']);
    }

    private function assertRecipientStates(array $data,array $states): void {
        [$code,$response]=$this->request('/'.$data['id'].'/state');
        self::assertSame(200,$code);
        $batch=$response['data'];
        $this->assertLegacyState($batch);
        self::assertSame($states[0]==='queued'?'sent':'partially_sent',$batch['send_status']);
        self::assertSame($data['id'],$batch['id']);
        self::assertFalse($batch['final']);
        self::assertSame($states,array_column($batch['recipients'],'state'));
        foreach ($data['recipients'] as $index=>$recipient) {
            $id=$recipient['id'];
            self::assertMatchesRegularExpression('/^[0-9]{15}$/D',$id);
            self::assertSame($id,$batch['recipients'][$index]['id']);
            self::assertSame($recipient['destination'],$batch['recipients'][$index]['destination']);
            [$code,$response]=$this->request('/'.$id.'/state');
            self::assertSame(200,$code);
            $single=$response['data'];
            self::assertSame($id,$single['id']);
            $this->assertLegacyState($single);
            self::assertSame($states[$index]==='failed'?'failed':'sent',$single['send_status']);
            self::assertSame(['queued'=>'sending','failed'=>'undelivered'][$states[$index]] ?? $states[$index],$single['state']);
            self::assertSame(!in_array($states[$index],['queued','sent'],true),$single['final']);
            self::assertSame([$batch['recipients'][$index]],$single['recipients']);
        }
    }

    private function assertLostReceipt(string $record,int $uid): void {
        $db=db();
        $before=wallet_balance($uid);
        $body=['destinations'=>['09121110007'],'content'=>'accept-before-loss','client_message_id'=>'lost-receipt'];
        [$status,$response]=$this->request('',$body);
        $bytes=$this->responseBytes;
        self::assertSame(201,$status);
        $id=$response['data']['id'];
        $held=wallet_balance($uid);
        self::assertSame($before['reserved']+1200,$held['reserved']);
        self::assertSame($before['total'],$held['total']);
        // Reject just the first durable write after a positive provider response.
        $db->exec("CREATE TRIGGER lose_receipt BEFORE UPDATE ON ellsms_api_dispatch FOR EACH ROW
            BEGIN IF NEW.phase='received' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='lost receipt'; END IF; END");
        try {
            $this->worker(1);
        } finally {
            $db->exec('DROP TRIGGER lose_receipt');
        }
        self::assertSame("accepted:8181818181\n",file($record)[32]);
        $expire=$db->prepare("UPDATE ellsms_api_dispatch d JOIN ellsms_api_messages m ON d.message_id=m.id
            SET d.available_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND
            WHERE m.public_id=? AND d.phase='sending' AND d.result_json IS NULL");
        $expire->execute([$id]);
        self::assertSame(1,$expire->rowCount());
        $this->worker();
        $this->worker(2);
        foreach ([$id,$response['data']['recipients'][0]['id']] as $ref) {
            $state=$this->request('/'.$ref.'/state')[1]['data'];
            self::assertSame('unknown',$state['state']);
            $this->assertLegacyState($state);
            self::assertFalse($state['final']);
            self::assertSame($ref,$state['id']);
        }
        self::assertSame([$status,$response],$this->request('',$body));
        self::assertSame($bytes,$this->responseBytes);
        self::assertSame(33,count(file($record)));
        // The gateway did accept it, and it is charged although its answer was lost.
        self::assertSame(['available'=>$held['available'],'reserved'=>$before['reserved'],'total'=>$before['total']-1200],wallet_balance($uid));
        $ledger=$db->prepare("SELECT COUNT(*) FROM ellsms_wallet_transactions WHERE reference_type='api_dispatch' AND reference_id=? AND idempotency_key LIKE 'commit:%'");
        $ledger->execute([$id]);
        self::assertSame(1,(int)$ledger->fetchColumn());
    }

    /** Stored status => messages, as the status and operator reports count one user's direct sends. */
    private function reportStatuses(int $uid): array {
        $out=[];
        $rows=operator_report_raw_rows(gmdate('Y-m-d H:i:s',time()-3600),gmdate('Y-m-d H:i:s',time()+3600),['members'=>[$uid]],null,null,false,false);
        foreach ($rows as $row) {
            $status=operator_report_row_status($row);
            $out[$status]=($out[$status] ?? 0)+(int)$row['c'];
        }
        ksort($out);
        return $out;
    }

    private function serveAsync(): string {
        putenv('API_ASYNC_SMS=1');
        return $this->serve(['-t',__DIR__.'/../../public']);
    }

    private function supervisor() {
        return proc_open([PHP_BINARY,__DIR__.'/../../cron/api-dispatch-supervisor.php'],
            [1=>STDERR,2=>STDERR],$pipes);
    }

    private function health(int $exit): array {
        $p=proc_open([PHP_BINARY,__DIR__.'/../../cron/api-dispatch.php','--health'],
            [1=>['pipe','w'],2=>STDERR],$pipes);
        $raw=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame($exit,proc_close($p));
        return json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
    }

    private function worker(int $exit=0): void {
        usleep(120000);
        $p=proc_open([PHP_BINARY,__DIR__.'/../../cron/api-dispatch.php'],[1=>STDERR,2=>STDERR],$pipes);
        self::assertSame($exit,proc_close($p));
    }

    protected function tearDown(): void {
        foreach ($this->procs as $p) {proc_terminate($p);proc_close($p);}
    }
}
