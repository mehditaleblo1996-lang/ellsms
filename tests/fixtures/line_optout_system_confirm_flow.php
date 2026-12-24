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
check($GLOBALS['fixtureSends'][0]===['5001',['989121230001'],strtr(LINE_OPTOUT_START_TEXT_DEFAULT,['{line}'=>to_persian_digits('5001')])],'unchanged sender and start text');
check(line_optout_process_inbound(['id'=>4,'originator'=>'989121230001','destination'=>'5001','content'=>'12'])===null && count($GLOBALS['fixtureSends'])===1,'same inbound never resent');
check(inbound(5,0,'11')==='stop' && opted()===1 && count($GLOBALS['fixtureSends'])===2 && event(5)===1,'legacy inbound uses line gateway');
$GLOBALS['fixtureSettings']['line_optout_confirm']='0'; line_optout_settings_reset();
check(inbound(6,1,'12')==='start' && opted()===0 && count($GLOBALS['fixtureSends'])===2,'global master off');
$GLOBALS['fixtureSettings']['line_optout_confirm']='1'; line_optout_settings_reset();
db()->exec('UPDATE ellsms_sms_gateways SET optout_confirm_by_gateway=1,optout_confirm_by_ellsms=1 WHERE id=3');
check(inbound(7,3,'11')==='stop' && opted()===1 && count($GLOBALS['fixtureSends'])===2 && count($GLOBALS['fixtureCharges'])===1,'provider billing still takes precedence');
db()->exec('UPDATE ellsms_sms_gateways SET optout_confirm_by_ellsms=0 WHERE id=1');
check(inbound(8,1,'12')==='start' && opted()===0 && count($GLOBALS['fixtureSends'])===2,'turn off immediately');
check(inbound(9,0,'11','5002')==='stop' && count($GLOBALS['fixtureSends'])===2,'unknown gateway defaults off');
check(inbound(10,1,'سلام')===null && count($GLOBALS['fixtureSends'])===2,'non-keyword unaltered');
