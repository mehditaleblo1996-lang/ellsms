<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

final class LineOptoutSystemConfirmTest extends TestCase {
    private function database(): PDO {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) self::markTestSkipped('SQLite required');
        return new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    public function testDefaultOffAndEachGatewayIsReadIndependentlyAndFresh(): void {
        $db = $this->database();
        $db->exec('CREATE TABLE ellsms_sms_gateways (id INTEGER PRIMARY KEY, optout_confirm_by_ellsms INTEGER NOT NULL DEFAULT 0, optout_confirm_by_gateway INTEGER NOT NULL DEFAULT 0)');
        $db->exec('INSERT INTO ellsms_sms_gateways (id, optout_confirm_by_gateway) VALUES (1,0),(2,1)');
        self::assertFalse(line_optout_system_confirm_enabled(1, $db));
        self::assertFalse(line_optout_system_confirm_enabled(2, $db));
        $db->exec('UPDATE ellsms_sms_gateways SET optout_confirm_by_ellsms = 1 WHERE id = 1');
        self::assertTrue(line_optout_system_confirm_enabled(1, $db));
        self::assertFalse(line_optout_system_confirm_enabled(2, $db));
        $db->exec('UPDATE ellsms_sms_gateways SET optout_confirm_by_ellsms = 0 WHERE id = 1');
        self::assertFalse(line_optout_system_confirm_enabled(1, $db));
        self::assertFalse(line_optout_system_confirm_enabled(0, $db));
        self::assertFalse(line_optout_system_confirm_enabled(999, $db));
    }

    public function testBeforeMigrationAndUnexpectedFlagFailClosed(): void {
        $db = $this->database();
        $db->exec('CREATE TABLE ellsms_sms_gateways (id INTEGER PRIMARY KEY)');
        $db->exec('INSERT INTO ellsms_sms_gateways VALUES (1)');
        self::assertFalse(line_optout_system_confirm_enabled(1, $db));
        $db->exec('ALTER TABLE ellsms_sms_gateways ADD COLUMN optout_confirm_by_ellsms INTEGER NOT NULL DEFAULT 0');
        self::assertFalse(line_optout_system_confirm_enabled(1, $db));
        $db->exec('UPDATE ellsms_sms_gateways SET optout_confirm_by_ellsms = 2');
        self::assertFalse(line_optout_system_confirm_enabled(1, $db));
    }

    public function testBothDefaultTextsAndVariableLineAreExact(): void {
        self::assertSame("مشترک گرامی\nعضویت شما لغو گردید.\nفعالسازی مجدد ارسال عدد 12", line_optout_default_confirmation_text('stop', '5000314826'));
        self::assertSame("مشترک گرامی\nشماره شما به لیست باشگاه مشتریان 5000314826 اضافه شد", line_optout_default_confirmation_text('start', '5000314826'));
        self::assertSame("مشترک گرامی\nشماره شما به لیست باشگاه مشتریان 5000991234 اضافه شد", line_optout_default_confirmation_text('start', '5000991234'));
    }

    public function testReportTabsAndStoredExportsRespectAdminOnlyVisibility(): void {
        require_once __DIR__ . '/../../app/Reports/SentMessages.php';
        require_once __DIR__ . '/../../app/Reports/ExportJobs.php';
        self::assertArrayHasKey('optout', sent_report_types(true));
        self::assertArrayNotHasKey('optout', sent_report_types(false));
        self::assertFalse(report_export_customer_download_allowed(['filters_json'=>'{"is_admin":false}']));
        self::assertFalse(report_export_customer_download_allowed(['filters_json'=>'{"is_admin":true,"optout_admin_only_version":1}']));
        self::assertFalse(report_export_customer_download_allowed(['filters_json'=>'invalid']));
        self::assertTrue(report_export_customer_download_allowed(['filters_json'=>'{"is_admin":false,"optout_admin_only_version":1}']));
    }

    public function testInboundFlowWithIsolatedTransportAndRealSettingsRead(): void {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true) || !function_exists('proc_open')) self::markTestSkipped('SQLite and proc_open required');
        $process = proc_open([PHP_BINARY, __DIR__ . '/../fixtures/line_optout_system_confirm_flow.php'], [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $err);
        self::assertCount(22, array_filter(explode("\n", $out)), $out);
    }

}
