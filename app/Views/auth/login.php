<?= $this->extend('layouts/auth') ?>

<?= $this->section('content') ?>

<div class="auth-container">

    <div class="text-center mb-4">
        <h3 class="fw-semibold text-primary">MediAssist</h3>
        <p class="text-muted mb-0">Healthcare Consultation Platform</p>
    </div>

    <div class="card auth-card shadow-sm">

        <div class="card-body">

            <h4 class="auth-title mb-1">Sign In</h4>

            <p class="auth-subtitle mb-4">
                Enter your credentials to access your account.
            </p>

            <div id="loginAlert"></div>

            <form id="loginForm" novalidate>

                <div class="mb-3">

                    <label for="email" class="form-label">
                        Email Address
                    </label>

                    <input
                        type="email"
                        class="form-control"
                        id="email"
                        name="email"
                        placeholder="Enter your email"
                        required
                        autocomplete="username"
                    >

                    <div class="invalid-feedback"></div>

                </div>

                <div class="mb-3">

                    <label for="password" class="form-label">
                        Password
                    </label>

                    <input
                        type="password"
                        class="form-control"
                        id="password"
                        name="password"
                        placeholder="Enter your password"
                        required
                        autocomplete="current-password"
                    >

                    <div class="invalid-feedback"></div>

                </div>

                <div class="d-flex justify-content-between mb-3">

                    <div class="form-check">
                        <input
                            class="form-check-input"
                            type="checkbox"
                            id="rememberMe"
                        >

                        <label class="form-check-label" for="rememberMe">
                            Remember me
                        </label>
                    </div>

                    <a href="<?= base_url('forgot-password') ?>"
                       class="text-decoration-none">
                        Forgot password?
                    </a>

                </div>

                <button
                    type="submit"
                    class="btn btn-primary w-100"
                    id="loginButton"
                >
                    Sign In
                </button>

            </form>

        </div>

    </div>

    <div class="text-center mt-3">

        <span class="text-muted">Don't have an account?</span>

        <a href="<?= base_url('register') ?>"
           class="text-decoration-none">
            Register
        </a>

    </div>

</div>

<?= $this->endSection() ?>