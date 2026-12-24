<?php

declare(strict_types=1);

namespace Tests\Integration;

require_once dirname(__DIR__, 2) . '/app/FinancialLog.php';
require_once dirname(__DIR__, 2) . '/app/Statement.php';
require_once dirname(__DIR__, 2) . '/app/Reports/OperatorReport.php';
require_once dirname(__DIR__, 2) . '/app/Reports/SentMessages.php';

/**
 * «هزینه‌ی تأیید لغو / دریافت مجدد» (app/LineOptoutCharges.php): the gateway's own confirmation of an
 * "11" / "12" is charged to the line's customer at their Persian price, counted in the reports, and
 * kept as a debt when there is no credit.
 */
final class LineOptoutChargesTest extends IntegrationTestCase
{
    private const FA_PRICE = 1500000; // millicredits per part
    private const EN_PRICE = 4000000;

    private string $line = '5000900700';
    private int $owner;
    private int $gatewayId;
    private int $numberId;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('SMS_GATEWAY_TRANSPORT=1');
        line_optout_settings_reset();
        line_optout_charges_cache_reset();
        $db = db();
        $code = 'conf_' . bin2hex(random_bytes(3));
        $db->prepare("INSERT INTO ellsms_sms_gateways (code, name, status, send_mode, send_enabled, status_enabled, is_default, config_version)
                      VALUES (?,?, 'active', 'batch', 1, 0, 0, 1)")->execute([$code, $code]);
        $this->gatewayId = (int)$db->lastInsertId();
        $this->owner = $this->customer(100000);
        $db->prepare('INSERT INTO ellsms_numbers (number, assigned_user_id, gateway_id) VALUES (?,?,?)')->execute([$this->line, $this->owner, $this->gatewayId]);
        $this->numberId = (int)$db->lastInsertId();
        // ELLSMS's own confirmation is a real send; these tests are about the gateway's.
        set_setting('line_optout_confirm', '0');
        sms_pricing_cache_reset();
        gateway_cache_reset();
    }

    protected function tearDown(): void
    {
        putenv('SMS_GATEWAY_TRANSPORT');
        line_optout_settings_reset();
        line_optout_charges_cache_reset();
        sms_pricing_cache_reset();
        gateway_cache_reset();
        parent::tearDown();
    }

    private function customer(int $credit, int $faPrice = self::FA_PRICE): int
    {
        $id = $this->makeUser();
        if ($credit > 0) wallet_credit($id, $credit, 'purchase', 'test', (string)$id, 'test:' . $id);
        $cells = [];
        foreach (array_column(gateway_price_matrix_columns(), 'key') as $column) {
            $cells[gateway_price_key(GATEWAY_PRICE_ALL, (string)$column, 'fa')] = $faPrice;
            $cells[gateway_price_key(GATEWAY_PRICE_ALL, (string)$column, 'en')] = self::EN_PRICE;
        }
        $this->assertTrue(gateway_prices_save($id, $cells, $id)['ok'] ?? false, 'the test price is saved');
        return $id;
    }

    private function enable(int $parts = 1): void
    {
        $this->assertSame(['ok' => true], line_optout_gateway_confirm_save(['id' => $this->owner], $this->gatewayId, true, (string)$parts));
    }

    private function text(string $content, string $from = '09121250001'): array
    {
        db()->prepare('INSERT INTO inbound_message (originator, destination, content) VALUES (?,?,?)')->execute([$from, $this->line, $content]);
        $msg = ['id' => (int)db()->lastInsertId(), 'originator' => $from, 'destination' => $this->line, 'content' => $content];
        line_optout_process_inbound($msg);
        return $msg;
    }

    private function charge(array $msg): array
    {
        $st = db()->prepare('SELECT * FROM ellsms_line_optout_charges WHERE inbound_message_id = ?');
        $st->execute([$msg['id']]);
        return $st->fetch() ?: [];
    }

    private function credit(int $userId): int
    {
        return wallet_balance($userId)['available'];
    }

    public function testNothingIsChargedWhileTheOptionIsOff(): void
    {
        $msg = $this->text('11');
        $this->assertSame([], $this->charge($msg));
        $this->assertSame(100000, $this->credit($this->owner));
    }

    public function testEveryElevenAndTwelveIsChargedAtTheCustomersPersianPriceTimesTheParts(): void
    {
        foreach ([1 => 1500, 2 => 3000, 3 => 4500] as $parts => $cost) {
            $this->enable($parts);
            $before = $this->credit($this->owner);
            $first = $this->text('11');
            $this->text('۱۱'); // a repeat is another confirmation from the gateway
            $this->text('12');
            $this->assertSame($before - 3 * $cost, $this->credit($this->owner), "{$parts} part(s)");
            $charge = $this->charge($first);
            $this->assertSame(['charged', $parts, $cost, $this->owner], [$charge['status'], (int)$charge['parts'], (int)$charge['amount'], (int)$charge['user_id']]);
        }
    }

    public function testOneInboundMessageIsChargedOnce(): void
    {
        $this->enable();
        $msg = $this->text('11');
        line_optout_process_inbound($msg);
        $gateway = ['gateway_id' => $this->gatewayId, 'parts' => 1];
        $this->assertNull(line_optout_charge_record($msg['id'], $this->line, '989121250001', 'stop', $gateway));
        $this->assertFalse(line_optout_charge_collect_one($msg['id']));
        $this->assertSame(98500, $this->credit($this->owner));
    }

    public function testOnlyOneToThreePartsCanBeSaved(): void
    {
        foreach (['0', '4', '', 'x', '1.5'] as $bad) {
            $this->assertFalse(line_optout_gateway_confirm_save(['id' => $this->owner], $this->gatewayId, true, $bad)['ok'], "'{$bad}'");
        }
    }

    public function testTheGatewayTheMessageCameThroughDecides(): void
    {
        $this->enable();
        db()->prepare("INSERT INTO ellsms_sms_gateways (code, name, status, send_mode, send_enabled, status_enabled, is_default, config_version)
                       VALUES ('other_conf', 'o', 'active', 'batch', 1, 0, 0, 1)")->execute();
        $other = (int)db()->lastInsertId();
        db()->prepare("INSERT INTO ellsms_inbound_messages (gateway_id, originator, destination, content, received_at, dedupe_key) VALUES (?,?,?,'11',NOW(),?)")
            ->execute([$other, '989121250001', $this->line, hash('sha256', 'a')]);
        $this->assertNull(line_optout_confirming_gateway((int)db()->lastInsertId(), $this->line));
        $this->assertSame(['gateway_id' => $this->gatewayId, 'parts' => 1], line_optout_confirming_gateway(1, $this->line));
    }

    public function testProviderManagedOptOutDoesNotAddInternalBlacklistAndDebtIsTakenAfterATopUp(): void
    {
        $this->enable(2);
        $poor = $this->customer(1000);
        db()->prepare('UPDATE ellsms_numbers SET assigned_user_id = ? WHERE id = ?')->execute([$poor, $this->numberId]);
        $msg = $this->text('11');
        $this->assertSame([], line_optout_filter($this->line, ['989121250001']));
        $this->assertSame('pending', $this->charge($msg)['status']);
        $this->assertSame(1000, $this->credit($poor), 'nothing is taken, the balance never goes negative');
        $this->assertSame(['count' => 1, 'amount' => 3000], line_optout_debt($poor));
        $ref = sent_report_ref('attempt', (int)$this->charge($msg)['attempt_id']);
        $this->assertNull(sent_report_find($ref, [$poor], true, false));
        $detail = sent_report_find($ref, [$poor], false, true);
        $this->assertSame('debt', $detail['cost_breakdown']['state']);

        $this->assertSame(0, line_optout_charges_collect(true));
        wallet_credit($poor, 5000, 'purchase', 'test', 'topup', 'topup:' . $poor);
        $this->assertSame(1, line_optout_charges_collect(true));
        $this->assertSame(3000, $this->credit($poor));
        $this->assertSame('charged', $this->charge($msg)['status']);
        $this->assertSame(['count' => 0, 'amount' => 0], line_optout_debt($poor));
        $this->assertSame(0, line_optout_charges_collect(true));
    }

    public function testTheFinancialLogNamesIt(): void
    {
        $this->enable(2);
        $this->text('11');
        $this->text('12');
        $st = db()->prepare("SELECT * FROM ellsms_wallet_transactions WHERE user_id = ? AND reference_type = 'line_optout' ORDER BY id");
        $st->execute([$this->owner]);
        $rows = $st->fetchAll();
        $this->assertSame(['بابت لغو پیامک (۱۱)', 'بابت دریافت مجدد پیامک (۱۲)'], array_map('financial_log_row_label', $rows));
        $this->assertStringContainsString('۲ پارت پیامک تأیید', financial_log_description($rows[0]));
        $this->assertSame(['sms_debit', -3000], [$rows[0]['type'], (int)$rows[0]['amount']]);
    }

    public function testConfirmationRowsAndPartsAreAdminOnlyButFinancialChargesRemain(): void
    {
        $this->enable(3);
        $msg = $this->text('11');
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');

        $f = sent_report_filters(['from' => $today, 'to' => $today, 'type' => 'optout'], false, $today);
        $this->assertCount(0, sent_report_page($f, [$this->owner], true)['rows']);
        $this->assertSame(0, sent_report_count($f, [$this->owner], true));
        $page = sent_report_page($f, [$this->owner], false);
        $this->assertCount(1, $page['rows']);
        $this->assertSame(['optout', 3], [$page['rows'][0]['report_type'], (int)$page['rows'][0]['parts']]);
        $ref = sent_report_ref('attempt', (int)$this->charge($msg)['attempt_id']);
        $this->assertNull(sent_report_find($ref, [$this->owner], true, false));
        $detail = sent_report_find($ref, [$this->owner], false, true);
        $this->assertSame(line_optout_default_confirmation_text('stop', $this->line), $detail['content']);
        $this->assertSame(['charged', 4500, 4500], [$detail['cost_breakdown']['state'], $detail['cost_breakdown']['charged'], $detail['cost_breakdown']['formula_amount']]);

        [$from, $to] = local_day_range_to_utc($today, $today);
        $raw = array_values(array_filter(operator_report_raw_rows($from, $to, null, null, null, false, true), fn(array $r): bool => (int)$r['uid'] === $this->owner));
        $this->assertSame([1, 3, 'optout', $this->gatewayId], [(int)$raw[0]['c'], (int)$raw[0]['p'], $raw[0]['ch'], (int)$raw[0]['gwy']]);
        $scope = ['members' => [$this->owner], 'bulk_org' => 0, 'bulk_user' => $this->owner];
        $this->assertSame([], operator_report_raw_rows($from, $to, $scope, null, null, true, false));
        $this->assertSame([], dashboard_recent_messages([$this->owner]));
        $filters = ['from_utc' => $from, 'to_utc' => $to, 'member_ids' => [$this->owner], 'is_admin' => false];
        $this->assertSame(0, report_export_gateway_count(...report_export_gateway_filter_sql($filters)));
        $filters['is_admin'] = true;
        $filters['user_id'] = $this->owner;
        $this->assertSame(1, report_export_gateway_count(...report_export_gateway_filter_sql($filters)));


        $sms = statement_messages($this->owner, $from, $to);
        $this->assertSame([1, 3, 4500], [$sms['messages'], $sms['parts'], $sms['amount']]);
    }

    public function testASharedLineChargesTheCustomerWhoMessagedTheRecipientLast(): void
    {
        $this->enable();
        $a = $this->customer(10000);
        $b = $this->customer(10000, 2000000);
        foreach ([$a, $b] as $id) {
            db()->prepare('INSERT INTO ellsms_number_shares (number_id, user_id, created_by) VALUES (?,?,?)')->execute([$this->numberId, $id, $id]);
        }
        line_optout_charges_cache_reset();
        line_optout_remember_sender($a, $this->line, ['989121250001', '989121250002']);
        line_optout_remember_sender($b, $this->line, ['989121250001']);

        $this->text('11');
        $this->assertSame([10000, 8000], [$this->credit($a), $this->credit($b)], 'the last sender pays, at their own price');
        line_optout_remember_sender($a, $this->line, ['989121250001']);
        $this->text('12');
        $this->assertSame([10000, 6000], [$this->credit($a), $this->credit($b)], '12 is paid by whoever paid the 11');
        $this->text('11', '09121250003');
        $this->assertSame(98500, $this->credit($this->owner), 'nobody messaged them: the owner pays');

        db()->exec("UPDATE ellsms_line_last_senders SET sent_at = NOW() - INTERVAL 8 DAY WHERE mobile = '989121250002'");
        $this->text('11', '09121250002');
        $this->assertSame([10000, 97000], [$this->credit($a), $this->credit($this->owner)], 'outside the window the owner pays');

        set_setting('line_optout_shared_days', '0');
        line_optout_settings_reset();
        $this->text('11');
        $this->assertSame([6000, 95500], [$this->credit($b), $this->credit($this->owner)], '0 days: always the owner');
    }

    public function testAnUnownedLineAndAnAdminsLineCostNobody(): void
    {
        $this->enable();
        db()->prepare('UPDATE ellsms_numbers SET assigned_user_id = NULL WHERE id = ?')->execute([$this->numberId]);
        line_optout_charges_cache_reset();
        $msg = $this->text('11');
        $this->assertSame(['no_payer', null, null], [$this->charge($msg)['status'], $this->charge($msg)['user_id'], $this->charge($msg)['attempt_id']]);

        db()->prepare('UPDATE ellsms_numbers SET assigned_user_id = ? WHERE id = ?')->execute([$this->makeUser(['is_admin' => 1]), $this->numberId]);
        line_optout_charges_cache_reset();
        $this->assertSame('free', $this->charge($this->text('11'))['status']);
    }
}
