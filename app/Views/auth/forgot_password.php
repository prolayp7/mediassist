<?= $this->extend('layouts/auth') ?>

<?= $this->section('content') ?>

<div class="auth-container">
    <div class="auth-card">
        <div class="card-body">

            <h4 class="auth-title mb-2">Forgot Password?</h4>

            <p class="auth-subtitle mb-4">
                Enter your registered email address. If an account exists,
                you will receive instructions to reset your password.
            </p>

            <div id="forgotPasswordAlert"></div>

            <form id="forgotPasswordForm" novalidate>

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
                        autocomplete="email"
                        required
                    >

                    <div class="invalid-feedback">
                        Please enter a valid email address.
                    </div>
                </div>

                <button
                    type="submit"
                    id="forgotPasswordButton"
                    class="btn btn-primary w-100"
                >
                    Send Reset Instructions
                </button>

            </form>

            <div class="text-center mt-4">
                <a href="<?= base_url('login') ?>"
                   class="text-decoration-none">
                    Back to Sign In
                </a>
            </div>

        </div>
    </div>
</div>

<?= $this->endSection() ?>