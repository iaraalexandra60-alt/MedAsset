<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\completeness_rate;
use function MedAsset\format_duration;
use function MedAsset\format_percentage;

/**
 * Units and "no data" display of the dashboard indicators
 * (SPEC.md section 7.5: hours and minutes, percentage, "—").
 */
final class DashboardFormattingTest extends TestCase
{
    public static function durations(): array
    {
        return [
            'no data' => [null, '—'],
            'zero' => [0.0, '0 h 00 min'],
            'rounds down below half a minute' => [29.0, '0 h 00 min'],
            'rounds up from half a minute' => [30.0, '0 h 01 min'],
            '82.5 minutes' => [4950.0, '1 h 23 min'],
            '366 minutes' => [21960.0, '6 h 06 min'],
            'more than a day stays in hours' => [100800.0, '28 h 00 min'],
        ];
    }

    #[DataProvider('durations')]
    public function testDurationsAreShownInHoursAndMinutes(?float $seconds, string $expected): void
    {
        $this->assertSame($expected, format_duration($seconds));
    }

    public static function percentages(): array
    {
        return [
            'no data' => [null, '—'],
            'whole number' => [100.0, '100%'],
            'zero' => [0.0, '0%'],
            'one decimal' => [200 / 3, '66.7%'],
            'half' => [50.0, '50%'],
        ];
    }

    #[DataProvider('percentages')]
    public function testPercentages(?float $percentage, string $expected): void
    {
        $this->assertSame($expected, format_percentage($percentage));
    }

    public function testCompletenessRate(): void
    {
        $this->assertNull(completeness_rate(0, 0), 'No completed work orders: no data.');
        $this->assertSame(100.0, (float) completeness_rate(3, 3));
        $this->assertEqualsWithDelta(66.67, completeness_rate(2, 3), 0.01);
    }
}
