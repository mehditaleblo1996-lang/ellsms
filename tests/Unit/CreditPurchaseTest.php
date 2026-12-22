<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The invoice formula of buying credit by number of SMS (app/CreditPurchase.php). */
final class CreditPurchaseTest extends TestCase
{
    public function testAmountsFollowTheFormula(): void
    {
        // 10,000 SMS at 1,150 Rial: VAT is on the product only, revenue is 40 Rial per SMS.
        self::assertSame(
            ['credits' => 11_500_000, 'tax' => 1_150_000, 'public_revenue' => 400_000, 'total' => 13_050_000],
            credit_purchase_amounts(10_000, 1_150_000, 10)
        );
    }

    public function testAFractionalTariffIsRoundedOnceOnTheProduct(): void
    {
        self::assertSame(1251, credit_purchase_amounts(1, 1_250_500, 10)['credits']);
        self::assertSame(1_250_500, credit_purchase_amounts(1000, 1_250_500, 10)['credits']);
        self::assertSame('1,250.5', credit_purchase_format_unit(1_250_500));
        self::assertSame('1,200', credit_purchase_format_unit(1_200_000));
    }

    public function testCountForARialAmountReachesIt(): void
    {
        self::assertSame(84, credit_purchase_count_for_rial(100_000, 1_200_000));
        self::assertSame(100, credit_purchase_count_for_rial(100_000, 1_000_000));
        self::assertSame(0, credit_purchase_count_for_rial(100_000, 0));
    }

    public function testTheLargestPurchaseStaysAnInteger(): void
    {
        $a = credit_purchase_amounts(CREDIT_PURCHASE_MAX_COUNT, 50_000_000, 10);
        self::assertSame(5_000_000_000_000, $a['credits']);
        self::assertSame(5_504_000_000_000, $a['total']);
    }
}
