<?= $this->extend('layouts/auth') ?>

<?= $this->section('content') ?>

<div class="auth-container">
    <div class="auth-card">
        <div class="card-body">

            <div class="text-center mb-4">
                <h3 class="fw-semibold text-primary">MediAssist</h3>
                <p class="text-muted mb-0">Healthcare Consultation Platform</p>
            </div>

            <div id="loginAlert"></div>

            <form id="loginForm" novalidate>

                <div class="mb-3">
                    <label for="email" class="form-label">Email Address</label>

                    <input
                        type="email"
                        class="form-control"
                        id="email"
                        name="email"
                        placeholder="Enter your email"
                        autocomplete="username"
                        required
                    >
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>

                    <input
                        type="password"
                        class="form-control"
                        id="password"
                        name="password"
                        placeholder="Enter your password"
                        autocomplete="current-password"
                        required
                    >
                </div>

                <button
                    type="submit"
                    id="loginButton"
                    class="btn btn-primary w-100"
                >
                    Sign In
                </button>

            </form>

            <div class="text-center mt-3">
                <a href="<?= base_url('forgot-password') ?>">
                    Forgot Password?
                </a>
            </div>

            <div class="text-center mt-3">
                <span class="text-muted small">
                    MediAssist Healthcare Consultation Platform
                </span>
            </div>

            <div class="text-center mt-4">
                <span class="text-muted small">New to MediAssist?</span>
                <a href="<?= base_url('register') ?>" class="small">
                    Create Patient Account
                </a>
            </div>

        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/auth/login.js') ?>"></script>
<?= $this->endSection() ?>