<?php

declare(strict_types=1);

namespace Tests\Integration;

/** «روش ساخت حساب» = «مستقیم در پایگاه داده»: backend_insert_user() (app/Backend/identity.php). */
final class DirectAccountCreationTest extends IntegrationTestCase
{
    private function data(string $username): array
    {
        return ['username' => $username, 'password' => 'Passw0rd1', 'first_name' => 'علی', 'last_name' => 'رضایی',
            'email' => $username . '@example.com', 'mobile' => 989121234567, 'national_id' => '0012345679', 'domain_id' => 1,
            'gender' => 'MALE', 'code' => '12345678', 'daily_limit' => 1000, 'min_credit_notify' => 0,
            'limit_time_from' => '00:00', 'limit_time_to' => '23:59'];
    }

    public function testTheNewAccountCanSignInAndADuplicateIsRefused(): void
    {
        $username = 'direct_' . bin2hex(random_bytes(4));
        [$ok, $info, $created] = backend_insert_user($this->data($username));
        $this->assertTrue($ok, $info);

        $row = backend_find_user_for_login($username);
        $this->assertSame((int)$created['id'], (int)$row['id']);
        $this->assertSame([1, 0], [(int)$row['active'], (int)$row['deleted']]);
        $this->assertTrue(account_password_verify((int)$row['id'], 'Passw0rd1', (string)$row['password']));
        $this->assertFalse(account_password_verify((int)$row['id'], 'wrong', (string)$row['password']));

        [$ok, , $again] = backend_insert_user($this->data($username));
        $this->assertFalse($ok);
        $this->assertNull($again);
    }

    public function testTheApiStaysTheDefault(): void
    {
        $this->assertSame('api', backend_account_creation_mode());
        $this->assertSame([], backend_direct_creation_missing_columns());
    }
}
