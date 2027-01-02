<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/app/Dashboard.php';

/** The pure parts behind the dashboard's hourly curve and its 7 / 30 day chart. */
final class DashboardCurveTest extends TestCase
{
    public function testThePathRunsFromTheRightAndScalesToTheHighestValue(): void
    {
        self::assertSame('M90 100L70 0L50 50', dashboard_line_path([0, 10, 5], 10, 5, 100, 100));
    }

    public function testAnEmptyDayIsAFlatLineAtTheBottom(): void
    {
        self::assertSame('M75 40L25 40', dashboard_line_path([0, 0], 0, 2, 100, 40));
    }

    public function testOnlyThirtyDaysIsAnAlternativeToTheWeek(): void
    {
        self::assertSame(30, dashboard_chart_days('30'));
        foreach (['', '7', '365', '30 ', ['30'], null] as $value) {
            self::assertSame(7, dashboard_chart_days($value));
        }
    }
}
