<?php
/**
 * Page layout. Provisional design: the Assignment 1 mockups are not yet
 * in the project, so the visual comparison is pending.
 *
 * @var string $title
 * @var string $content Rendered view.
 * @var array|null $currentUser Signed-in user, or null.
 */

use function MedAsset\role_can;
use function MedAsset\Web\e;
use function MedAsset\Web\page_url;

use const MedAsset\PERMISSION_VIEW_DASHBOARD;
use const MedAsset\PERMISSION_VIEW_INVENTORY;
use const MedAsset\PERMISSION_VIEW_WORK_ORDERS;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;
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
                <?php if (role_can($currentUser['role'], PERMISSION_VIEW_DASHBOARD)): ?>
                    <a href="<?= e(page_url('dashboard')) ?>">Dashboard</a>
                <?php endif; ?>
                <?php if (role_can($currentUser['role'], PERMISSION_VIEW_INVENTORY)): ?>
                    <a href="<?= e(page_url('inventory')) ?>">Equipment Inventory</a>
                <?php endif; ?>
                <?php if (role_can($currentUser['role'], PERMISSION_VIEW_WORK_ORDERS)): ?>
                    <a href="<?= e(page_url('work-orders')) ?>"><?= $currentUser['role'] === ROLE_MAINTENANCE_TECHNICIAN ? 'My Work Orders' : 'Work Orders' ?></a>
                <?php endif; ?>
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
