<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Backend/identity.php';

/** backend_user_insert_plan(): which value goes into which column of the backend's user_ table. */
final class DirectAccountPlanTest extends TestCase
{
    private static function col(string $name, string $type = 'varchar', string $nullable = 'NO', ?string $default = null, string $extra = ''): array
    {
        return ['name' => $name, 'type' => $type, 'nullable' => $nullable, 'dflt' => $default, 'extra' => $extra];
    }

    public function testColumnsAreMatchedWhateverTheirSpelling(): void
    {
        $plan = backend_user_insert_plan([
            self::col('id', 'bigint', extra: 'auto_increment'), self::col('username'), self::col('password', 'varbinary'),
            self::col('nationalid'), self::col('daily_limit', 'int'), self::col('created_at', 'datetime'),
            self::col('note', nullable: 'YES'), self::col('locale', default: 'fa'),
        ], ['username' => 'ali', 'password' => 'Passw0rd1', 'national_id' => '0012345679', 'daily_limit' => 50]);
        $this->assertSame([], $plan['missing']);
        $this->assertSame(['username', 'password', 'nationalid', 'daily_limit', 'created_at'], array_keys($plan['values']));
        $this->assertSame(['0012345679', 50], [$plan['values']['nationalid'], $plan['values']['daily_limit']]);
        $this->assertSame(hash('sha256', 'Passw0rd1', true), $plan['values']['password']);
    }

    public function testAnUnknownRequiredColumnIsReportedNotGuessed(): void
    {
        $plan = backend_user_insert_plan([self::col('id', 'bigint'), self::col('username'), self::col('password'), self::col('role', 'int')], []);
        $this->assertSame(['id', 'role'], $plan['missing']);
    }
}
