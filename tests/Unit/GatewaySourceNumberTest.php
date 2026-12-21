<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** «شماره‌ی فرستنده (سورس)»: افزودن / حذف 98 per gateway (gateway_source_number()). */
final class GatewaySourceNumberTest extends TestCase
{
    public function testDefaultLeavesTheLineAsIs(): void
    {
        $this->assertSame('as_is', gateway_source_98_mode([]));
        $this->assertSame('as_is', gateway_source_98_mode(['source_98' => 'bogus']));
        $this->assertSame('500040957831', gateway_source_number('500040957831', 'as_is'));
        $this->assertSame('98500040957831', gateway_source_number('98500040957831', 'as_is'));
    }

    public function testAdd98(): void
    {
        $this->assertSame('98500040957831', gateway_source_number('500040957831', 'add'));
        $this->assertSame('98500040957831', gateway_source_number('98500040957831', 'add'), 'already there: not doubled');
    }

    public function testStrip98(): void
    {
        $this->assertSame('500040957831', gateway_source_number('98500040957831', 'strip'));
        $this->assertSame('500040957831', gateway_source_number('500040957831', 'strip'));
        $this->assertSame('98', gateway_source_number('98', 'strip'), 'nothing would be left');
    }

    public function testAlphanumericSenderIsNeverTouched(): void
    {
        $this->assertSame('DatisRayan', gateway_source_number('DatisRayan', 'add'));
        $this->assertSame('98Shop', gateway_source_number('98Shop', 'strip'));
        $this->assertSame('', gateway_source_number('', 'add'));
    }
}
