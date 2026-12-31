<?= $this->extend('layouts/app') ?>

<?= $this->section('styles') ?>
<style>
    .doctor-availability-page {
        max-width: 1120px;
        margin: 0 auto;
        color: #2f3437;
    }

    .doctor-availability-header {
        margin-bottom: 28px;
    }

    .doctor-availability-eyebrow {
        margin-bottom: 8px;
        color: #1f6c9f;
        font-size: 0.72rem;
        font-weight: 650;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }

    .doctor-availability-title {
        margin-bottom: 8px;
        font-size: clamp(2rem, 4vw, 2.75rem);
        font-weight: 500;
    }

    .doctor-availability-description {
        max-width: 680px;
        margin: 0;
        color: #787774;
        line-height: 1.6;
    }

    .doctor-availability-panel {
        height: 100%;
        padding: 24px;
        border: 1px solid #eaeaea;
        border-radius: 8px;
        background: #fff;
    }

    .doctor-availability-panel h2 {
        margin-bottom: 6px;
        font-size: 1.1rem;
        font-weight: 600;
    }

    .doctor-availability-panel .panel-description {
        margin-bottom: 22px;
        color: #787774;
        line-height: 1.6;
    }

    .doctor-availability-page .form-label {
        color: #414749;
        font-size: 0.88rem;
        font-weight: 550;
    }

    .doctor-availability-page .form-control,
    .doctor-availability-page .form-select {
        min-height: 42px;
        border-color: #dedfdd;
        border-radius: 5px;
    }

    .doctor-availability-page .form-control:focus,
    .doctor-availability-page .form-select:focus {
        border-color: #8abdd8;
        box-shadow: 0 0 0 0.2rem rgba(31, 108, 159, 0.12);
    }

    .availability-period {
        padding: 16px;
        border: 1px solid #eaeaea;
        border-radius: 6px;
        background: #fbfbfa;
    }

    .availability-period + .availability-period {
        margin-top: 12px;
    }

    .availability-feedback {
        min-height: 24px;
    }

    .availability-help {
        margin-top: 6px;
        color: #787774;
        font-size: 0.8rem;
    }

    @media (max-width: 575px) {
        .doctor-availability-panel {
            padding: 20px;
        }
    }
</style>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<main class="doctor-availability-page">
    <header class="doctor-availability-header">
        <p class="doctor-availability-eyebrow">Doctor schedule</p>
        <h1 class="doctor-availability-title">My availability</h1>
        <p class="doctor-availability-description">
            Set your appointment preferences, recurring weekly hours, and
            date-specific changes. Patients can book only within your active
            availability.
        </p>
    </header>

    <div id="doctorAvailabilityLoading"
         class="text-muted py-4"
         role="status"
         aria-live="polite">
        Loading your availability...
    </div>
    <div id="doctorAvailabilityError"
         class="alert alert-danger d-none"
         role="alert"></div>

    <div id="doctorAvailabilityContent" class="d-none">
        <div class="row g-4">
            <div class="col-12">
                <section class="doctor-availability-panel"
                         aria-labelledby="availabilitySettingsHeading">
                    <h2 id="availabilitySettingsHeading">Appointment settings</h2>
                    <p class="panel-description">
                        Choose the timezone and appointment spacing used for
                        your schedule.
                    </p>
                    <form id="doctorAvailabilitySettingsForm">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="availabilityTimezone"
                                       class="form-label">Timezone</label>
                                <input type="text"
                                       id="availabilityTimezone"
                                       class="form-control"
                                       required
                                       maxlength="64"
                                       placeholder="e.g. Asia/Kolkata">
                                <p class="availability-help mb-0">
                                    Use an IANA timezone such as
                                    <code>Asia/Kolkata</code> or
                                    <code>UTC</code>.
                                </p>
                            </div>
                            <div class="col-md-3">
                                <label for="availabilityDuration"
                                       class="form-label">
                                    Appointment duration (minutes)
                                </label>
                                <input type="number"
                                       id="availabilityDuration"
                                       class="form-control"
                                       min="5"
                                       max="240"
                                       step="5"
                                       required>
                            </div>
                            <div class="col-md-3">
                                <label for="availabilityBuffer"
                                       class="form-label">
                                    Buffer between appointments (minutes)
                                </label>
                                <input type="number"
                                       id="availabilityBuffer"
                                       class="form-control"
                                       min="0"
                                       max="1440"
                                       step="1"
                                       required>
                            </div>
                            <div class="col-12 d-flex flex-wrap
                                        justify-content-between
                                        align-items-center gap-3">
                                <div class="form-check">
                                    <input type="checkbox"
                                           id="availabilityActive"
                                           class="form-check-input">
                                    <label for="availabilityActive"
                                           class="form-check-label">
                                        Accept appointments
                                    </label>
                                </div>
                                <button type="submit"
                                        id="saveAvailabilitySettings"
                                        class="btn btn-dark">
                                    Save settings
                                </button>
                            </div>
                        </div>
                        <div id="availabilitySettingsFeedback"
                             class="availability-feedback small mt-3"
                             role="status"
                             aria-live="polite"></div>
                    </form>
                </section>
            </div>

            <div class="col-12">
                <section class="doctor-availability-panel"
                         aria-labelledby="weeklyAvailabilityHeading">
                    <div class="d-flex flex-wrap justify-content-between
                                align-items-start gap-3">
                        <div>
                            <h2 id="weeklyAvailabilityHeading">
                                Weekly availability
                            </h2>
                            <p class="panel-description">
                                Add recurring time periods. You can add more
                                than one period per day and optionally set
                                effective dates.
                            </p>
                        </div>
                        <button type="button"
                                id="addAvailabilityPeriod"
                                class="btn btn-outline-secondary">
                            Add time period
                        </button>
                    </div>
                    <form id="doctorWeeklyAvailabilityForm">
                        <div id="weeklyAvailabilityPeriods"></div>
                        <p id="weeklyAvailabilityEmpty"
                           class="text-muted mb-3 d-none">
                            No weekly hours are set. Add a time period to
                            become bookable.
                        </p>
                        <div class="d-flex justify-content-end">
                            <button type="submit"
                                    id="saveWeeklyAvailability"
                                    class="btn btn-dark">
                                Save weekly hours
                            </button>
                        </div>
                        <div id="weeklyAvailabilityFeedback"
                             class="availability-feedback small mt-3"
                             role="status"
                             aria-live="polite"></div>
                    </form>
                </section>
            </div>

            <div class="col-12">
                <section class="doctor-availability-panel"
                         aria-labelledby="availabilityExceptionsHeading">
                    <h2 id="availabilityExceptionsHeading">
                        Date-specific changes
                    </h2>
                    <p class="panel-description">
                        Close a day or part of a day, or add opening hours for
                        a date outside your regular schedule.
                    </p>
                    <div class="row g-3 align-items-end mb-3">
                        <div class="col-sm-6 col-md-4">
                            <label for="availabilityExceptionDate"
                                   class="form-label">Date</label>
                            <input type="date"
                                   id="availabilityExceptionDate"
                                   class="form-control"
                                   required>
                        </div>
                        <div class="col-sm-6 col-md-8">
                            <button type="button"
                                    id="addAvailabilityException"
                                    class="btn btn-outline-secondary">
                                Add date change
                            </button>
                            <button type="button"
                                    id="reloadAvailabilityExceptions"
                                    class="btn btn-outline-secondary ms-2">
                                Reload date
                            </button>
                        </div>
                    </div>
                    <form id="doctorAvailabilityExceptionsForm">
                        <div id="availabilityExceptions"></div>
                        <p id="availabilityExceptionsEmpty"
                           class="text-muted mb-3 d-none">
                            No date-specific changes for this date.
                        </p>
                        <div class="d-flex justify-content-end">
                            <button type="submit"
                                    id="saveAvailabilityExceptions"
                                    class="btn btn-dark">
                                Save date changes
                            </button>
                        </div>
                        <div id="availabilityExceptionsFeedback"
                             class="availability-feedback small mt-3"
                             role="status"
                             aria-live="polite"></div>
                    </form>
                </section>
            </div>
        </div>
    </div>
</main>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/doctor/availability.js') ?>"></script>
<?= $this->endSection() ?>
