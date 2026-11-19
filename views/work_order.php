<?php
/**
 * Work order details and the actions offered to the current user
 * (SPEC.md section 7.4). Every action is a POST form with the CSRF token;
 * the server checks role, ownership and state again.
 *
 * @var array<string, mixed> $workOrder
 * @var list<string> $actions
 * @var list<array{id: int, full_name: string}> $technicians
 * @var string|null $flash
 * @var string|null $error
 * @var string $correctiveActions Text entered by the technician, kept on errors.
 * @var array $currentUser
 */

use MedAsset\Availability;

use function MedAsset\role_can;
use function MedAsset\Web\e;
use function MedAsset\Web\local_datetime;
use function MedAsset\Web\page_url;

use const MedAsset\PERMISSION_VIEW_EQUIPMENT_DETAILS;
use const MedAsset\WORK_ORDER_ACTION_APPROVE;
use const MedAsset\WORK_ORDER_ACTION_ASSIGN;
use const MedAsset\WORK_ORDER_ACTION_COMPLETE;
use const MedAsset\WORK_ORDER_ACTION_START;

$id = $workOrder['id'];
$isAvailable = $workOrder['equipment_availability'] === Availability::Available;
$actionUrl = fn (string $route): string => page_url($route) . '&id=' . $id;
?>
<p><a href="<?= e(page_url('work-orders')) ?>">&larr; Back to the work orders</a></p>

<?php if ($flash !== null): ?>
    <p class="message message--success" role="status"><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($error !== null): ?>
    <p class="message message--error" role="alert"><?= e($error) ?></p>
<?php endif; ?>

<section class="panel" aria-labelledby="work-order-title">
    <h1 id="work-order-title">Work order #<?= e($id) ?></h1>
    <dl class="details">
        <dt>State</dt>
        <dd><span class="state"><?= e($workOrder['state_label']) ?></span></dd>
        <dt>Approval</dt>
        <dd>
            <?php if ($workOrder['approval_label'] === null): ?>
                Not applicable until the work order is completed
            <?php else: ?>
                <span class="approval approval--<?= $workOrder['approved_at'] === null ? 'pending' : 'approved' ?>"><?= e($workOrder['approval_label']) ?></span>
                <?php if ($workOrder['approved_at'] !== null): ?>
                    by <?= e($workOrder['approved_by']) ?>, <?= e(local_datetime($workOrder['approved_at'])) ?>
                <?php endif; ?>
            <?php endif; ?>
        </dd>
    </dl>
</section>

<section class="panel panel--spaced" aria-labelledby="equipment-heading">
    <h2 id="equipment-heading">Equipment</h2>
    <dl class="details">
        <dt>Equipment</dt>
        <dd>
            <?php if (role_can($currentUser['role'], PERMISSION_VIEW_EQUIPMENT_DETAILS)): ?>
                <a href="<?= e(page_url('equipment') . '&id=' . $workOrder['equipment_id']) ?>"><?= e($workOrder['equipment_code']) ?> — <?= e($workOrder['equipment_name']) ?></a>
            <?php else: ?>
                <?= e($workOrder['equipment_code']) ?> — <?= e($workOrder['equipment_name']) ?>
            <?php endif; ?>
        </dd>
        <dt>Department and location</dt>
        <dd><?= e($workOrder['department']) ?>, <?= e($workOrder['location']) ?></dd>
        <dt>Availability</dt>
        <dd><span class="status status--<?= $isAvailable ? 'available' : 'unavailable' ?>"><?= e($workOrder['equipment_availability']->value) ?></span></dd>
    </dl>
</section>

<section class="panel panel--spaced" aria-labelledby="report-heading">
    <h2 id="report-heading">Fault report #<?= e($workOrder['fault_report_id']) ?></h2>
    <dl class="details">
        <dt>Submitted</dt>
        <dd><?= e(local_datetime($workOrder['submitted_at'])) ?> by <?= e($workOrder['reported_by']) ?></dd>
        <dt>Fault description</dt>
        <dd class="user-text"><?= e($workOrder['description']) ?></dd>
    </dl>
</section>

<section class="panel panel--spaced" aria-labelledby="intervention-heading">
    <h2 id="intervention-heading">Intervention</h2>
    <dl class="details">
        <dt>Assigned technician</dt>
        <dd>
            <?php if ($workOrder['assigned_at'] === null): ?>
                Not assigned
            <?php else: ?>
                <?= e($workOrder['technician']) ?> (assigned by <?= e($workOrder['assigned_by']) ?>, <?= e(local_datetime($workOrder['assigned_at'])) ?>)
            <?php endif; ?>
        </dd>
        <dt>Intervention started</dt>
        <dd><?= $workOrder['started_at'] === null ? 'Not started' : e(local_datetime($workOrder['started_at'])) ?></dd>
        <dt>Corrective actions</dt>
        <dd class="user-text"><?= $workOrder['corrective_actions'] === null ? 'Not recorded' : e($workOrder['corrective_actions']) ?></dd>
        <dt>Completed</dt>
        <dd><?= $workOrder['completed_at'] === null ? 'Not completed' : e(local_datetime($workOrder['completed_at'])) . ' by ' . e($workOrder['technician']) ?></dd>
    </dl>
    <?php if ($workOrder['state'] === 'completed' && $workOrder['approved_at'] === null): ?>
        <p class="message message--warning">The equipment is unavailable and awaiting return-to-service approval.</p>
    <?php endif; ?>
</section>

<?php if ($actions !== []): ?>
    <section class="panel panel--spaced panel--form" aria-labelledby="actions-heading">
        <h2 id="actions-heading">Actions</h2>

        <?php if (in_array(WORK_ORDER_ACTION_ASSIGN, $actions, true)): ?>
            <?php if ($technicians === []): ?>
                <p class="message">There are no maintenance technicians to assign.</p>
            <?php else: ?>
                <form method="post" action="<?= e($actionUrl('work-order-assign')) ?>" class="form">
                    <input type="hidden" name="csrf_token" value="<?= e($currentUser['csrf_token']) ?>">
                    <label for="technician_id">Maintenance technician</label>
                    <select id="technician_id" name="technician_id" required>
                        <option value="">Select a technician</option>
                        <?php foreach ($technicians as $technician): ?>
                            <option value="<?= e($technician['id']) ?>"><?= e($technician['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="button">Assign technician</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (in_array(WORK_ORDER_ACTION_START, $actions, true)): ?>
            <form method="post" action="<?= e($actionUrl('work-order-start')) ?>" class="form">
                <input type="hidden" name="csrf_token" value="<?= e($currentUser['csrf_token']) ?>">
                <button type="submit" class="button">Start intervention</button>
            </form>
        <?php endif; ?>

        <?php if (in_array(WORK_ORDER_ACTION_COMPLETE, $actions, true)): ?>
            <form method="post" action="<?= e($actionUrl('work-order-complete')) ?>" class="form">
                <input type="hidden" name="csrf_token" value="<?= e($currentUser['csrf_token']) ?>">
                <label for="corrective_actions">Corrective actions (required; include any additional problems found)</label>
                <textarea id="corrective_actions" name="corrective_actions" rows="6" required><?= e($correctiveActions) ?></textarea>
                <button type="submit" class="button">Complete work order</button>
            </form>
        <?php endif; ?>

        <?php if (in_array(WORK_ORDER_ACTION_APPROVE, $actions, true)): ?>
            <form method="post" action="<?= e($actionUrl('work-order-approve')) ?>" class="form">
                <input type="hidden" name="csrf_token" value="<?= e($currentUser['csrf_token']) ?>">
                <p>Review the corrective actions above before approving.</p>
                <button type="submit" class="button">Approve return to service</button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>
