<?php
/**
 * Fault report confirmation (SPEC.md sections 5.2 and 7.3).
 *
 * @var array $confirmation
 */

use function MedAsset\Web\e;
use function MedAsset\Web\local_datetime;
use function MedAsset\Web\page_url;
?>
<section class="panel panel--form" aria-labelledby="confirmation-title">
    <h1 id="confirmation-title">Fault report submitted</h1>

    <p class="message message--success" role="status">
        The fault report was saved and a work order was created. The equipment is now unavailable.
    </p>

    <dl class="details">
        <dt>Fault report ID</dt>
        <dd><?= e($confirmation['fault_report_id']) ?></dd>
        <dt>Work order ID</dt>
        <dd><?= e($confirmation['work_order_id']) ?></dd>
        <dt>Equipment</dt>
        <dd><?= e($confirmation['code']) ?> — <?= e($confirmation['name']) ?></dd>
        <dt>Department and location</dt>
        <dd><?= e($confirmation['department']) ?>, <?= e($confirmation['location']) ?></dd>
        <dt>Submitted</dt>
        <dd><?= e(local_datetime($confirmation['submitted_at'])) ?> (Lisbon time)</dd>
    </dl>

    <p><a href="<?= e(page_url('equipment') . '&id=' . $confirmation['equipment_id']) ?>">Return to the equipment details</a></p>
</section>
