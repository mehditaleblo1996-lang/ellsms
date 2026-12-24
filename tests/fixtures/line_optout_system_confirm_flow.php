<?php
/** Isolated worker-flow fixture. SQLite claims and stubbed transport; never connects to a gateway. */
declare(strict_types=1);

final class FixtureDb extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        // Translate only the two existing MySQL idempotency statements for the in-memory fixture.
        $query = str_replace(
            ['ON DUPLICATE KEY UPDATE inbound_message_id = inbound_message_id', 'ON DUPLICATE KEY UPDATE id = id'],
            ['ON CONFLICT(inbound_message_id) DO NOTHING', 'ON CONFLICT(originator, mobile) DO NOTHING'],
            $query
        );
        return parent::prepare($query, $options);
    }
}
function db(): PDO { return $GLOBALS['fixtureDb']; }
function setting_fresh(string $key, ?string $default = null): ?string { return $GLOBALS['fixtureSettings'][$key] ?? $default; }
function from_persian_digits(string $s): string { return strtr($s, ['۱'=>'1', '۲'=>'2', '١'=>'1', '٢'=>'2']); }
function to_persian_digits(string $s): string { return strtr($s, ['1'=>'۱','2'=>'۲']); }
function normalize_originator(string $s): ?string { return ctype_digit($s) ? $s : null; }
function normalize_msisdn(string $s): ?string { return ctype_digit($s) ? $s : null; }
function inbound_ellsms_store_available(): bool { return true; }
function sms_gateway_id_for_sender(string $s): int { return $s === '5001' ? 1 : 0; }
function line_optout_confirming_gateway(int $id, string $line): ?array {
    $gateway = line_optout_inbound_gateway_id($id, $line);
    $query = db()->prepare('SELECT optout_confirm_by_gateway FROM ellsms_sms_gateways WHERE id = ?');
    $query->execute([$gateway]);
    return (int)$query->fetchColumn() === 1 ? ['gateway_id'=>$gateway, 'parts'=>1] : null;
}
function line_optout_charge_record(int $id, string $line, string $mobile, string $action, array $gateway): void { $GLOBALS['fixtureCharges'][] = [$id, $action, $gateway]; }
function system_sms_send(int $id, string $line, array $destinations, string $text): array {
    $GLOBALS['fixtureSends'][] = [$line, $destinations, $text];
    return ['ok' => true];
}
final class Logger { public static function info(...$args): void {} public static function warning(...$args): void { throw new RuntimeException('Unexpected warning'); } public static function error(...$args): void { throw new RuntimeException('Unexpected error'); } }
final class Metrics { public static function increment(...$args): void {} }
require __DIR__ . '/../../app/LineOptouts.php';

$GLOBALS['fixtureDb'] = new FixtureDb('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$GLOBALS['fixtureSettings'] = ['line_optout_enabled'=>'1','line_optout_confirm'=>'1'];
$GLOBALS['fixtureSends'] = $GLOBALS['fixtureCharges'] = [];
db()->exec('CREATE TABLE ellsms_sms_gateways (id INTEGER PRIMARY KEY, optout_confirm_by_ellsms INTEGER DEFAULT 0, optout_confirm_by_gateway INTEGER DEFAULT 0)');
db()->exec('CREATE TABLE ellsms_inbound_messages (id INTEGER PRIMARY KEY, gateway_id INTEGER)');
db()->exec('CREATE TABLE ellsms_line_optout_events (inbound_message_id INTEGER PRIMARY KEY, originator TEXT, mobile TEXT, action TEXT, confirmed INTEGER DEFAULT 0)');
db()->exec('CREATE TABLE ellsms_line_optouts (id INTEGER PRIMARY KEY, originator TEXT, mobile TEXT, source TEXT, source_inbound_id INTEGER, UNIQUE(originator,mobile))');
db()->exec('CREATE TABLE ellsms_numbers (number TEXT, assigned_user_id INTEGER)');
db()->exec('INSERT INTO ellsms_numbers VALUES (\'5001\', 1)');
db()->exec('INSERT INTO ellsms_sms_gateways (id) VALUES (1),(2),(3)');
function inbound(int $id, int $gateway, string $keyword, string $line = '5001'): ?string {
    if ($gateway > 0) db()->prepare('INSERT INTO ellsms_inbound_messages VALUES (?,?)')->execute([$id,$gateway]);
    return line_optout_process_inbound(['id'=>$id,'originator'=>'989121230001','destination'=>$line,'content'=>$keyword]);
}
function event(int $id): int { $s=db()->prepare('SELECT confirmed FROM ellsms_line_optout_events WHERE inbound_message_id = ?'); $s->execute([$id]); return (int)$s->fetchColumn(); }
function opted(): int { return (int)db()->query('SELECT COUNT(*) FROM ellsms_line_optouts')->fetchColumn(); }
function check(bool $truth, string $name): void { if (!$truth) throw new RuntimeException($name); echo $name, "\n"; }
check(inbound(1,1,'۱۱') === 'stop' && opted()===1 && count($GLOBALS['fixtureSends'])===0 && event(1)===0,'default off, stop enforced');
check(inbound(2,1,'۱۲') === 'start' && opted()===0 && count($GLOBALS['fixtureSends'])===0,'default off, start enforced');
db()->exec('UPDATE ellsms_sms_gateways SET optout_confirm_by_ellsms=1 WHERE id=1');
check(inbound(3,2,'11')==='stop' && opted()===1 && count($GLOBALS['fixtureSends'])===0,'incoming gateway off despite enabled sender route');
check(inbound(4,1,'12')==='start' && opted()===0 && event(4)===1 && count($GLOBALS['fixtureSends'])===1,'enabled gateway sends start');
check($GLOBALS['fixtureSends'][0]===['5001',['989121230001'],"مشترک گرامی\nشماره شما به لیست باشگاه مشتریان 5001 اضافه شد"],'exact sender and start text');
check(line_optout_process_inbound(['id'=>4,'originator'=>'989121230001','destination'=>'5001','content'=>'12'])===null && count($GLOBALS['fixtureSends'])===1,'same inbound never resent');
check(inbound(5,0,'11')==='stop' && opted()===1 && count($GLOBALS['fixtureSends'])===2 && event(5)===1,'legacy inbound uses line gateway');
check($GLOBALS['fixtureSends'][1][2]==="مشترک گرامی\nعضویت شما لغو گردید.\nفعالسازی مجدد ارسال عدد 12",'exact stop text');
$GLOBALS['fixtureSettings']['line_optout_confirm']='0'; line_optout_settings_reset();
check(inbound(6,1,'12')==='start' && opted()===0 && count($GLOBALS['fixtureSends'])===2,'global master off');
$GLOBALS['fixtureSettings']['line_optout_confirm']='1'; line_optout_settings_reset();
db()->exec('UPDATE ellsms_sms_gateways SET optout_confirm_by_gateway=1,optout_confirm_by_ellsms=1 WHERE id=3');
check(inbound(7,3,'11')==='stop' && opted()===0 && count($GLOBALS['fixtureSends'])===2 && count($GLOBALS['fixtureCharges'])===1,'provider billing takes precedence, no local blacklist');
check(line_optout_process_inbound(['id'=>7,'originator'=>'989121230001','destination'=>'5001','content'=>'11'])===null && count($GLOBALS['fixtureCharges'])===1,'provider replay not charged twice');
db()->exec("INSERT INTO ellsms_line_optouts (originator,mobile,source) VALUES ('5001','989121230001','sms')");
check(inbound(11,3,'12')==='start' && opted()===0 && count($GLOBALS['fixtureSends'])===2 && count($GLOBALS['fixtureCharges'])===2,'provider 12 clears preexisting local membership block');
db()->exec('UPDATE ellsms_sms_gateways SET optout_confirm_by_ellsms=0 WHERE id=1');
check(inbound(8,1,'12')==='start' && opted()===0 && count($GLOBALS['fixtureSends'])===2,'turn off immediately');
check(inbound(9,0,'11','5002')==='stop' && count($GLOBALS['fixtureSends'])===2,'unknown gateway defaults off');
check(inbound(10,1,'سلام')===null && count($GLOBALS['fixtureSends'])===2,'non-keyword unaltered');

// Mandatory report restriction remains in force even without the optional manual-hide schema.
require __DIR__ . '/../../app/HiddenMessages.php';
db()->exec('CREATE TABLE ellsms_message_attempts (id INTEGER PRIMARY KEY, reference_type TEXT NOT NULL)');
db()->exec("INSERT INTO ellsms_message_attempts VALUES (1,'direct_send'),(2,'line_optout'),(3,'schedule')");
$customerRows = db()->query('SELECT a.id FROM ellsms_message_attempts a WHERE 1=1' . hidden_messages_exclude_sql('attempt','a.id',true) . ' ORDER BY a.id')->fetchAll(PDO::FETCH_COLUMN);
$adminRows = db()->query('SELECT a.id FROM ellsms_message_attempts a WHERE 1=1' . hidden_messages_exclude_sql('attempt','a.id',false) . ' ORDER BY a.id')->fetchAll(PDO::FETCH_COLUMN);
check(array_map('intval',$customerRows)===[1,3] && array_map('intval',$adminRows)===[1,2,3], 'customer visibility filters only confirmation rows, admin retains all');

// Exercise the real sent-report and CSV WHERE builders against the same three attempts, plus
// direct detail ID / forged type filters. No provider, database server or authenticated data.
const LINE_OPTOUT_REF_TYPE = "line_optout";
function backend_message_attempts_have_report_columns(): bool { return true; }
function vip_user_ids(): array { return []; }
function vip_condition_sql(string $filter, array $ids, string $col): array { return ['', []]; }
require __DIR__ . '/../../app/ApiMessageIds.php';
require __DIR__ . '/../../app/Reports/SentMessages.php';
require __DIR__ . '/../../app/Reports/ExportJobs.php';
foreach (['attempted_at TEXT', 'status TEXT', 'destination TEXT', 'user_id INTEGER'] as $col) {
    db()->exec('ALTER TABLE ellsms_message_attempts ADD COLUMN ' . $col);
}
db()->exec("UPDATE ellsms_message_attempts SET attempted_at='2026-12-24 10:00:00', status='accepted', destination='989121230001', user_id=7");
$f = ['type'=>'','status'=>'','from_utc'=>'2026-12-24 00:00:00','to_utc'=>'2026-12-25 00:00:00','user_id'=>0,'ref'=>'','sender'=>'','dest'=>'','q'=>''];
function sentIds(array $f, bool $customer): array {
    $q=sent_report_source_query('attempt',$f,[7],$customer);
    $st=db()->prepare('SELECT a.id FROM '.$q['from'].' WHERE '.$q['where'].' ORDER BY a.id');
    $st->execute($q['params']);
    return array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN));
}
check(sentIds($f,true)===[1,3] && sentIds($f,false)===[1,2,3], 'real sent-report list and scoped admin filter');
$f['type']='optout';
check(sentIds($f,true)===[] && sentIds($f,false)===[2], 'forged optout tab cannot expose confirmation');
check(sent_report_find('D2',[7],true,false)===null && sent_report_find('D2',[7],false,false)===null, 'direct customer detail fails closed');
$filters=['from_utc'=>$f['from_utc'],'to_utc'=>$f['to_utc'],'member_ids'=>[7],'is_admin'=>false];
check(report_export_gateway_count(...report_export_gateway_filter_sql($filters))===2, 'CSV customer query excludes confirmation');
$filters['is_admin']=true; $filters['user_id']=7;
check(report_export_gateway_count(...report_export_gateway_filter_sql($filters))===3,'admin CSV includes confirmation');
[$scope,$params]=dashboard_attempt_scope([7]); $st=db()->prepare('SELECT a.id FROM ellsms_message_attempts a WHERE 1=1'.$scope.' ORDER BY a.id'); $st->execute($params);
check(array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN))===[1,3], 'customer dashboard count scope excludes confirmation');
