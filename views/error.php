<?php
/**
 * Error page. Shows only a safe, generic message.
 *
 * @var string $title
 * @var string $message
 */

use function MedAsset\Web\e;
use function MedAsset\Web\page_url;
?>
<section class="panel panel--narrow" aria-labelledby="error-title">
    <h1 id="error-title"><?= e($title) ?></h1>
    <p><?= e($message) ?></p>
    <p><a href="<?= e(page_url('inventory')) ?>">Go to the equipment inventory</a></p>
</section>
