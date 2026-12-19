<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use MedAsset\DemandState;
use MedAsset\Integration\PharmaFlowFailure;
use PHPUnit\Framework\TestCase;

use function MedAsset\demand_summary;

/**
 * Totals shown above the infusion pump demand table: only from the data
 * received, with their scope, and never zero when PharmaFlow data is
 * unavailable or no department was reported.
 */
final class DemandSummaryTest extends TestCase
{
    private static function row(string $code, int $operational, int $total, DemandState $state, ?int $open = null, ?int $urgent = null): array
    {
        return ['department_code' => $code, 'operational_pumps' => $operational, 'total_pumps' => $total, 'demand' => $state, 'open_orders' => $open, 'urgent_orders' => $urgent];
    }

    public function testTotalsUseOnlyReportedDepartmentsForOrders(): void
    {
        $summary = demand_summary(['failure' => null, 'rows' => [
            self::row('CARD', 1, 1, DemandState::Reported, 0, 0),
            self::row('ICU', 1, 2, DemandState::Reported, 3, 2),
            self::row('RAD', 0, 0, DemandState::NotReported),
        ]]);

        $this->assertSame(['operational_pumps' => 2, 'total_pumps' => 3, 'open_orders' => 3, 'urgent_orders' => 2, 'reported_departments' => ['CARD', 'ICU']], $summary);
    }

    public function testUnavailableOrUnreportedDataIsNeverZero(): void
    {
        $failed = demand_summary(['failure' => PharmaFlowFailure::Timeout, 'rows' => [self::row('ICU', 2, 2, DemandState::Unavailable)]]);
        $noneReported = demand_summary(['failure' => null, 'rows' => [self::row('RAD', 0, 1, DemandState::NotReported)]]);

        $this->assertSame([2, 2, null, null, []], array_values($failed), 'MedAsset pumps still counted; orders unknown.');
        $this->assertNull($noneReported['open_orders']);
        $this->assertNull($noneReported['urgent_orders']);
    }
}
