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

use function MedAsset\Web\e;
use function MedAsset\Web\page_url;

$counts = $dashboard['counts'];
$indicators = $dashboard['indicators'];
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
    <h2 id="demand-heading">Medication-related equipment demand</h2>
    <p class="muted">
        Operational infusion pumps come from MedAsset: pumps without a pending work order.
        Open medication orders come from <strong>PharmaFlow</strong>: orders that need an infusion pump
        and are Submitted, In preparation or Partially sent. Urgent orders are part of the open orders.
        PharmaFlow is asked each time this page loads.
    </p>
    <?php if ($demandFromLocalTestServer): ?>
        <p class="message message--warning" data-demand-source="local-test-server">
            PharmaFlow address: a local test server. These numbers are not real PharmaFlow data.
        </p>
    <?php endif; ?>

    <?php if ($demand['failure'] !== null): ?>
        <p class="message message--error" data-demand-failure="<?= e($demand['failure']->value) ?>">
            Open medication orders are not available. <?= e($demand['failure']->message()) ?>
            The rest of the dashboard is not affected.
        </p>
    <?php endif; ?>

    <?php if ($demand['warnings'] !== []): ?>
        <div class="message message--warning" role="status" data-demand-warning>
            <p><strong>No operational infusion pump</strong> in a department with open medication orders that need one:</p>
            <ul>
                <?php foreach ($demand['warnings'] as $warning): ?>
                    <li><?= e($warning['department_name']) ?>: <?= e($warning['open_orders']) ?> open <?= $warning['open_orders'] === 1 ? 'order' : 'orders' ?><?= $warning['urgent_orders'] > 0 ? ' (' . e($warning['urgent_orders']) . ' urgent)' : '' ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <table class="inventory">
        <caption class="visually-hidden">Operational infusion pumps and open medication orders by department</caption>
        <thead>
        <tr>
            <th scope="col">Department</th>
            <th scope="col">Operational infusion pumps <span class="muted">(MedAsset)</span></th>
            <th scope="col">Open medication orders needing a pump <span class="muted">(PharmaFlow)</span></th>
            <th scope="col">Urgent orders <span class="muted">(PharmaFlow)</span></th>
            <th scope="col">Status</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($demand['rows'] as $row): ?>
            <tr data-department="<?= e($row['department_code']) ?>">
                <td data-label="Department"><?= e($row['department_name']) ?></td>
                <td data-label="Operational infusion pumps" data-operational-pumps="<?= e($row['operational_pumps']) ?>">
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
                    <?php if ($row['demand'] === DemandState::Reported): ?>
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
            PharmaFlow also sent department codes that MedAsset does not know: <?= e(implode(', ', $demand['unmatched_departments'])) ?>.
            They are not shown in the table.
        </p>
    <?php endif; ?>

    <p class="muted">
        "Not reported by PharmaFlow": PharmaFlow does not use this department yet, so the number is unknown.
        The number of open orders is not the number of pumps needed at the same time.
        MedAsset does not reserve pumps or set priorities.
    </p>
</section>
