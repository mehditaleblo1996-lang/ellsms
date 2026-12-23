<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/app/DeployNotice.php';
require_once dirname(__DIR__, 2) . '/app/HealthWatchdog.php';

/** app/TelegramCards.php and app/DeployNotice.php: how the bot's messages look and how they are posted. */
final class TelegramCardsTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['__telegram_transport']);
        putenv('APP_URL');
        putenv('APP_ENV=testing');
    }

    /** Answers each sendMessage with the next of $answers; returns the requests by reference. */
    private function transport(array &$requests, array $answers): void
    {
        $GLOBALS['__telegram_transport'] = static function (array $fields) use (&$requests, &$answers): string|false {
            $requests[] = $fields;
            $answer = array_shift($answers);
            return $answer === false ? false : json_encode($answer);
        };
    }

    public function testAPlainMessageGetsATitleHeadingsAndReadableValues(): void
    {
        $html = \telegram_text_to_html("⚠️ عنوان\nکاربر: webone\nعنوان: ارسال تست\nلینک: https://x.ir/a?b=1&c=2\n\n💰 مالی\n• کل: ۵ پیام");
        $this->assertStringStartsWith("<b>⚠️ عنوان</b>\n" . \TELEGRAM_DIVIDER, $html);
        $this->assertStringContainsString('کاربر: <code>webone</code>', $html);
        $this->assertStringContainsString('عنوان: <b>ارسال تست</b>', $html);
        $this->assertStringContainsString('لینک: https://x.ir/a?b=1&amp;c=2', $html);
        $this->assertStringContainsString("\n\n<b>💰 مالی</b>\n• کل: <b>۵ پیام</b>", $html);
    }

    public function testCustomerTextIsNeverInterpretedAsMarkup(): void
    {
        $html = \telegram_card('🎫 <i>x</i>', ['نام' => '<b>a', 'خالی' => ''], "</blockquote><a href='http://evil'>x</a>");
        $this->assertStringContainsString('&lt;i&gt;x&lt;/i&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;a', $html);
        $this->assertStringNotContainsString('<a href', $html);
        $this->assertSame(1, substr_count($html, '</blockquote>'));
        $this->assertStringNotContainsString('خالی', $html);
    }

    public function testALongTextIsCutToWhatTelegramTakes(): void
    {
        $html = \telegram_text_to_html("عنوان\n" . str_repeat('الف ', 5000));
        $this->assertLessThan(4096, mb_strlen(strip_tags($html)));
        $this->assertStringEndsWith('…', $html);
        $this->assertStringContainsString('<blockquote expandable>', \telegram_card('t', [], str_repeat('الف ', 300)));
    }

    public function testTimeAndDuration(): void
    {
        $this->assertSame('چهارشنبه ۲ دی ۱۴۰۵ · ۱۴:۳۵', \telegram_time(gmmktime(11, 5, 0, 12, 23, 2026)));
        $this->assertSame('۴۲ ثانیه', \telegram_duration(42));
        $this->assertSame('۲ ساعت و ۱۰ دقیقه', \telegram_duration(7800));
        $this->assertSame('۲ ساعت', \telegram_duration(7170));
        $this->assertSame('۳ روز', \telegram_duration(3 * 86400));
    }

    public function testOnlyLinksTelegramCanOpenBecomeButtons(): void
    {
        putenv('APP_URL=https://panel.example.com');
        $this->assertSame('https://panel.example.com/tickets.php?id=3', \telegram_link_buttons(['x' => '/tickets.php?id=3'])[0][0]['url']);
        putenv('APP_URL=http://localhost');
        $this->assertSame([], \telegram_link_buttons(['x' => '/tickets.php?id=3', 'y' => 'javascript:alert(1)']));
        putenv('APP_URL');
        $this->assertSame([], \telegram_link_buttons(['x' => '/tickets.php?id=3']));
    }

    public function testAMessageTelegramCannotParseIsSentAgainAsPlainText(): void
    {
        putenv('APP_URL=https://panel.example.com');
        $requests = [];
        $this->transport($requests, [['ok' => false, 'error_code' => 400, 'description' => "Bad Request: can't parse entities"],
            ['ok' => true, 'result' => ['message_id' => 9]]]);
        $keyboard = [[['text' => 'دیدم', 'callback_data' => 'hwack:1']]];
        $this->assertSame([true, 'ok', 9], \telegram_post_html('t', '-1', '<b>a &lt; b</b>', ['links' => ['پنل' => '/admin/alerts'], 'keyboard' => $keyboard]));
        $this->assertSame('HTML', $requests[0]['parse_mode']);
        $this->assertCount(2, json_decode($requests[0]['reply_markup'], true)['inline_keyboard']);
        $this->assertArrayNotHasKey('parse_mode', $requests[1]);
        $this->assertSame("a < b\nپنل: https://panel.example.com/admin/alerts", $requests[1]['text']);
        $this->assertSame($keyboard, json_decode($requests[1]['reply_markup'], true)['inline_keyboard'], 'the «دیدم» button stays');
    }

    public function testOtherFailuresAreReportedWithoutASecondMessage(): void
    {
        $requests = [];
        $this->transport($requests, [['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was kicked'], false]);
        $this->assertSame([false, 'Forbidden: bot was kicked', 0], \telegram_post_html('t', '-1', 'x'));
        $this->assertFalse(\telegram_post_html('t', '-1', 'x')[0]);
        $this->assertCount(2, $requests);
    }

    public function testTheWatchdogKeepsItsAcknowledgeButton(): void
    {
        $requests = [];
        $this->transport($requests, [['ok' => true, 'result' => ['message_id' => 1]]]);
        $this->assertSame([true, 'ok'], \health_watchdog_telegram_send('t', '-1', "⛔ دیتابیس\nسرور: srv1", 'abc'));
        $this->assertStringContainsString('<b>⛔ دیتابیس</b>', $requests[0]['text']);
        $this->assertSame('hwack:abc', json_decode($requests[0]['reply_markup'], true)['inline_keyboard'][0][0]['callback_data']);
    }

    private const DEPLOY = "event=success\nstep=status\nseconds=42\nby=root@srv\nbranch=main\nrepo=acme/app\nto=bbbb2222\nmode=quick\n"
        . "plan=migrations workers \nfrom=aaaa1111\nfiles=3\nadded=1200\nremoved=5\ncommits=14\ncommit=bbbb222|Sara|Fix a=b | <x>\n"
        . "migration=2026_01_01_x.sql\nservices=9\n";

    public function testTheDeployMessageIsComplete(): void
    {
        putenv('APP_ENV=production');
        putenv('APP_URL=https://panel.example.com');
        $d = \deploy_notice_parse(self::DEPLOY);
        $html = \deploy_notice_html($d);
        foreach (['✅ دیپلوی با موفقیت انجام شد', 'پروداکشن (panel.example.com)', '<code>main</code>', '<code>aaaa1111</code> ⬅️ <code>bbbb2222</code>',
            '۴۲ ثانیه', '➕ ۱,۲۰۰', 'اجرای مایگریشن‌های دیتابیس', '<code>2026_01_01_x.sql</code>', 'ری‌استارت ورکرها', '۱۴ کامیت',
            'Fix a=b | &lt;x&gt; — Sara', 'و ۱۳ کامیت دیگر', '۹ سرویس در حال اجرا', 'root@srv'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertSame('https://github.com/acme/app/compare/aaaa1111...bbbb2222', \deploy_notice_links($d)['🔍 تغییرها در گیت‌هاب']);
    }

    public function testADeployWithADeadServiceOrAFailureSaysSo(): void
    {
        putenv('APP_ENV=staging');
        $html = \deploy_notice_html(\deploy_notice_parse(self::DEPLOY . "problem=worker|restarting\n"));
        $this->assertStringContainsString('🟡 دیپلوی انجام شد، ولی ۱ سرویس مشکل دارد', $html);
        $this->assertStringContainsString('<code>worker</code>: restarting', $html);
        $this->assertStringContainsString('استیجینگ', $html);

        $html = \deploy_notice_html(\deploy_notice_parse("event=failed\nstep=pull\nexit_code=1\nseconds=2\nbranch=main"));
        $this->assertStringContainsString('❌ دیپلوی ناموفق بود', $html);
        $this->assertStringContainsString('دریافت کد از گیت', $html);
        $this->assertStringContainsString('سرویس‌ها دست نخورده‌اند', $html);
    }

    public function testTheLongestDeployMessageFitsInOneTelegramMessage(): void
    {
        $long = self::DEPLOY . str_repeat('commit=abcdef12|' . str_repeat('n', 60) . '|' . str_repeat('s', 300) . "\n", 12)
            . str_repeat('migration=' . str_repeat('m', 60) . "\n", 30) . str_repeat("problem=some-long-service-name|restarting\n", 30);
        $this->assertLessThan(4096, mb_strlen(html_entity_decode(strip_tags(\deploy_notice_html(\deploy_notice_parse($long))))));
    }
}
