<?= $this->extend('layouts/auth') ?>

<?= $this->section('content') ?>

<div class="auth-container auth-register-container">
    <div class="auth-card">
        <div class="card-body">

            <div class="text-center mb-4">
                <h1 class="auth-title">Patient Registration</h1>
                <p class="auth-subtitle">
                    Create your MediAssist patient account.
                </p>
            </div>

            <div id="registerAlert" class="alert d-none" role="alert"></div>

            <form id="registerForm" enctype="multipart/form-data" novalidate>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label for="firstName" class="form-label">First Name</label>
                        <input type="text" class="form-control"
                               id="firstName" name="first_name" required>
                        <div class="invalid-feedback">First name is required.</div>
                    </div>

                    <div class="col-md-6 mb-3">
                        <label for="lastName" class="form-label">Last Name</label>
                        <input type="text" class="form-control"
                               id="lastName" name="last_name" required>
                        <div class="invalid-feedback">Last name is required.</div>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="email" class="form-label">Email Address</label>
                    <input type="email" class="form-control"
                           id="email" name="email" required>
                    <div class="invalid-feedback">Enter a valid email address.</div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label for="dob" class="form-label">Date of Birth</label>
                        <input type="date" class="form-control"
                               id="dob" name="date_of_birth" required>
                        <div class="invalid-feedback">
                            You must be at least 18 years old.
                        </div>
                    </div>

                    <div class="col-md-6 mb-3">
                        <label for="gender" class="form-label">Gender</label>
                        <select class="form-select" id="gender" name="gender" required>
                            <option value="">Select Gender</option>
                            <option value="male">Male</option>
                            <option value="female">Female</option>
                            <option value="other">Other</option>
                        </select>
                        <div class="invalid-feedback">Please select your gender.</div>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="profilePicture" class="form-label">
                        Profile Picture
                    </label>
                    <input type="file" class="form-control"
                           id="profilePicture" name="profile_picture"
                           accept="image/jpeg,image/png,image/webp">
                    <div class="form-text">
                        Accepted formats: JPG, PNG and WEBP.
                    </div>
                </div>

                <div class="mb-3">
                    <label for="address" class="form-label">Address</label>
                    <textarea class="form-control" id="address"
                              name="address" rows="3" required></textarea>
                    <div class="invalid-feedback">Address is required.</div>
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <input type="password" class="form-control"
                           id="password" name="password"
                           autocomplete="new-password" required>
                    <div class="invalid-feedback">
                        Please enter a valid password.
                    </div>
                </div>

                <div class="mb-3">
                    <label for="confirmPassword" class="form-label">
                        Confirm Password
                    </label>
                    <input type="password" class="form-control"
                           id="confirmPassword" name="confirm_password"
                           autocomplete="new-password" required>
                    <div class="invalid-feedback">
                        Passwords must match.
                    </div>
                </div>

                <button type="submit" id="registerButton"
                        class="btn btn-primary w-100">
                    Create Account
                </button>

            </form>

            <div class="text-center mt-4">
                <span class="text-muted small">Already have an account?</span>
                <a href="<?= base_url('login') ?>" class="small">
                    Sign In
                </a>
            </div>

        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/auth/register.js') ?>"></script>
<?= $this->endSection() ?>