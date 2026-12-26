<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * #35 — low-credit alerts are sent (app/LowCreditAlerts.php): once per period, capped, re-armed by a
 * top-up, only through the channels the organization chose, and never twice for the same claim.
 */
final class LowCreditAlertsTest extends IntegrationTestCase
{
    private array $sms = [];
    private array $emails = [];
    private array $telegram = [];

    private function runAlerts(bool $dryRun = false): array
    {
        return low_credit_alerts_run(
            $dryRun,
            function (string $mobile, string $text): bool { $this->sms[] = [$mobile, $text]; return true; },
            function (string $email, string $title, string $body): bool { $this->emails[] = [$email, $body]; return true; },
            function (string $text, array $options): array { $this->telegram[] = [$text, $options]; return [true, 'ok']; }
        );
    }

    /** An organization whose owner has a mobile/email, with the given balance and preferences. */
    private function makeOrganization(int $balance, array $prefs = []): array
    {
        $ownerId = $this->makeUser();
        $mobile = '98912' . random_int(1000000, 9999999);
        db()->prepare("UPDATE user_ SET firstname = 'Sara', lastname = 'Ahmadi', mobile = ?, email = ? WHERE id = ?")
            ->execute([$mobile, "owner{$ownerId}@example.test", $ownerId]);
        $org = create_organization($ownerId, 'LowCredit Org ' . bin2hex(random_bytes(3)));
        $orgId = (int)$org['organization_id'];
        db()->prepare('UPDATE ellsms_wallet_accounts SET available_balance = ? WHERE user_id = ?')->execute([$balance, $ownerId]);

        $prefs = array_merge([
            'low_credit_alert_enabled' => 1, 'low_credit_threshold' => 100,
            'sms_alert_enabled' => 1, 'email_alert_enabled' => 1, 'alert_mobile' => '', 'alert_email' => '',
        ], $prefs);
        db()->prepare(
            'INSERT INTO ellsms_organization_notification_preferences
               (organization_id, low_credit_alert_enabled, low_credit_threshold, email_alert_enabled, sms_alert_enabled, alert_email, alert_mobile)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([$orgId, $prefs['low_credit_alert_enabled'], $prefs['low_credit_threshold'], $prefs['email_alert_enabled'],
                    $prefs['sms_alert_enabled'], $prefs['alert_email'], $prefs['alert_mobile']]);

        return ['org' => $orgId, 'owner' => $ownerId, 'mobile' => $mobile, 'email' => "owner{$ownerId}@example.test"];
    }

    private function smsTo(string $mobile): array
    {
        return array_values(array_filter($this->sms, fn($m) => $m[0] === $mobile));
    }

    private function emailsTo(string $email): array
    {
        return array_values(array_filter($this->emails, fn($m) => $m[0] === $email));
    }

    private function agePreviousAlert(int $orgId, int $hours): void
    {
        db()->prepare('UPDATE ellsms_organization_notification_preferences
                       SET last_low_credit_alert_at = CURRENT_TIMESTAMP - INTERVAL ? HOUR WHERE organization_id = ?')
            ->execute([$hours, $orgId]);
    }

    public function testBelowThresholdSendsOneSmsAndEmailToTheOwnerAndAPanelNotice(): void
    {
        $o = $this->makeOrganization(50);
        $this->runAlerts();

        $this->assertCount(1, $this->smsTo($o['mobile']));
        $this->assertSame("اعتبار شما ۵۰ ریال میباشد و رو به اتمام است.\nداتیس رایان", $this->smsTo($o['mobile'])[0][1]);
        $this->assertCount(1, $this->emailsTo($o['email']));

        $st = db()->prepare("SELECT COUNT(*) FROM ellsms_notifications WHERE user_id = ? AND event_key = 'credit.low'");
        $st->execute([$o['owner']]);
        $this->assertSame(1, (int)$st->fetchColumn());
    }

    public function testASecondPassInTheSamePeriodSendsNothing(): void
    {
        $o = $this->makeOrganization(50);
        $this->runAlerts();
        $this->runAlerts();
        $this->assertCount(1, $this->smsTo($o['mobile']));
    }

    public function testAfterThePeriodItAlertsAgainButStopsAtTheCap(): void
    {
        putenv('LOW_CREDIT_ALERT_MAX_COUNT=3');
        $o = $this->makeOrganization(50);
        for ($i = 0; $i < 5; $i++) {
            $this->runAlerts();
            $this->agePreviousAlert($o['org'], 25);
        }
        putenv('LOW_CREDIT_ALERT_MAX_COUNT');
        $this->assertCount(3, $this->smsTo($o['mobile']));
    }

    public function testATopUpReArmsTheAlert(): void
    {
        $o = $this->makeOrganization(50);
        $this->runAlerts();
        db()->prepare('UPDATE ellsms_wallet_accounts SET available_balance = 500 WHERE user_id = ?')->execute([$o['owner']]);
        $summary = $this->runAlerts();
        $this->assertGreaterThanOrEqual(1, $summary['reset']);

        db()->prepare('UPDATE ellsms_wallet_accounts SET available_balance = 10 WHERE user_id = ?')->execute([$o['owner']]);
        $this->runAlerts();
        $this->assertCount(2, $this->smsTo($o['mobile']), 'a drop after a top-up must alert again at once');
    }

    public function testNothingIsSentAboveTheThresholdOrWhenDisabled(): void
    {
        $above = $this->makeOrganization(150);
        $disabled = $this->makeOrganization(10, ['low_credit_alert_enabled' => 0]);
        $this->runAlerts();
        $this->assertSame([], $this->smsTo($above['mobile']));
        $this->assertSame([], $this->smsTo($disabled['mobile']));
    }

    public function testOnlyTheChosenChannelsAndRecipientsAreUsed(): void
    {
        $o = $this->makeOrganization(10, ['sms_alert_enabled' => 1, 'email_alert_enabled' => 0, 'alert_mobile' => '989350000001']);
        $this->runAlerts();
        $this->assertCount(1, $this->smsTo('989350000001'), 'alert_mobile overrides the owner mobile');
        $this->assertSame([], $this->smsTo($o['mobile']));
        $this->assertSame([], $this->emailsTo($o['email']), 'email is off for this organization');
    }

    public function testTheClaimIsTakenOnlyOnce(): void
    {
        $o = $this->makeOrganization(10);
        $this->assertTrue(low_credit_alert_claim(db(), $o['org']));
        $this->assertFalse(low_credit_alert_claim(db(), $o['org']), 'a concurrent second claim must lose');
    }

    public function testDryRunListsButNeitherSendsNorClaims(): void
    {
        $o = $this->makeOrganization(10);
        $summary = $this->runAlerts(true);
        $this->assertContains($o['org'], $summary['would_send']);
        $this->assertSame([], $this->smsTo($o['mobile']));
        $this->assertTrue(low_credit_alert_claim(db(), $o['org']), 'dry run must not consume the claim');
    }

    /** An organization in use (a wallet transaction $daysAgo days ago) that has no preferences row. */
    private function makeDefaultOrganization(int $balance, int $daysAgo = 1): array
    {
        $o = $this->makeOrganization($balance);
        db()->prepare('DELETE FROM ellsms_organization_notification_preferences WHERE organization_id = ?')->execute([$o['org']]);
        db()->prepare("INSERT INTO ellsms_wallet_transactions (user_id, type, amount, balance_before, balance_after, idempotency_key, created_at)
                       VALUES (?, 'sms_debit', -1, ?, ?, ?, CURRENT_TIMESTAMP - INTERVAL ? DAY)")
            ->execute([$o['owner'], $balance + 1, $balance, 'lowcredit-' . bin2hex(random_bytes(8)), $daysAgo]);
        return $o;
    }

    public function testTheDefaultIsOffUntilAnAdminSavesIt(): void
    {
        $o = $this->makeDefaultOrganization(10);
        $this->runAlerts();
        $this->assertSame([], $this->smsTo($o['mobile']));
    }

    public function testTheDefaultCoversACustomerWithNoSettingsOncePerPeriod(): void
    {
        $this->assertTrue(low_credit_default_save(true, '۵۰۰,۰۰۰', true, false, 1));
        $low = $this->makeDefaultOrganization(499_999);
        $above = $this->makeDefaultOrganization(500_000);
        $this->assertContains($low['org'], $this->runAlerts(true)['would_send']);
        $this->runAlerts();
        $this->runAlerts();
        $this->assertCount(1, $this->smsTo($low['mobile']));
        $this->assertSame([], $this->emailsTo($low['email']), 'the default channel is SMS only');
        $this->assertSame([], $this->smsTo($above['mobile']));
        $this->assertSame('default', low_credit_mode(profile_notifications_get($low['org'])));
    }

    public function testTheDefaultSkipsUnusedAdminAndClosedAccounts(): void
    {
        low_credit_default_save(true, '500000', true, false, 1);
        $idle = $this->makeDefaultOrganization(0, LOW_CREDIT_DEFAULT_ACTIVE_DAYS + 1);
        $admin = $this->makeDefaultOrganization(0);
        db()->prepare('UPDATE ellsms_meta SET is_admin = 1 WHERE user_id = ?')->execute([$admin['owner']]);
        $closed = $this->makeDefaultOrganization(0);
        db()->prepare('UPDATE ellsms_meta SET panel_access = 0 WHERE user_id = ?')->execute([$closed['owner']]);
        $this->runAlerts();
        foreach ([$idle, $admin, $closed] as $o) {
            $this->assertSame([], $this->smsTo($o['mobile']));
        }
    }

    public function testAnOwnThresholdOrOffWinsOverTheDefault(): void
    {
        low_credit_default_save(true, '500000', true, false, 1);
        $custom = $this->makeDefaultOrganization(200_000);
        $off = $this->makeDefaultOrganization(0);
        $input = ['sms_alert_enabled' => 1, 'low_credit_threshold' => '100000'];
        $this->assertTrue(profile_notifications_save($custom['org'], ['low_credit_mode' => 'custom'] + $input, 1)['ok']);
        $this->assertTrue(profile_notifications_save($off['org'], ['low_credit_mode' => 'off'] + $input, 1)['ok']);
        $this->runAlerts();
        $this->assertSame([], $this->smsTo($custom['mobile']));
        $this->assertSame([], $this->smsTo($off['mobile']));

        profile_notifications_save($custom['org'], ['low_credit_mode' => 'custom', 'low_credit_threshold' => '300000'] + $input, 1);
        $this->runAlerts();
        $this->assertCount(1, $this->smsTo($custom['mobile']));
    }

    public function testANewThresholdReArmsTheAlertButAPlainSaveDoesNot(): void
    {
        $o = $this->makeOrganization(50);
        $this->runAlerts();
        $input = ['low_credit_mode' => 'custom', 'low_credit_threshold' => '100', 'sms_alert_enabled' => 1];
        profile_notifications_save($o['org'], $input, 1);
        $this->runAlerts();
        $this->assertCount(1, $this->smsTo($o['mobile']));

        profile_notifications_save($o['org'], ['low_credit_threshold' => '200'] + $input, 1);
        $this->runAlerts();
        $this->assertCount(2, $this->smsTo($o['mobile']));
    }

    private function setBalance(array $o, int $balance): void
    {
        db()->prepare('UPDATE ellsms_wallet_accounts SET available_balance = ? WHERE user_id = ?')->execute([$balance, $o['owner']]);
    }

    /** Runs a pass at each balance; returns how many SMS were sent after each. */
    private function smsCountsAt(array $o, array $balances): array
    {
        $counts = [];
        foreach ($balances as $balance) {
            $this->setBalance($o, $balance);
            $this->runAlerts();
            $counts[] = count($this->smsTo($o['mobile']));
        }
        return $counts;
    }

    public function testTheLevelsOfAnAmountAndAPercentStep(): void
    {
        $this->assertSame(5_000_000, low_credit_step_size(20_000_000, 'percent', 25));
        $this->assertSame(5_000_000, low_credit_step_size(20_000_000, 'amount', 5_000_000));
        $this->assertSame(0, low_credit_step_size(20_000_000, 'none', 5));
        $this->assertGreaterThan(0, low_credit_step_size(PHP_INT_MAX, 'percent', 99), 'no overflow');
        foreach ([[20_000_000, null], [19_999_999, 20_000_000], [15_000_000, 20_000_000], [14_999_999, 15_000_000],
                  [5_000_000, 10_000_000], [4_999_999, 5_000_000], [0, 5_000_000], [-10, 5_000_000]] as [$balance, $level]) {
            $this->assertSame($level, low_credit_level_crossed($balance, 20_000_000, 5_000_000), "balance {$balance}");
        }
        $this->assertSame(10_000_000, low_credit_level_crossed(0, 20_000_000, 10_000_000), 'zero itself is not a level');
        $this->assertSame(20_000_000, low_credit_level_crossed(3, 20_000_000, 0));
    }

    public function testAStepAlertsOncePerLevelAndNotByTime(): void
    {
        $o = $this->makeOrganization(25_000_000);
        $save = ['low_credit_mode' => 'custom', 'low_credit_threshold' => '20,000,000', 'sms_alert_enabled' => 1,
                 'low_credit_step_type' => 'amount', 'low_credit_step_amount' => '۵,۰۰۰,۰۰۰'];
        $this->assertTrue(profile_notifications_save($o['org'], $save, 1)['ok']);

        $this->assertSame([0, 1, 1, 2], $this->smsCountsAt($o, [20_000_000, 19_000_000, 15_000_000, 14_000_000]));
        $this->agePreviousAlert($o['org'], 24 * 30);
        $this->assertSame([2], $this->smsCountsAt($o, [14_000_000]), 'no reminder however long it stays there');
        $this->assertSame([3, 3], $this->smsCountsAt($o, [2_000_000, 0]), 'two levels in one pass are one SMS');
        profile_notifications_save($o['org'], $save, 1);
        $this->assertSame([3], $this->smsCountsAt($o, [0]), 'a plain save does not repeat it');
        $this->assertStringContainsString('حد هشدار ۵,۰۰۰,۰۰۰ ریال', end($this->telegram)[0], 'the level crossed, not the limit');
    }

    public function testATopUpReArmsOnlyTheLevelsItRoseAbove(): void
    {
        $o = $this->makeOrganization(9_000_000);
        profile_notifications_save($o['org'], ['low_credit_mode' => 'custom', 'low_credit_threshold' => '20000000', 'sms_alert_enabled' => 1,
            'low_credit_step_type' => 'percent', 'low_credit_step_percent' => '25'], 1);
        $this->assertSame([1, 1, 1, 1], $this->smsCountsAt($o, [9_000_000, 10_500_000, 9_900_000, 14_900_000]), 'moving around one level alerts once');
        $this->assertSame([1, 2], $this->smsCountsAt($o, [16_000_000, 14_000_000]));
        $this->assertSame([2, 3], $this->smsCountsAt($o, [30_000_000, 19_000_000]), 'above the limit everything starts again');
    }

    public function testTheDefaultCanHaveAStepAndADryRunFollowsIt(): void
    {
        $this->assertTrue(low_credit_default_save(true, '500000', true, false, 1,
            ['low_credit_default_step_type' => 'percent', 'low_credit_default_step_percent' => '50']));
        $o = $this->makeDefaultOrganization(400_000);
        $this->assertContains($o['org'], $this->runAlerts(true)['would_send']);
        $this->assertSame([1, 1], $this->smsCountsAt($o, [400_000, 300_000]));
        $this->assertNotContains($o['org'], $this->runAlerts(true)['would_send']);
        $this->setBalance($o, 200_000);
        $this->assertContains($o['org'], $this->runAlerts(true)['would_send']);
        $this->assertSame([2], $this->smsCountsAt($o, [200_000]));
    }

    public function testALevelIsClaimedOnlyOnce(): void
    {
        $o = $this->makeOrganization(10);
        $this->assertTrue(low_credit_alert_claim_level(db(), $o['org'], 80));
        $this->assertFalse(low_credit_alert_claim_level(db(), $o['org'], 80), 'a concurrent second claim must lose');
        $this->assertFalse(low_credit_alert_claim_level(db(), $o['org'], 100));
        $this->assertTrue(low_credit_alert_claim_level(db(), $o['org'], 60));
    }

    public function testAStepThatDoesNotFitTheLimitIsRefused(): void
    {
        $o = $this->makeOrganization(50);
        $input = ['low_credit_mode' => 'custom', 'low_credit_threshold' => '20000000'];
        foreach ([['amount', '0'], ['amount', '20000000'], ['amount', '999999'], ['percent', '4'], ['percent', '100'], ['weekly', '5']] as [$type, $value]) {
            $step = ['low_credit_step_type' => $type, 'low_credit_step_amount' => $value, 'low_credit_step_percent' => $value];
            $this->assertSame('invalid_step', profile_notifications_save($o['org'], $input + $step, 1)['reason'], "{$type} {$value}");
        }
        $this->assertTrue(profile_notifications_save($o['org'], $input + ['low_credit_step_type' => 'amount', 'low_credit_step_amount' => '1000000'], 1)['ok']);
        $this->assertFalse(low_credit_default_save(true, '500000', true, false, 1, ['low_credit_default_step_type' => 'amount', 'low_credit_default_step_amount' => '500000']));
    }

    public function testInvalidInputIsRefused(): void
    {
        $o = $this->makeOrganization(50);
        $this->assertFalse(low_credit_default_save(true, '0', true, false, 1));
        $this->assertSame('invalid_threshold', profile_notifications_save($o['org'], ['low_credit_mode' => 'custom', 'low_credit_threshold' => '0'], 1)['reason']);
        $this->assertSame('invalid_threshold', profile_notifications_save($o['org'], ['low_credit_mode' => 'nope'], 1)['reason']);
    }

    public function testTheAdminsTelegramGetsOneMessagePerPassWithEveryAlertedCustomer(): void
    {
        $o = $this->makeOrganization(50);
        $this->runAlerts(true);
        $this->assertSame([], $this->telegram, 'a dry run tells nobody');
        $this->runAlerts();
        $this->assertCount(1, $this->telegram);
        [$text, $options] = $this->telegram[0];
        $this->assertStringContainsString('Sara Ahmadi', $text);
        $this->assertStringContainsString('۵۰ ریال، حد هشدار ۱۰۰ ریال — پیامک ارسال شد', $text);
        $this->assertSame(['/users.php?edit=' . $o['owner']], array_values($options['links']));

        $this->runAlerts();
        $this->assertCount(1, $this->telegram, 'nobody new was alerted');

        $this->makeOrganization(10);
        $this->makeOrganization(20);
        $this->runAlerts();
        $this->assertCount(2, $this->telegram, 'two customers, one message');
        $this->assertStringContainsString('۲ مشتری', $this->telegram[1][0]);
    }

    public function testATelegramFailureDoesNotStopThePassAndALongListIsCut(): void
    {
        $this->makeOrganization(50);
        $summary = low_credit_alerts_run(false, fn() => true, fn() => true, function (): array { throw new \RuntimeException('down'); });
        $this->assertSame(1, $summary['sent']);

        $one = ['user_id' => 1, 'username' => str_repeat('u', 30), 'name' => str_repeat('ن', 90), 'balance' => 9_999_999_999, 'threshold' => 9_999_999_999, 'sms' => false];
        $text = low_credit_alert_telegram_text(array_fill(0, 40, $one));
        $this->assertLessThan(4096, mb_strlen($text));
        $this->assertStringContainsString('و ۱۵ مشتری دیگر', $text);
    }
}
