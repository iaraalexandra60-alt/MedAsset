<?php

/*
 * Manager dashboard (SPEC.md section 7.5).
 */

declare(strict_types=1);

namespace MedAsset;

use PDO;

use function MedAsset\Data\fetch_dashboard_figures;
use function MedAsset\Data\list_recent_fault_reports;

const RECENT_FAULT_REPORTS_LIMIT = 5;
const NO_DATA = '—';

/**
 * Dashboard counts, indicators (formatted for display) and the five most
 * recent fault reports.
 *
 * @return array{
 *     counts: array{available_equipment: int, unavailable_equipment: int, open_work_orders: int, ongoing_work_orders: int},
 *     indicators: array{mtta: string, mean_downtime: string, record_completeness: string},
 *     recent_reports: list<array<string, mixed>>
 * }
 */
function manager_dashboard(PDO $pdo): array
{
    $figures = fetch_dashboard_figures($pdo);

    return [
        'counts' => [
            'available_equipment' => $figures['available_equipment'],
            'unavailable_equipment' => $figures['unavailable_equipment'],
            'open_work_orders' => $figures['open_work_orders'],
            'ongoing_work_orders' => $figures['ongoing_work_orders'],
        ],
        'indicators' => [
            'mtta' => format_duration($figures['mtta_seconds']),
            'mean_downtime' => format_duration($figures['downtime_seconds']),
            'record_completeness' => format_percentage(
                completeness_rate($figures['complete_records'], $figures['completed_work_orders'])
            ),
        ],
        'recent_reports' => list_recent_fault_reports($pdo, RECENT_FAULT_REPORTS_LIMIT),
    ];
}

/**
 * Record completeness rate in percent, or null when there are no
 * completed work orders.
 */
function completeness_rate(int $completeRecords, int $completedWorkOrders): ?float
{
    return $completedWorkOrders === 0 ? null : 100 * $completeRecords / $completedWorkOrders;
}

/**
 * Formats a duration in hours and minutes (rounded to the nearest
 * minute; hours are not converted to days), or "—" when there is no data.
 * Example: 21960 seconds -> "6 h 06 min".
 */
function format_duration(?float $seconds): string
{
    if ($seconds === null) {
        return NO_DATA;
    }
    $minutes = (int) round($seconds / 60);

    return sprintf('%d h %02d min', intdiv($minutes, 60), $minutes % 60);
}

/**
 * Formats a percentage with at most one decimal place, or "—" when there
 * is no data. Examples: 100.0 -> "100%", 66.666 -> "66.7%".
 */
function format_percentage(?float $percentage): string
{
    if ($percentage === null) {
        return NO_DATA;
    }
    $rounded = round($percentage, 1);

    return ($rounded === floor($rounded) ? sprintf('%d', $rounded) : sprintf('%.1f', $rounded)) . '%';
}
