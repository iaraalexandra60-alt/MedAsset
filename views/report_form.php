<?php
/**
 * Fault reporting form (SPEC.md section 7.3).
 *
 * @var array{equipment: array, availability: \MedAsset\Availability} $details
 * @var bool $isAvailable
 * @var string $description Text entered by the user, preserved on errors.
 * @var string|null $error
 * @var array $currentUser
 */

use function MedAsset\Web\e;
use function MedAsset\Web\page_url;

$equipment = $details['equipment'];
$detailsUrl = page_url('equipment') . '&id=' . $equipment['id'];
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

    <?php if ($error !== null): ?>
        <p class="message message--error" role="alert"><?= e($error) ?></p>
    <?php endif; ?>

    <?php if ($isAvailable): ?>
        <form method="post" action="<?= e(page_url('report') . '&id=' . $equipment['id']) ?>" class="form">
            <input type="hidden" name="csrf_token" value="<?= e($currentUser['csrf_token']) ?>">

            <label for="description">Fault description (required)</label>
            <textarea id="description" name="description" rows="6" required
                      <?= $error !== null ? 'aria-describedby="description-error"' : '' ?>><?= e($description) ?></textarea>
            <?php if ($error !== null): ?>
                <span id="description-error" class="visually-hidden"><?= e($error) ?></span>
            <?php endif; ?>

            <button type="submit" class="button">Submit report</button>
        </form>
    <?php else: ?>
        <p class="message message--warning" role="status">
            Equipment already reported — maintenance pending. A new fault report can be submitted after the
            current work order is approved for return to service.
        </p>
        <?php if ($description !== ''): ?>
            <p>Your description was not saved:</p>
            <p class="user-text message"><?= e($description) ?></p>
        <?php endif; ?>
        <p><a href="<?= e($detailsUrl) ?>">View the equipment details and maintenance history</a></p>
    <?php endif; ?>
</section>
