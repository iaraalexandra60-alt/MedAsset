<?php
/**
 * "Submitted ... by ..." of a fault report, shared by the work order
 * details and the equipment history. A report received through the API
 * (D028) shows the user of the external application, its department and
 * a "Via <application>" label; an internal report is shown as before.
 *
 * @var array{submitted_at: string, reported_by: string, external_reporter: ?string, external_department: ?string} $report
 */

use function MedAsset\Web\e;
use function MedAsset\Web\local_datetime;
?>
<?php if (($report['external_reporter'] ?? null) !== null): ?>
    <?= e(local_datetime($report['submitted_at'])) ?> by <strong><?= e($report['external_reporter']) ?></strong>
    <span class="muted">(<?= e($report['reported_by']) ?> user, <?= e($report['external_department']) ?>)</span>
    <span class="status status--external" data-external-report>Via <?= e($report['reported_by']) ?></span>
<?php else: ?>
    <?= e(local_datetime($report['submitted_at'])) ?> by <?= e($report['reported_by']) ?>
<?php endif; ?>
