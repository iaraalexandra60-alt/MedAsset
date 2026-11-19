<?php
/**
 * Work order list (SPEC.md section 7.4): all work orders for managers,
 * the assigned ones for technicians.
 *
 * @var string $title
 * @var list<array<string, mixed>> $workOrders
 */

use function MedAsset\Web\e;
use function MedAsset\Web\page_url;
?>
<section aria-labelledby="work-orders-title">
    <h1 id="work-orders-title"><?= e($title) ?></h1>

    <?php if ($workOrders === []): ?>
        <p class="message">There are no work orders to show.</p>
    <?php else: ?>
        <table class="inventory">
            <caption class="visually-hidden">Work orders with equipment, state, technician and approval</caption>
            <thead>
            <tr>
                <th scope="col">Work order</th>
                <th scope="col">Equipment</th>
                <th scope="col">State</th>
                <th scope="col">Assigned technician</th>
                <th scope="col">Approval</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($workOrders as $workOrder): ?>
                <tr>
                    <td data-label="Work order">
                        <a href="<?= e(page_url('work-order') . '&id=' . $workOrder['id']) ?>">#<?= e($workOrder['id']) ?></a>
                    </td>
                    <td data-label="Equipment"><?= e($workOrder['equipment_code']) ?> — <?= e($workOrder['equipment_name']) ?></td>
                    <td data-label="State"><span class="state"><?= e($workOrder['state_label']) ?></span></td>
                    <td data-label="Assigned technician"><?= $workOrder['technician'] === null ? 'Not assigned' : e($workOrder['technician']) ?></td>
                    <td data-label="Approval">
                        <?php if ($workOrder['approval_label'] === null): ?>
                            —
                        <?php else: ?>
                            <span class="approval approval--<?= $workOrder['approved_at'] === null ? 'pending' : 'approved' ?>"><?= e($workOrder['approval_label']) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
