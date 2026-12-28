<?php

declare(strict_types=1);

namespace Tests\Integration;

/** «سرعت ارسال صف API» of a gateway (app/Sms/GatewayLimits.php, docs/api-async-send.fa.md). */
final class GatewayLimitsTest extends IntegrationTestCase
{
    /** A second MySQL session: GET_LOCK is held per connection. */
    private function otherSession(): \PDO
    {
        return new \PDO('mysql:host=' . getenv('BACKEND_DB_HOST') . ';port=' . getenv('BACKEND_DB_PORT') . ';dbname=' . getenv('BACKEND_DB_NAME'),
            (string)getenv('BACKEND_DB_USER'), (string)getenv('BACKEND_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    public function testThePoolCoversTheDefaultAndEveryGatewaysOwnConnections(): void
    {
        $this->assertSame(8, gateway_limits_pool_size([]));
        $this->assertSame(48, gateway_limits_pool_size([5 => ['connections' => 40, 'per_second' => null], 6 => ['connections' => null, 'per_second' => 10]]));
        $this->assertSame(200, gateway_limits_pool_size([5 => ['connections' => 200, 'per_second' => null]]));
    }

    public function testAGatewayNeverHasMoreOpenRequestsThanItsConnections(): void
    {
        $limits = [990001 => ['connections' => 2, 'per_second' => null]];
        $other = $this->otherSession();
        foreach ([0, 1] as $slot) {
            $this->assertEquals(1, $other->query('SELECT GET_LOCK(' . $other->quote(gateway_limits_lock_name(990001, $slot)) . ',0)')->fetchColumn());
        }
        $this->assertSame(1, gateway_limits_acquire(990001, 1, $limits, 7), 'both connections are busy: come back in a second');
        $free = gateway_limits_acquire(990002, 1, $limits);
        $this->assertNotSame('', $free, 'another gateway is not affected');
        gateway_limits_release((string)$free);

        $other->query('SELECT RELEASE_LOCK(' . $other->quote(gateway_limits_lock_name(990001, 1)) . ')')->fetchColumn();
        $lock = gateway_limits_acquire(990001, 1, $limits);
        $this->assertSame(gateway_limits_lock_name(990001, 1), $lock);
        gateway_limits_release((string)$lock);
    }

    public function testMessagesPerSecondAreSpacedAndALongWaitIsHandedBack(): void
    {
        db()->exec("INSERT INTO ellsms_sms_gateways (code,name) VALUES ('limits_test','limits')");
        $id = (int)db()->lastInsertId();
        $this->assertTrue(gateway_limits_save($id, '', '100', 1)['ok']);
        $limits = gateway_limits_all();
        $this->assertSame(['connections' => null, 'per_second' => 100], $limits[$id]);

        $start = microtime(true);
        for ($i = 0; $i < 4; ++$i) $this->assertSame('', gateway_limits_acquire($id, 10, $limits));
        $this->assertGreaterThanOrEqual(0.29, microtime(true) - $start, '4 x 10 messages at 100/s: the last leaves after 0.3 s');

        $this->assertSame('', gateway_limits_acquire($id, 1000, $limits));
        $start = microtime(true);
        $wait = gateway_limits_acquire($id, 1, $limits);
        $this->assertIsInt($wait);
        $this->assertGreaterThanOrEqual(9, $wait);
        $this->assertLessThan(1, microtime(true) - $start, 'a worker does not sleep that long');
    }
}
