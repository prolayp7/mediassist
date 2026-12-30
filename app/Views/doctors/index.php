<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h4 class="mb-1">Find a Doctor</h4>
            <p class="text-muted mb-0">
                Browse active, verified doctors and their specialties.
            </p>
        </div>
    </div>

    <div id="doctorDirectoryAlert" class="alert d-none" role="alert"></div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="row g-3 align-items-end mb-4">
                <div class="col-xl-5 col-lg-4 col-md-12">
                    <label for="doctorDirectorySearch" class="form-label">
                        Search doctors
                    </label>
                    <input type="search" id="doctorDirectorySearch"
                           class="form-control"
                           placeholder="Name, qualification or biography">
                </div>
                <div class="col-xl-3 col-lg-3 col-md-6">
                    <label for="doctorDirectorySpecialization" class="form-label">
                        Specialization / department
                    </label>
                    <select id="doctorDirectorySpecialization" class="form-select">
                        <option value="">All specialties</option>
                    </select>
                </div>
                <div class="col-xl-2 col-lg-3 col-md-6">
                    <label for="doctorDirectorySort" class="form-label">
                        Sort by
                    </label>
                    <select id="doctorDirectorySort" class="form-select">
                        <option value="name">Name</option>
                        <option value="experience_years">Experience</option>
                        <option value="consultation_fee">Consultation fee</option>
                        <option value="qualification">Qualification</option>
                    </select>
                </div>
                <div class="col-xl-2 col-lg-2 col-md-6">
                    <label for="doctorDirectoryOrder" class="form-label">
                        Order
                    </label>
                    <select id="doctorDirectoryOrder" class="form-select">
                        <option value="asc">Ascending</option>
                        <option value="desc">Descending</option>
                    </select>
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                <div class="d-flex align-items-center gap-2">
                    <label for="doctorDirectoryPerPage" class="small text-muted">
                        Show
                    </label>
                    <select id="doctorDirectoryPerPage"
                            class="form-select form-select-sm"
                            style="width: 80px;">
                        <option value="12" selected>12</option>
                        <option value="24">24</option>
                        <option value="48">48</option>
                    </select>
                    <span class="small text-muted">doctors</span>
                </div>
                <div id="doctorDirectoryRecordInfo" class="small text-muted">
                    Loading doctors...
                </div>
            </div>

            <div id="doctorDirectoryCards" class="row g-3">
                <div class="col-12 text-center text-muted py-5">
                    Loading doctors...
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center mt-4">
                <div id="doctorDirectoryPageInfo" class="small text-muted"></div>
                <nav aria-label="Doctor directory pagination">
                    <ul id="doctorDirectoryPagination"
                        class="pagination pagination-sm mb-0"></ul>
                </nav>
            </div>
        </div>
    </div>

    <div class="modal fade" id="doctorDetailsBookingModal" tabindex="-1"
         aria-labelledby="doctorDetailsBookingTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="doctorDetailsBookingTitle">
                            Doctor details
                        </h5>
                        <div id="doctorDetailsBookingSubtitle"
                             class="small text-muted"></div>
                    </div>
                    <button type="button" class="btn-close"
                            data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="doctorBookingAlert" class="alert d-none"
                         role="alert"></div>

                    <div class="row g-3 mb-4">
                        <div class="col-sm-4">
                            <div class="small text-muted">Experience</div>
                            <div id="doctorBookingExperience" class="fw-semibold"></div>
                        </div>
                        <div class="col-sm-4">
                            <div class="small text-muted">Consultation fee</div>
                            <div id="doctorBookingFee" class="fw-semibold"></div>
                        </div>
                        <div class="col-sm-4">
                            <div class="small text-muted">Specialization</div>
                            <div id="doctorBookingSpecializations"></div>
                        </div>
                    </div>
                    <p id="doctorBookingBiography" class="text-muted mb-4"></p>

                    <hr>
                    <h6 class="mb-1">Available appointment slots</h6>
                    <p class="small text-muted mb-3">
                        Select a date and a time to request an appointment.
                    </p>

                    <div class="row g-3 align-items-end mb-3">
                        <div class="col-sm-6">
                            <label for="doctorBookingDate" class="form-label">
                                Date
                            </label>
                            <input type="date" id="doctorBookingDate"
                                   class="form-control">
                        </div>
                        <div class="col-sm-6 small text-muted"
                             id="doctorBookingTimezone"></div>
                    </div>

                    <div id="doctorBookingSlots" class="row g-2 mb-4"
                         aria-live="polite">
                        <div class="col-12 small text-muted">
                            Choose a date to view available times.
                        </div>
                    </div>
                    <div id="doctorSelectedSlotInfo"
                         class="small text-primary mb-3"></div>

                    <div id="doctorStripePaymentSection"
                         class="border rounded p-3 mb-3 d-none">
                        <label for="doctorStripeCard" class="form-label">
                            Card details
                        </label>
                        <div id="doctorStripeCard"
                             class="form-control py-3"></div>
                        <div id="doctorStripeCardError"
                             class="small text-danger mt-2"
                             role="alert"></div>
                    </div>

                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label for="doctorBookingMode" class="form-label">
                                Consultation mode
                            </label>
                            <select id="doctorBookingMode" class="form-select">
                                <option value="in_person">In person</option>
                                <option value="video">Video consultation</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label for="doctorBookingReason" class="form-label">
                                Reason for visit <span class="text-muted">(optional)</span>
                            </label>
                            <textarea id="doctorBookingReason"
                                      class="form-control" rows="2"
                                      maxlength="2000"
                                      placeholder="Briefly describe what you need help with"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer justify-content-between">
                    <span class="small text-muted">
                        Requests are pending until the doctor confirms.
                    </span>
                    <button type="button" id="doctorBookingSubmit"
                            class="btn btn-primary" disabled>
                        Request appointment
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="https://js.stripe.com/v3/"></script>
<script src="<?= base_url('assets/js/pages/doctors.js') ?>"></script>
<?= $this->endSection() ?>
