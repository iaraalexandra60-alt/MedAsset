<?php
/**
 * Sign-in form.
 *
 * @var string $csrfToken
 * @var string $username Previously entered username (never the password).
 * @var string|null $error
 */

use function MedAsset\Web\e;
use function MedAsset\Web\page_url;
?>
<section class="panel panel--narrow" aria-labelledby="sign-in-title">
    <h1 id="sign-in-title">Sign in</h1>

    <?php if ($error !== null): ?>
        <p class="message message--error" role="alert"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="<?= e(page_url('login')) ?>" class="form">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

        <label for="username">Username</label>
        <input id="username" name="username" type="text" autocomplete="username" required maxlength="50"
               value="<?= e($username) ?>">

        <label for="password">Password</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>

        <button type="submit" class="button">Sign in</button>
    </form>
</section>
