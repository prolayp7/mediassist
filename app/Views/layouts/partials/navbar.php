<nav class="navbar navbar-expand-lg navbar-light bg-white border-bottom">
    <div class="container-fluid">

        <a class="navbar-brand fw-semibold text-primary"
           href="<?= base_url('/') ?>">
            MediAssist
        </a>

        <div class="d-flex align-items-center gap-3">

            <span id="navbarUser" class="text-muted small d-none"></span>

            <a href="<?= base_url('login') ?>"
               id="loginNavLink"
               class="btn btn-outline-primary btn-sm">
                Sign In
            </a>

            <button type="button"
                    id="logoutButton"
                    class="btn btn-outline-danger btn-sm d-none">
                Logout
            </button>

        </div>

    </div>
</nav>