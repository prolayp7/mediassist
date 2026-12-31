<?php
$authenticatedUser = service('request')->getServer('AUTHENTICATED_USER');
$isAuthenticated = is_array($authenticatedUser);
$userName = $authenticatedUser['first_name']
    ?? $authenticatedUser['name']
    ?? 'Account';

if (! is_string($userName) || trim($userName) === '') {
    $userName = 'Account';
}
?>
<nav class="navbar navbar-expand-lg navbar-light bg-white border-bottom">
    <div class="container-fluid">

        <a class="navbar-brand fw-semibold text-primary"
           href="<?= base_url('/') ?>">
            MediAssist
        </a>

        <div class="d-flex align-items-center gap-3">

            <span id="navbarUser"
                  class="text-muted small<?= $isAuthenticated ? '' : ' d-none' ?>">
                <?php if ($isAuthenticated): ?>
                    Welcome, <?= esc($userName) ?>
                <?php endif ?>
            </span>

            <a href="<?= base_url('login') ?>"
               id="loginNavLink"
               class="btn btn-outline-primary btn-sm<?= $isAuthenticated ? ' d-none' : '' ?>">
                Sign In
            </a>

            <button type="button"
                    id="logoutButton"
                    class="btn btn-outline-danger btn-sm<?= $isAuthenticated ? '' : ' d-none' ?>">
                Logout
            </button>

        </div>

    </div>
</nav>