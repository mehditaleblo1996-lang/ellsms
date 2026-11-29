<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Which recipients count as "the gateway rejected them" for the Telegram alert
 * (app/Sms/GatewayRejectionAlert.php). Pure functions, no database.
 */
final class GatewayRejectionAlertTest extends TestCase
{
    public function testOneRejectedRecipientIsEnoughForAnAlertGroup(): void
    {
        $result = ['sent' => ['989120000001', '989120000002'], 'rejected' => ['989120000003' => 'IpNotValid'], 'http' => 200];
        $groups = gateway_rejection_alert_groups(['989120000001', '989120000002', '989120000003'], $result, ['gateway_id' => 7]);

        $this->assertSame(['gateway_rejected:7:IpNotValid'], array_keys($groups['rejected']));
        $this->assertSame(['989120000003'], $groups['rejected']['gateway_rejected:7:IpNotValid']['destinations']);
        // Gateway 7 also rejected someone, so it has not recovered.
        $this->assertSame([], $groups['accepted_gateways']);
    }

    public function testWholeRequestRefusedFallsBackToTheErrorClass(): void
    {
        // HTTP 428 {"message":"IpNotValid"}: no per-recipient code, classified BackendPermanentFailure.
        $result = ['sent' => [], 'http' => 428, 'error_class' => 'BackendPermanentFailure', 'provider_error_detail' => 'IpNotValid'];
        $groups = gateway_rejection_alert_groups(['989131837483'], $result, ['gateway_id' => 3]);

        $this->assertSame(['gateway_rejected:3:BackendPermanentFailure'], array_keys($groups['rejected']));
    }

    public function testRecipientsThatNeverReachedTheProviderAreNotRejections(): void
    {
        $groups = gateway_rejection_alert_groups(['1', '2'], ['sent' => [], 'not_sent' => true, 'http' => 429], ['gateway_id' => 3]);
        $this->assertSame([], $groups['rejected']);

        $groups = gateway_rejection_alert_groups(['1', '2'], ['sent' => ['1'], 'http' => 200], ['gateway_id' => 3, 'not_sent_destinations' => ['2' => true]]);
        $this->assertSame([], $groups['rejected']);
        $this->assertSame([3], $groups['accepted_gateways']);
    }

    public function testPerDestinationGatewaysAreGroupedSeparately(): void
    {
        $result = ['sent' => ['a'], 'rejected' => ['b' => 'E1', 'c' => 'E1'], 'http' => 200];
        $meta = ['gateway_id' => 1, 'gateway_ids' => ['a' => 1, 'b' => 2, 'c' => 2]];
        $groups = gateway_rejection_alert_groups(['a', 'b', 'c'], $result, $meta);

        $this->assertSame(['gateway_rejected:2:E1'], array_keys($groups['rejected']));
        $this->assertSame(['b', 'c'], $groups['rejected']['gateway_rejected:2:E1']['destinations']);
        $this->assertSame([1], $groups['accepted_gateways']);
    }

    public function testErrorCodesAreBoundedForTheAlertKey(): void
    {
        $this->assertSame('rejected', gateway_rejection_alert_code(''));
        $this->assertSame('rejected', gateway_rejection_alert_code('خطا'));
        $this->assertSame('Ip-Not_Valid.1', gateway_rejection_alert_code('Ip-Not_Valid.1!'));
        $this->assertSame(40, strlen(gateway_rejection_alert_code(str_repeat('x', 100))));
    }
}
