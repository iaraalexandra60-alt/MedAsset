<?php
/**
 * Manager dashboard (SPEC.md section 7.5). Values are prepared by
 * manager_dashboard(); this view only displays them.
 *
 * @var array{counts: array<string, int>, indicators: array<string, string>, recent_reports: list<array<string, mixed>>} $dashboard
 * @var array<string, mixed> $demand Prepared by medication_equipment_demand().
 * @var bool $demandFromLocalTestServer True when the PharmaFlow address is a local test server.
 */

use MedAsset\DemandState;
use MedAsset\Integration\PharmaFlowFailure;

use function MedAsset\demand_summary;
use function MedAsset\Web\e;
use function MedAsset\Web\local_datetime;
use function MedAsset\Web\page_url;

$counts = $dashboard['counts'];
$indicators = $dashboard['indicators'];
$summary = demand_summary($demand);
// State of the PharmaFlow request made for this page.
[$connectionClass, $connectionText, $connectionState] = match (true) {
    $demand['failure'] === PharmaFlowFailure::NotConfigured => ['status--neutral', 'Not configured', 'not_configured'],
    $demand['failure'] !== null => ['status--unavailable', 'Not available', 'unavailable'],
    $demandFromLocalTestServer => ['status--available', 'Connected (simulated data)', 'simulated'],
    default => ['status--available', 'Connected', 'connected'],
};
$reportedScope = $summary['reported_departments'] === [] ? 'No department reported' : 'Departments reported: ' . implode(', ', $summary['reported_departments']);
?>
<h1>Dashboard</h1>
<p class="muted">All counts and indicators use all stored records.</p>

<section aria-labelledby="availability-heading" class="dashboard-section">
    <h2 id="availability-heading">Equipment availability</h2>
    <dl class="figures">
        <div class="figure">
            <dt>Available equipment</dt>
            <dd data-figure="available_equipment"><?= e($counts['available_equipment']) ?></dd>
        </div>
        <div class="figure">
            <dt>Unavailable equipment</dt>
            <dd data-figure="unavailable_equipment"><?= e($counts['unavailable_equipment']) ?></dd>
        </div>
    </dl>
</section>

<section aria-labelledby="work-orders-heading" class="dashboard-section">
    <h2 id="work-orders-heading">Work orders</h2>
    <dl class="figures">
        <div class="figure">
            <dt>Open work orders</dt>
            <dd data-figure="open_work_orders"><?= e($counts['open_work_orders']) ?></dd>
        </div>
        <div class="figure">
            <dt>Ongoing work orders <span class="muted">(In progress)</span></dt>
            <dd data-figure="ongoing_work_orders"><?= e($counts['ongoing_work_orders']) ?></dd>
        </div>
    </dl>
    <p class="muted">Assigned and completed work orders are listed on the <a href="<?= e(page_url('work-orders')) ?>">Work Orders</a> screen.</p>
</section>

<section aria-labelledby="indicators-heading" class="dashboard-section">
    <h2 id="indicators-heading">Maintenance indicators</h2>
    <dl class="figures">
        <div class="figure">
            <dt>Mean Time to Assignment (MTTA)</dt>
            <dd data-figure="mtta"><?= e($indicators['mtta']) ?></dd>
        </div>
        <div class="figure">
            <dt>Mean downtime</dt>
            <dd data-figure="mean_downtime"><?= e($indicators['mean_downtime']) ?></dd>
        </div>
        <div class="figure">
            <dt>Record completeness rate</dt>
            <dd data-figure="record_completeness"><?= e($indicators['record_completeness']) ?></dd>
        </div>
    </dl>
</section>

<section aria-labelledby="recent-heading" class="dashboard-section">
    <h2 id="recent-heading">Recent fault reports</h2>
    <?php if ($dashboard['recent_reports'] === []): ?>
        <p class="message">No fault reports have been submitted.</p>
    <?php else: ?>
        <table class="inventory">
            <caption class="visually-hidden">The five most recent fault reports</caption>
            <thead>
            <tr>
                <th scope="col">Report ID</th>
                <th scope="col">Equipment code</th>
                <th scope="col">Equipment name</th>
                <th scope="col">Department</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($dashboard['recent_reports'] as $report): ?>
                <tr data-report-id="<?= e($report['fault_report_id']) ?>">
                    <td data-label="Report ID"><?= e($report['fault_report_id']) ?></td>
                    <td data-label="Equipment code"><a href="<?= e(page_url('equipment') . '&id=' . $report['equipment_id']) ?>"><?= e($report['equipment_code']) ?></a></td>
                    <td data-label="Equipment name"><?= e($report['equipment_name']) ?></td>
                    <td data-label="Department"><?= e($report['department']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section aria-labelledby="demand-heading" class="dashboard-section" data-section="medication-demand">
    <h2 id="demand-heading">Infusion pump demand</h2>
    <p class="demand-meta">
        <span class="status <?= e($connectionClass) ?>" data-pharmaflow-connection="<?= e($connectionState) ?>">PharmaFlow: <?= e($connectionText) ?></span>
        <span class="muted">Read when this page was loaded (<?= e(local_datetime(new \DateTimeImmutable('now'))) ?>). Reload the page for newer figures.</span>
    </p>
    <p class="muted">
        Pumps from <strong>MedAsset</strong> (no pending work order).
        Orders from <strong>PharmaFlow</strong> (Submitted, In preparation or Partially sent).
    </p>
    <?php if ($demandFromLocalTestServer): ?>
        <p class="message message--warning" data-demand-source="local-test-server">
            Simulated PharmaFlow data, for testing only.
        </p>
    <?php endif; ?>

    <?php if ($demand['failure'] !== null): ?>
        <p class="message message--error" data-demand-failure="<?= e($demand['failure']->value) ?>">
            Open medication orders are not available. <?= e($demand['failure']->message()) ?>
        </p>
    <?php endif; ?>

    <?php if ($demand['warnings'] !== []): ?>
        <div class="message message--warning" role="status" data-demand-warning>
            <p><strong>No operational pump</strong> for open medication orders:</p>
            <ul>
                <?php foreach ($demand['warnings'] as $warning): ?>
                    <li><?= e($warning['department_name']) ?>: <?= e($warning['open_orders']) ?> open <?= $warning['open_orders'] === 1 ? 'order' : 'orders' ?><?= $warning['urgent_orders'] > 0 ? ' (' . e($warning['urgent_orders']) . ' urgent)' : '' ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <dl class="figures demand-figures">
        <div class="figure">
            <dt>Operational pumps <span class="figure__scope">All departments · Source: MedAsset</span></dt>
            <dd data-figure="operational_pumps"><?= e($summary['operational_pumps']) ?> <span class="figure__of">of <?= e($summary['total_pumps']) ?></span></dd>
        </div>
        <div class="figure">
            <dt>Reported open orders <span class="figure__scope"><?= e($reportedScope) ?> · Source: PharmaFlow</span></dt>
            <dd data-figure="reported_open_orders"><?= $summary['open_orders'] === null ? '<span class="figure__unknown">Not available</span>' : e($summary['open_orders']) ?></dd>
        </div>
        <div class="figure<?= ($summary['urgent_orders'] ?? 0) > 0 ? ' figure--alert' : '' ?>">
            <dt>Reported urgent orders <span class="figure__scope"><?= e($reportedScope) ?> · Source: PharmaFlow</span></dt>
            <dd data-figure="reported_urgent_orders"><?= $summary['urgent_orders'] === null ? '<span class="figure__unknown">Not available</span>' : e($summary['urgent_orders']) ?></dd>
        </div>
    </dl>

    <table class="inventory demand-table">
        <caption class="visually-hidden">Operational infusion pumps and open medication orders by department</caption>
        <thead>
        <tr>
            <th scope="col">Department</th>
            <th scope="col">Operational pumps <span class="muted">(MedAsset)</span></th>
            <th scope="col">Open medication orders <span class="muted">(PharmaFlow)</span></th>
            <th scope="col">Urgent orders <span class="muted">(PharmaFlow)</span></th>
            <th scope="col">Status</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($demand['rows'] as $row): ?>
            <tr data-department="<?= e($row['department_code']) ?>">
                <td data-label="Department"><?= e($row['department_name']) ?></td>
                <td data-label="Operational pumps" data-operational-pumps="<?= e($row['operational_pumps']) ?>">
                    <?= e($row['operational_pumps']) ?> <span class="muted">of <?= e($row['total_pumps']) ?></span>
                </td>
                <td data-label="Open medication orders" data-open-orders="<?= e($row['demand']->value) ?>">
                    <?php if ($row['demand'] === DemandState::Reported): ?>
                        <?= e($row['open_orders']) ?>
                    <?php elseif ($row['demand'] === DemandState::NotReported): ?>
                        <span class="muted">Not reported by PharmaFlow</span>
                    <?php else: ?>
                        <span class="muted">Not available</span>
                    <?php endif; ?>
                </td>
                <td data-label="Urgent orders" data-urgent-orders="<?= e($row['demand']->value) ?>">
                    <?php if ($row['demand'] === DemandState::Reported && $row['urgent_orders'] > 0): ?>
                        <strong class="urgent-count"><?= e($row['urgent_orders']) ?></strong>
                    <?php elseif ($row['demand'] === DemandState::Reported): ?>
                        <?= e($row['urgent_orders']) ?>
                    <?php else: ?>
                        <span class="muted">—</span>
                    <?php endif; ?>
                </td>
                <td data-label="Status">
                    <?php if ($row['no_operational_pump']): ?>
                        <span class="status status--unavailable">No operational pump</span>
                    <?php else: ?>
                        <span class="muted">—</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($demand['unmatched_departments'] !== []): ?>
        <p class="muted" data-unmatched-departments>
            PharmaFlow codes not in MedAsset (not shown): <?= e(implode(', ', $demand['unmatched_departments'])) ?>.
        </p>
    <?php endif; ?>

    <p class="muted">
        <?php if (in_array(DemandState::NotReported, array_column($demand['rows'], 'demand'), true)): ?>
            <span data-not-reported-note>"Not reported by PharmaFlow": no number was received for this department, which is not the same as zero.</span>
        <?php endif; ?>
        Open orders are not the number of pumps needed at the same time.
    </p>
</section>
