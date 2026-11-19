<?php
/**
 * Manager dashboard (SPEC.md section 7.5). Values are prepared by
 * manager_dashboard(); this view only displays them.
 *
 * @var array{counts: array<string, int>, indicators: array<string, string>, recent_reports: list<array<string, mixed>>} $dashboard
 */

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
