<?= $this->extend('layouts/app') ?>

<?= $this->section('styles') ?>
<style>
    .doctor-profile-page {
        max-width: 1120px;
        margin: 0 auto;
    }

    .doctor-profile-header {
        margin-bottom: 28px;
    }

    .doctor-profile-eyebrow {
        margin-bottom: 8px;
        color: #1f6c9f;
        font-size: 0.72rem;
        font-weight: 650;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }

    .doctor-profile-title {
        margin-bottom: 8px;
        color: #2f3437;
        font-size: clamp(2rem, 4vw, 2.75rem);
        font-weight: 500;
    }

    .doctor-profile-description {
        max-width: 620px;
        margin: 0;
        color: #787774;
        line-height: 1.6;
    }

    .doctor-profile-panel {
        height: 100%;
        padding: 24px;
        border: 1px solid #eaeaea;
        border-radius: 8px;
        background: #fff;
    }

    .doctor-profile-avatar {
        width: 64px;
        height: 64px;
        display: grid;
        place-items: center;
        border: 1px solid #dbe8ed;
        border-radius: 50%;
        background: #e1f3fe;
        color: #1f6c9f;
        font-size: 1.25rem;
        font-weight: 650;
    }

    .doctor-profile-avatar-image {
        width: 64px;
        height: 64px;
        border: 1px solid #dbe8ed;
        border-radius: 50%;
        object-fit: cover;
    }

    .doctor-profile-name {
        margin: 18px 0 4px;
        color: #2f3437;
        font-size: 1.2rem;
        font-weight: 600;
    }

    .doctor-profile-email {
        margin-bottom: 18px;
        color: #787774;
        overflow-wrap: anywhere;
    }

    .doctor-profile-facts {
        margin: 0;
    }

    .doctor-profile-facts dt {
        margin-top: 16px;
        color: #787774;
        font-size: 0.75rem;
        font-weight: 600;
        letter-spacing: 0.05em;
        text-transform: uppercase;
    }

    .doctor-profile-facts dt:first-child {
        margin-top: 0;
    }

    .doctor-profile-facts dd {
        margin: 4px 0 0;
        color: #2f3437;
        overflow-wrap: anywhere;
    }

    .doctor-profile-form-heading {
        margin-bottom: 22px;
    }

    .doctor-profile-form-heading h2 {
        margin-bottom: 6px;
        color: #2f3437;
        font-size: 1.1rem;
        font-weight: 600;
    }

    .doctor-profile-form-heading p {
        margin: 0;
        color: #787774;
        line-height: 1.6;
    }

    .doctor-profile-page .form-label {
        color: #414749;
        font-size: 0.88rem;
        font-weight: 550;
    }

    .doctor-profile-page .form-control {
        min-height: 44px;
        border-color: #dedfdd;
        border-radius: 5px;
    }

    .doctor-profile-page textarea.form-control {
        min-height: 140px;
    }

    .doctor-profile-page .form-control:focus {
        border-color: #8abdd8;
        box-shadow: 0 0 0 0.2rem rgba(31, 108, 159, 0.12);
    }

    .doctor-profile-specializations {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    .doctor-profile-specializations .badge {
        padding: 7px 10px;
        border: 1px solid #eaeaea;
        border-radius: 9999px;
        background: #f7f6f3;
        color: #414749;
        font-size: 0.78rem;
        font-weight: 500;
    }

    .doctor-profile-note {
        margin-top: 8px;
        color: #787774;
        font-size: 0.82rem;
    }

    @media (max-width: 575px) {
        .doctor-profile-panel {
            padding: 20px;
        }
    }
</style>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="doctor-profile-page">
    <header class="doctor-profile-header">
        <p class="doctor-profile-eyebrow">Doctor account</p>
        <h1 class="doctor-profile-title">My profile</h1>
        <p class="doctor-profile-description">
            Review your account and professional details. Keep your profile
            information current for patients and the care team.
        </p>
    </header>

    <div id="doctorProfileFeedback"
         class="alert d-none"
         role="status"
         aria-live="polite"></div>

    <div class="row g-4">
        <div class="col-lg-4">
            <section class="doctor-profile-panel"
                     aria-labelledby="doctorProfileSummaryHeading">
                <h2 id="doctorProfileSummaryHeading" class="visually-hidden">
                    Account summary
                </h2>

                <div id="doctorProfileAvatar"
                     class="doctor-profile-avatar"
                     aria-hidden="true">--</div>
                <img id="doctorProfileAvatarImage"
                     class="doctor-profile-avatar-image"
                     alt="Doctor profile picture"
                     hidden>
                <div class="mt-3">
                    <button type="button"
                            id="uploadDoctorProfilePictureButton"
                            class="btn btn-outline-secondary btn-sm"
                            disabled>
                        Upload photo
                    </button>
                    <input type="file"
                           id="doctorProfilePictureInput"
                           class="visually-hidden"
                           accept="image/jpeg,image/png,image/webp">
                    <p class="doctor-profile-note mb-0">
                        JPG, PNG or WEBP, up to 2 MB.
                    </p>
                    <div id="doctorProfilePictureFeedback"
                         class="small mt-2"
                         role="status"
                         aria-live="polite"></div>
                </div>
                <p id="doctorProfileName" class="doctor-profile-name">
                    Loading profile...
                </p>
                <p id="doctorProfileEmail" class="doctor-profile-email"></p>
                <span id="doctorVerificationStatus"
                      class="badge text-bg-secondary">Loading status</span>

                <dl class="doctor-profile-facts mt-4">
                    <dt>Phone</dt>
                    <dd id="doctorProfilePhone">—</dd>
                    <dt>Registration number</dt>
                    <dd id="doctorRegistrationNumber">—</dd>
                    <dt>Account created</dt>
                    <dd id="doctorProfileCreatedAt">—</dd>
                </dl>

                <div class="mt-4">
                    <p class="doctor-profile-facts mb-2">
                        <strong class="text-muted small text-uppercase">
                            Specializations
                        </strong>
                    </p>
                    <div id="doctorProfileSpecializations"
                         class="doctor-profile-specializations"
                         aria-live="polite">
                        <span class="text-muted">Loading...</span>
                    </div>
                    <p class="doctor-profile-note mb-0">
                        Contact an administrator to update your registration
                        number or specializations.
                    </p>
                </div>
            </section>
        </div>

        <div class="col-lg-8">
            <section class="doctor-profile-panel"
                     aria-labelledby="doctorProfessionalDetailsHeading">
                <div class="doctor-profile-form-heading">
                    <h2 id="doctorProfessionalDetailsHeading">
                        Professional details
                    </h2>
                    <p>
                        Update the information shown on your doctor profile.
                    </p>
                </div>

                <form id="doctorProfileForm">
                    <fieldset id="doctorProfileFields" disabled>
                        <div class="row g-3">
                            <div class="col-md-8">
                                <label for="doctorQualification"
                                       class="form-label">Qualification</label>
                                <input type="text"
                                       class="form-control"
                                       id="doctorQualification"
                                       name="qualification"
                                       maxlength="255"
                                       required>
                            </div>

                            <div class="col-md-4">
                                <label for="doctorExperienceYears"
                                       class="form-label">Years of experience</label>
                                <input type="number"
                                       class="form-control"
                                       id="doctorExperienceYears"
                                       name="experience_years"
                                       min="0"
                                       max="100"
                                       step="1"
                                       required>
                            </div>

                            <div class="col-md-6">
                                <label for="doctorConsultationFee"
                                       class="form-label">Consultation fee</label>
                                <input type="number"
                                       class="form-control"
                                       id="doctorConsultationFee"
                                       name="consultation_fee"
                                       min="0"
                                       max="99999999.99"
                                       step="0.01"
                                       required>
                            </div>

                            <div class="col-12">
                                <label for="doctorBio"
                                       class="form-label">Professional biography</label>
                                <textarea class="form-control"
                                          id="doctorBio"
                                          name="bio"
                                          maxlength="10000"></textarea>
                            </div>
                        </div>
                    </fieldset>

                    <div class="d-flex flex-wrap gap-2 mt-4">
                        <button type="submit"
                                id="saveDoctorProfileButton"
                                class="btn btn-primary"
                                disabled>
                            Save changes
                        </button>
                        <button type="button"
                                id="cancelDoctorProfileButton"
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
            <section class="doctor-profile-panel"
                     aria-labelledby="doctorChangePasswordHeading">
                <div class="doctor-profile-form-heading">
                    <h2 id="doctorChangePasswordHeading">Change password</h2>
                    <p>
                        Choose a password you have not used before. You will
                        need to sign in again after changing it.
                    </p>
                </div>

                <div id="doctorPasswordFeedback"
                     class="alert d-none"
                     role="status"
                     aria-live="polite"></div>

                <form id="doctorPasswordForm">
                    <div class="row g-3">
                        <div class="col-12">
                            <label for="doctorCurrentPassword"
                                   class="form-label">Current password</label>
                            <input type="password"
                                   class="form-control"
                                   id="doctorCurrentPassword"
                                   name="current_password"
                                   autocomplete="current-password"
                                   required>
                        </div>

                        <div class="col-md-6">
                            <label for="doctorNewPassword"
                                   class="form-label">New password</label>
                            <input type="password"
                                   class="form-control"
                                   id="doctorNewPassword"
                                   name="new_password"
                                   autocomplete="new-password"
                                   minlength="12"
                                   required>
                            <p class="doctor-profile-note">
                                Use at least 12 characters.
                            </p>
                        </div>

                        <div class="col-md-6">
                            <label for="doctorConfirmNewPassword"
                                   class="form-label">Confirm new password</label>
                            <input type="password"
                                   class="form-control"
                                   id="doctorConfirmNewPassword"
                                   name="new_password_confirmation"
                                   autocomplete="new-password"
                                   minlength="12"
                                   required>
                        </div>
                    </div>

                    <div class="mt-4">
                        <button type="submit"
                                id="doctorChangePasswordButton"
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
<script src="<?= base_url('assets/js/pages/doctor/profile.js') ?>"></script>
<?= $this->endSection() ?>
