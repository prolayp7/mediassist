<?= $this->extend('layouts/app') ?>

<?= $this->section('styles') ?>
<style>
    .profile-page {
        max-width: 1120px;
        margin: 0 auto;
    }

    .profile-header {
        margin-bottom: 28px;
    }

    .profile-eyebrow {
        margin-bottom: 8px;
        color: #1f6c9f;
        font-size: 0.72rem;
        font-weight: 650;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }

    .profile-title {
        margin-bottom: 8px;
        color: #2f3437;
        font-size: clamp(2rem, 4vw, 2.75rem);
        font-weight: 500;
    }

    .profile-description {
        max-width: 620px;
        margin: 0;
        color: #787774;
        line-height: 1.6;
    }

    .profile-panel {
        height: 100%;
        padding: 24px;
        border: 1px solid #eaeaea;
        border-radius: 8px;
        background: #fff;
    }

    .profile-avatar {
        width: 64px;
        height: 64px;
        display: grid;
        place-items: center;
        border: 1px solid #dbe8ed;
        border-radius: 50%;
        background: #edf3ec;
        color: #346538;
        font-size: 1.25rem;
        font-weight: 650;
    }

    .profile-avatar-image {
        width: 64px;
        height: 64px;
        border: 1px solid #dbe8ed;
        border-radius: 50%;
        object-fit: cover;
    }

    .profile-name {
        margin: 18px 0 4px;
        color: #2f3437;
        font-size: 1.2rem;
        font-weight: 600;
    }

    .profile-email {
        margin-bottom: 20px;
        color: #787774;
        overflow-wrap: anywhere;
    }

    .profile-facts {
        margin: 0;
    }

    .profile-facts dt {
        margin-top: 16px;
        color: #787774;
        font-size: 0.75rem;
        font-weight: 600;
        letter-spacing: 0.05em;
        text-transform: uppercase;
    }

    .profile-facts dt:first-child {
        margin-top: 0;
    }

    .profile-facts dd {
        margin: 4px 0 0;
        color: #2f3437;
        overflow-wrap: anywhere;
    }

    .profile-form-heading {
        margin-bottom: 22px;
    }

    .profile-form-heading h2 {
        margin-bottom: 6px;
        color: #2f3437;
        font-size: 1.1rem;
        font-weight: 600;
    }

    .profile-form-heading p {
        margin: 0;
        color: #787774;
        line-height: 1.6;
    }

    .profile-page .form-label {
        color: #414749;
        font-size: 0.88rem;
        font-weight: 550;
    }

    .profile-page .form-control,
    .profile-page .form-select {
        min-height: 44px;
        border-color: #dedfdd;
        border-radius: 5px;
    }

    .profile-page .form-control:focus,
    .profile-page .form-select:focus {
        border-color: #8abdd8;
        box-shadow: 0 0 0 0.2rem rgba(31, 108, 159, 0.12);
    }

    .password-requirement {
        margin-top: 6px;
        color: #787774;
        font-size: 0.82rem;
    }

    @media (max-width: 575px) {
        .profile-panel {
            padding: 20px;
        }
    }
</style>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="profile-page">
    <header class="profile-header">
        <p class="profile-eyebrow">Patient account</p>
        <h1 class="profile-title">My profile</h1>
        <p class="profile-description">
            Review your account information and keep your care details up to date.
        </p>
    </header>

    <div id="profileFeedback"
         class="alert d-none"
         role="status"
         aria-live="polite"></div>

    <div class="row g-4">
        <div class="col-lg-4">
            <section class="profile-panel" aria-labelledby="profileSummaryHeading">
                <h2 id="profileSummaryHeading" class="visually-hidden">
                    Account summary
                </h2>

                <div id="profileAvatar" class="profile-avatar" aria-hidden="true">
                    --
                </div>
                <img id="profileAvatarImage"
                     class="profile-avatar-image"
                     alt="Patient profile picture"
                     hidden>
                <div class="mt-3">
                    <button type="button"
                            id="uploadProfilePictureButton"
                            class="btn btn-outline-secondary btn-sm"
                            disabled>
                        Upload photo
                    </button>
                    <input type="file"
                           id="profilePictureInput"
                           class="visually-hidden"
                           accept="image/jpeg,image/png,image/webp">
                    <p class="password-requirement mb-0">
                        JPG, PNG or WEBP, up to 2 MB.
                    </p>
                    <div id="profilePictureFeedback"
                         class="small mt-2"
                         role="status"
                         aria-live="polite"></div>
                </div>
                <p id="profileName" class="profile-name">Loading profile...</p>
                <p id="profileEmail" class="profile-email"></p>

                <dl class="profile-facts">
                    <dt>Phone</dt>
                    <dd id="profilePhone">—</dd>
                    <dt>Patient since</dt>
                    <dd id="profileCreatedAt">—</dd>
                </dl>
            </section>
        </div>

        <div class="col-lg-8">
            <section class="profile-panel" aria-labelledby="personalDetailsHeading">
                <div class="profile-form-heading">
                    <h2 id="personalDetailsHeading">Personal and emergency details</h2>
                    <p>
                        Your name, email, and phone are managed with your account.
                        You can update the details below.
                    </p>
                </div>

                <form id="patientProfileForm">
                    <fieldset id="profileFields" disabled>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="dateOfBirth" class="form-label">
                                    Date of birth
                                </label>
                                <input type="date"
                                       class="form-control"
                                       id="dateOfBirth"
                                       name="date_of_birth">
                            </div>

                            <div class="col-md-6">
                                <label for="gender" class="form-label">Gender</label>
                                <select class="form-select"
                                        id="gender"
                                        name="gender">
                                    <option value="">Not specified</option>
                                    <option value="female">Female</option>
                                    <option value="male">Male</option>
                                    <option value="other">Other</option>
                                    <option value="prefer_not_to_say">
                                        Prefer not to say
                                    </option>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label for="emergencyContactName" class="form-label">
                                    Emergency contact name
                                </label>
                                <input type="text"
                                       class="form-control"
                                       id="emergencyContactName"
                                       name="emergency_contact_name"
                                       maxlength="150"
                                       autocomplete="name">
                            </div>

                            <div class="col-md-6">
                                <label for="emergencyContactPhone" class="form-label">
                                    Emergency contact phone
                                </label>
                                <input type="tel"
                                       class="form-control"
                                       id="emergencyContactPhone"
                                       name="emergency_contact_phone"
                                       maxlength="20"
                                       autocomplete="tel">
                            </div>
                        </div>
                    </fieldset>

                    <div class="d-flex flex-wrap gap-2 mt-4">
                        <button type="submit"
                                id="saveProfileButton"
                                class="btn btn-primary"
                                disabled>
                            Save changes
                        </button>
                        <button type="button"
                                id="cancelProfileButton"
                                class="btn btn-outline-secondary"
                                disabled>
                            Cancel
                        </button>
                    </div>
                </form>
            </section>
        </div>
    </div>

    <div class="row g-4 mt-0">
        <div class="col-lg-8 offset-lg-4">
            <section class="profile-panel" aria-labelledby="changePasswordHeading">
                <div class="profile-form-heading">
                    <h2 id="changePasswordHeading">Change password</h2>
                    <p>
                        Choose a password you have not used before. You will need
                        to sign in again after changing it.
                    </p>
                </div>

                <div id="passwordFeedback"
                     class="alert d-none"
                     role="status"
                     aria-live="polite"></div>

                <form id="patientPasswordForm">
                    <div class="row g-3">
                        <div class="col-12">
                            <label for="currentPassword" class="form-label">
                                Current password
                            </label>
                            <input type="password"
                                   class="form-control"
                                   id="currentPassword"
                                   name="current_password"
                                   autocomplete="current-password"
                                   required>
                        </div>

                        <div class="col-md-6">
                            <label for="newPassword" class="form-label">
                                New password
                            </label>
                            <input type="password"
                                   class="form-control"
                                   id="newPassword"
                                   name="new_password"
                                   autocomplete="new-password"
                                   minlength="12"
                                   required>
                            <p class="password-requirement">
                                Use at least 12 characters.
                            </p>
                        </div>

                        <div class="col-md-6">
                            <label for="confirmNewPassword" class="form-label">
                                Confirm new password
                            </label>
                            <input type="password"
                                   class="form-control"
                                   id="confirmNewPassword"
                                   name="new_password_confirmation"
                                   autocomplete="new-password"
                                   minlength="12"
                                   required>
                        </div>
                    </div>

                    <div class="mt-4">
                        <button type="submit"
                                id="changePasswordButton"
                                class="btn btn-primary">
                            Update password
                        </button>
                    </div>
                </form>
            </section>
        </div>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/patient/profile.js') ?>"></script>
<?= $this->endSection() ?>
