<?php
/**
 * Page layout. Provisional design: the Assignment 1 mockups are not yet
 * in the project, so the visual comparison is pending.
 *
 * @var string $title
 * @var string $content Rendered view.
 * @var array|null $currentUser Signed-in user, or null.
 */

use function MedAsset\Web\e;
use function MedAsset\Web\page_url;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> · MedAsset</title>
    <link rel="stylesheet" href="assets/app.css">
</head>
<body>
<header class="site-header">
    <div class="site-header__inner">
        <span class="brand">MedAsset</span>
        <?php if ($currentUser !== null): ?>
            <nav class="main-nav" aria-label="Main navigation">
                <a href="<?= e(page_url('inventory')) ?>">Equipment Inventory</a>
            </nav>
            <div class="user-box">
                <span class="user-box__name"><?= e($currentUser['full_name']) ?></span>
                <span class="user-box__role"><?= e($currentUser['role_label']) ?></span>
                <form method="post" action="<?= e(page_url('logout')) ?>" class="user-box__logout">
                    <input type="hidden" name="csrf_token" value="<?= e($currentUser['csrf_token']) ?>">
                    <button type="submit" class="button button--secondary">Sign out</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</header>
<main class="content" id="main">
    <?= $content ?>
</main>
</body>
</html>
