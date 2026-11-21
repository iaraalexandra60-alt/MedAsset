<?php
/**
 * Fault reporting form (SPEC.md section 7.3).
 *
 * Three situations:
 * - Available equipment: the form can be submitted.
 * - Submission blocked because the equipment became unavailable (for
 *   example, the form was opened before another report): the form stays
 *   visible with the entered text and one explanation; the submit button
 *   is disabled (SPEC.md section 5.7). The server still rejects any
 *   submission while a work order is pending.
 * - Unavailable equipment opened directly: only the explanation.
 *
 * @var array{equipment: array, availability: \MedAsset\Availability} $details
 * @var bool $isAvailable
 * @var bool $submissionBlocked True when a submission was rejected because the equipment is unavailable.
 * @var string $description Text entered by the user, preserved on errors.
 * @var string|null $error
 * @var array $currentUser
 */

use function MedAsset\Web\e;
use function MedAsset\Web\page_url;

$equipment = $details['equipment'];
$detailsUrl = page_url('equipment') . '&id=' . $equipment['id'];
$showForm = $isAvailable || $submissionBlocked;
$pendingMessage = 'Equipment already reported — maintenance pending. A new fault report can be submitted after the '
    . 'current work order is approved for return to service.';
?>
<p><a href="<?= e($detailsUrl) ?>">&larr; Back to equipment details</a></p>

<section class="panel panel--form" aria-labelledby="report-title">
    <h1 id="report-title">Report fault</h1>

    <dl class="details">
        <dt>Code</dt>
        <dd><?= e($equipment['code']) ?></dd>
        <dt>Name</dt>
        <dd><?= e($equipment['name']) ?></dd>
        <dt>Department</dt>
        <dd><?= e($equipment['department']) ?></dd>
        <dt>Location</dt>
        <dd><?= e($equipment['location']) ?></dd>
    </dl>

    <?php if ($submissionBlocked): ?>
        <p id="form-message" class="message message--warning" role="alert"><?= e($pendingMessage) ?> Your description was not saved.</p>
    <?php elseif ($error !== null): ?>
        <p id="form-message" class="message message--error" role="alert"><?= e($error) ?></p>
    <?php elseif (!$isAvailable): ?>
        <p class="message message--warning" role="status"><?= e($pendingMessage) ?></p>
    <?php endif; ?>

    <?php if ($showForm): ?>
        <form method="post" action="<?= e(page_url('report') . '&id=' . $equipment['id']) ?>" class="form">
            <input type="hidden" name="csrf_token" value="<?= e($currentUser['csrf_token']) ?>">

            <label for="description">Fault description (required)</label>
            <textarea id="description" name="description" rows="6" required
                      <?= ($error !== null || $submissionBlocked) ? 'aria-describedby="form-message"' : '' ?>><?= e($description) ?></textarea>

            <?php if ($submissionBlocked): ?>
                <button type="submit" class="button" disabled aria-describedby="form-message">Submit report</button>
            <?php else: ?>
                <button type="submit" class="button">Submit report</button>
            <?php endif; ?>
        </form>
    <?php endif; ?>

    <?php if (!$isAvailable): ?>
        <p><a href="<?= e($detailsUrl) ?>">View the equipment details and maintenance history</a></p>
    <?php endif; ?>
</section>
