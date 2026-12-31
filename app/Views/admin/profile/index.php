<?= $this->extend('layouts/app') ?>

<?= $this->section('styles') ?>
<style>
    .admin-profile-page {
        max-width: 960px;
        margin: 0 auto;
    }

    .admin-profile-header {
        margin-bottom: 28px;
    }

    .admin-profile-eyebrow {
        margin-bottom: 8px;
        color: #1f6c9f;
        font-size: 0.72rem;
        font-weight: 650;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }

    .admin-profile-title {
        margin-bottom: 8px;
        color: #2f3437;
        font-size: clamp(2rem, 4vw, 2.75rem);
        font-weight: 500;
    }

    .admin-profile-description {
        max-width: 620px;
        margin: 0;
        color: #787774;
        line-height: 1.6;
    }

    .admin-profile-panel {
        padding: 24px;
        border: 1px solid #eaeaea;
        border-radius: 8px;
        background: #fff;
    }

    .admin-profile-panel h2 {
        margin-bottom: 6px;
        color: #2f3437;
        font-size: 1.1rem;
        font-weight: 600;
    }

    .admin-profile-panel p {
        color: #787774;
        line-height: 1.6;
    }

    .admin-profile-facts dt {
        margin-top: 16px;
        color: #787774;
        font-size: 0.75rem;
        font-weight: 600;
        letter-spacing: 0.05em;
        text-transform: uppercase;
    }

    .admin-profile-facts dt:first-child {
        margin-top: 0;
    }

    .admin-profile-facts dd {
        margin: 4px 0 0;
        color: #2f3437;
        overflow-wrap: anywhere;
    }

    .admin-profile-page .form-label {
        color: #414749;
        font-size: 0.88rem;
        font-weight: 550;
    }

    .admin-profile-page .form-control {
        min-height: 44px;
        border-color: #dedfdd;
        border-radius: 5px;
    }

    .admin-profile-page .form-control:focus {
        border-color: #8abdd8;
        box-shadow: 0 0 0 0.2rem rgba(31, 108, 159, 0.12);
    }

    .admin-profile-note {
        margin: 6px 0 0;
        font-size: 0.82rem;
    }

    @media (max-width: 575px) {
        .admin-profile-panel {
            padding: 20px;
        }
    }
</style>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="admin-profile-page">
    <header class="admin-profile-header">
        <p class="admin-profile-eyebrow">Administrator account</p>
        <h1 class="admin-profile-title">My profile</h1>
        <p class="admin-profile-description">
            Review your account details and manage your sign-in password.
        </p>
    </header>

    <div class="row g-4">
        <div class="col-lg-5">
            <section class="admin-profile-panel"
                     aria-labelledby="adminAccountDetailsHeading">
                <h2 id="adminAccountDetailsHeading">Account details</h2>
                <p class="mb-4">
                    Account information is managed by your system administrator.
                </p>

                <dl class="admin-profile-facts mb-0">
                    <dt>Name</dt>
                    <dd><?= esc($account['name']) ?></dd>
                    <dt>Email address</dt>
                    <dd><?= esc($account['email'] ?: 'Not available') ?></dd>
                    <dt>Phone</dt>
                    <dd><?= esc($account['phone'] ?: 'Not provided') ?></dd>
                    <dt>Role</dt>
                    <dd><?= esc($account['role']) ?></dd>
                    <dt>Account created</dt>
                    <dd>
                        <?php if (! empty($account['created_at'])): ?>
                            <?= esc(date('F j, Y', strtotime($account['created_at']))) ?>
                        <?php else: ?>
                            Not available
                        <?php endif; ?>
                    </dd>
                </dl>
            </section>
        </div>

        <div class="col-lg-7">
            <section class="admin-profile-panel"
                     aria-labelledby="adminChangePasswordHeading">
                <h2 id="adminChangePasswordHeading">Change password</h2>
                <p class="mb-4">
                    For security, confirm your current password before choosing
                    a new one. You will need to sign in again afterward.
                </p>

                <div id="adminPasswordFeedback"
                     class="alert d-none"
                     role="status"
                     aria-live="polite"></div>

                <form id="adminPasswordForm">
                    <div class="mb-3">
                        <label for="adminCurrentPassword"
                               class="form-label">Current password</label>
                        <input type="password"
                               class="form-control"
                               id="adminCurrentPassword"
                               name="current_password"
                               autocomplete="current-password"
                               required>
                    </div>

                    <div class="mb-3">
                        <label for="adminNewPassword"
                               class="form-label">New password</label>
                        <input type="password"
                               class="form-control"
                               id="adminNewPassword"
                               name="new_password"
                               autocomplete="new-password"
                               minlength="12"
                               required>
                        <p class="admin-profile-note">
                            Use at least 12 characters.
                        </p>
                    </div>

                    <div class="mb-4">
                        <label for="adminConfirmNewPassword"
                               class="form-label">Confirm new password</label>
                        <input type="password"
                               class="form-control"
                               id="adminConfirmNewPassword"
                               name="new_password_confirmation"
                               autocomplete="new-password"
                               minlength="12"
                               required>
                    </div>

                    <button type="submit"
                            id="adminChangePasswordButton"
                            class="btn btn-primary">
                        Update password
                    </button>
                </form>
            </section>
        </div>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/admin/profile.js') ?>"></script>
<?= $this->endSection() ?>
