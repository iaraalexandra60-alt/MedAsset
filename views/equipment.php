<?php
/**
 * Equipment details and maintenance history (SPEC.md sections 7.2 and 8.2).
 *
 * @var array{equipment: array, availability: \MedAsset\Availability, history: list<array>} $details
 * @var bool $canReport True for Healthcare Professionals.
 */

use MedAsset\Availability;

use function MedAsset\can_view_work_order;
use function MedAsset\Web\e;
use function MedAsset\Web\local_datetime;
use function MedAsset\Web\page_url;

$equipment = $details['equipment'];
$isAvailable = $details['availability'] === Availability::Available;
?>
<p><a href="<?= e(page_url('inventory')) ?>">&larr; Equipment Inventory</a></p>

<section class="panel" aria-labelledby="equipment-title">
    <h1 id="equipment-title"><?= e($equipment['name']) ?></h1>

    <dl class="details">
        <dt>Code</dt>
        <dd><?= e($equipment['code']) ?></dd>
        <dt>Department</dt>
        <dd><?= e($equipment['department']) ?></dd>
        <dt>Location</dt>
        <dd><?= e($equipment['location']) ?></dd>
        <dt>Availability</dt>
        <dd>
            <span class="status status--<?= $isAvailable ? 'available' : 'unavailable' ?>">
                <?= e($details['availability']->value) ?>
            </span>
        </dd>
    </dl>

    <?php if (!$isAvailable): ?>
        <p class="message message--warning" role="status">Equipment already reported — maintenance pending</p>
    <?php elseif ($canReport): ?>
        <p><a class="button" href="<?= e(page_url('report') . '&id=' . $equipment['id']) ?>">Report fault</a></p>
    <?php endif; ?>
</section>

<section class="history" aria-labelledby="history-title">
    <h2 id="history-title">Maintenance history</h2>

    <?php if ($details['history'] === []): ?>
        <p class="message">No fault reports have been recorded for this equipment.</p>
    <?php else: ?>
        <ol class="history__list">
            <?php foreach ($details['history'] as $entry): ?>
                <li class="history__entry">
                    <h3>Fault report #<?= e($entry['fault_report_id']) ?></h3>
                    <dl class="details">
                        <dt>Submitted</dt>
                        <dd><?= e(local_datetime($entry['submitted_at'])) ?> by <?= e($entry['reported_by']) ?></dd>
                        <dt>Fault description</dt>
                        <dd class="user-text"><?= e($entry['description']) ?></dd>
                    </dl>

                    <?php if ($entry['work_order_id'] !== null): ?>
                        <h4>
                            <?php if (can_view_work_order($currentUser, $entry)): ?>
                                <a href="<?= e(page_url('work-order') . '&id=' . $entry['work_order_id']) ?>">Work order #<?= e($entry['work_order_id']) ?></a>
                            <?php else: ?>
                                Work order #<?= e($entry['work_order_id']) ?>
                            <?php endif; ?>
                        </h4>
                        <dl class="details">
                            <dt>State</dt>
                            <dd>
                                <span class="state"><?= e($entry['state_label']) ?></span>
                                <?php if ($entry['approval_label'] !== null): ?>
                                    <span class="approval approval--<?= $entry['approved_at'] === null ? 'pending' : 'approved' ?>">
                                        <?= e($entry['approval_label']) ?>
                                    </span>
                                <?php endif; ?>
                            </dd>
                            <?php if ($entry['assigned_at'] !== null): ?>
                                <dt>Assigned technician</dt>
                                <dd><?= e($entry['technician']) ?> (assigned by <?= e($entry['assigned_by']) ?>, <?= e(local_datetime($entry['assigned_at'])) ?>)</dd>
                            <?php endif; ?>
                            <?php if ($entry['started_at'] !== null): ?>
                                <dt>Intervention started</dt>
                                <dd><?= e(local_datetime($entry['started_at'])) ?></dd>
                            <?php endif; ?>
                            <?php if ($entry['completed_at'] !== null): ?>
                                <dt>Corrective actions</dt>
                                <dd class="user-text"><?= e($entry['corrective_actions']) ?></dd>
                                <dt>Completed</dt>
                                <dd><?= e(local_datetime($entry['completed_at'])) ?> by <?= e($entry['technician']) ?></dd>
                            <?php endif; ?>
                            <?php if ($entry['approved_at'] !== null): ?>
                                <dt>Return to service approved</dt>
                                <dd><?= e(local_datetime($entry['approved_at'])) ?> by <?= e($entry['approved_by']) ?></dd>
                            <?php endif; ?>
                        </dl>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</section>
