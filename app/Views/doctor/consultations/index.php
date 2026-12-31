<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid py-4">
    <div class="mb-4">
        <h4 class="mb-1">My Consultations</h4>
        <p class="text-muted mb-0">
            Review your patient appointments and their current status.
        </p>
    </div>

    <div id="doctorConsultationsError"
         class="alert alert-danger d-none"
         role="alert"></div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="row g-3 mb-4">
                <div class="col-lg-6 col-md-8">
                    <label for="doctorConsultationsSearch" class="form-label">
                        Search consultations
                    </label>
                    <input type="search"
                           id="doctorConsultationsSearch"
                           class="form-control"
                           placeholder="Appointment number or patient name">
                </div>

                <div class="col-lg-3 col-md-4">
                    <label for="doctorConsultationsStatus" class="form-label">
                        Consultation status
                    </label>
                    <select id="doctorConsultationsStatus" class="form-select">
                        <option value="">All statuses</option>
                        <option value="pending_payment">
                            Awaiting payment
                        </option>
                        <option value="pending">Pending</option>
                        <option value="confirmed">Booked</option>
                        <option value="rejected">Rejected</option>
                        <option value="cancelled">Cancelled</option>
                        <option value="completed">Completed</option>
                        <option value="no_show">No show</option>
                        <option value="expired">Expired</option>
                        <option value="refunded">Refunded</option>
                    </select>
                </div>

                <div class="col-lg-3 col-md-4">
                    <label for="doctorConsultationsPerPage" class="form-label">
                        Rows per page
                    </label>
                    <select id="doctorConsultationsPerPage" class="form-select">
                        <option value="10">10</option>
                        <option value="25" selected>25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>
                </div>
            </div>

            <div id="doctorConsultationsLoading"
                 class="text-center text-muted py-5">
                Loading your consultations...
            </div>

            <div id="doctorConsultationsEmpty"
                 class="text-center text-muted py-5 d-none">
                <p id="doctorConsultationsEmptyMessage" class="mb-0">
                    You do not have any consultations yet.
                </p>
            </div>

            <div id="doctorConsultationsTableContainer"
                 class="table-responsive d-none">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Appointment</th>
                            <th>Patient</th>
                            <th>Date and time</th>
                            <th>Mode</th>
                            <th>Fee</th>
                            <th>Status</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody id="doctorConsultationsTable"></tbody>
                </table>
            </div>

            <div class="d-flex flex-wrap justify-content-between
                        align-items-center gap-3 mt-3">
                <div id="doctorConsultationsCount"
                     class="small text-muted"
                     aria-live="polite"></div>

                <nav id="doctorConsultationsPagination"
                     class="d-none"
                     aria-label="Consultation pages">
                    <ul class="pagination pagination-sm mb-0">
                        <li class="page-item">
                            <button type="button"
                                    id="doctorConsultationsPrevious"
                                    class="page-link">
                                Previous
                            </button>
                        </li>
                        <li class="page-item disabled">
                            <span id="doctorConsultationsPageInfo"
                                  class="page-link"></span>
                        </li>
                        <li class="page-item">
                            <button type="button"
                                    id="doctorConsultationsNext"
                                    class="page-link">
                                Next
                            </button>
                        </li>
                    </ul>
                </nav>
            </div>
        </div>
    </div>
</div>

<div class="modal fade"
     id="doctorConsultationDetailsModal"
     tabindex="-1"
     aria-labelledby="doctorConsultationDetailsTitle"
     aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title fs-5"
                        id="doctorConsultationDetailsTitle">
                        Consultation details
                    </h2>
                    <p class="small text-muted mb-0">
                        Appointment and assigned patient information
                    </p>
                </div>
                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="Close"></button>
            </div>

            <div class="modal-body">
                <div id="doctorConsultationDetailsLoading"
                     class="text-center text-muted py-4"
                     role="status"
                     aria-live="polite">
                    Loading consultation details...
                </div>

                <div id="doctorConsultationDetailsError"
                     class="alert alert-danger d-none"
                     role="alert"></div>

                <div id="doctorConsultationDetailsContent" class="d-none">
                    <section class="mb-4"
                             aria-labelledby="consultationDetailsHeading">
                        <h3 id="consultationDetailsHeading"
                            class="h6 mb-3">Consultation</h3>
                        <dl class="row mb-0">
                            <dt class="col-sm-4">Appointment number</dt>
                            <dd class="col-sm-8"
                                id="detailAppointmentNumber">—</dd>

                            <dt class="col-sm-4">Status</dt>
                            <dd class="col-sm-8"
                                id="detailAppointmentStatus">—</dd>

                            <dt class="col-sm-4">Date and time</dt>
                            <dd class="col-sm-8"
                                id="detailAppointmentTime">—</dd>

                            <dt class="col-sm-4">Mode</dt>
                            <dd class="col-sm-8"
                                id="detailConsultationMode">—</dd>

                            <dt class="col-sm-4">Fee</dt>
                            <dd class="col-sm-8"
                                id="detailConsultationFee">—</dd>

                            <dt class="col-sm-4">Reason for visit</dt>
                            <dd class="col-sm-8 text-break"
                                id="detailReasonForVisit">—</dd>

                            <dt class="col-sm-4">Cancellation reason</dt>
                            <dd class="col-sm-8 text-break"
                                id="detailCancellationReason">—</dd>
                        </dl>
                    </section>

                    <hr>

                    <section aria-labelledby="patientDetailsHeading">
                        <h3 id="patientDetailsHeading"
                            class="h6 mb-3">Patient details</h3>
                        <dl class="row mb-0">
                            <dt class="col-sm-4">Name</dt>
                            <dd class="col-sm-8" id="detailPatientName">—</dd>

                            <dt class="col-sm-4">Email</dt>
                            <dd class="col-sm-8 text-break"
                                id="detailPatientEmail">—</dd>

                            <dt class="col-sm-4">Phone</dt>
                            <dd class="col-sm-8" id="detailPatientPhone">—</dd>

                            <dt class="col-sm-4">Date of birth</dt>
                            <dd class="col-sm-8"
                                id="detailPatientDateOfBirth">—</dd>

                            <dt class="col-sm-4">Gender</dt>
                            <dd class="col-sm-8" id="detailPatientGender">—</dd>

                            <dt class="col-sm-4">Emergency contact</dt>
                            <dd class="col-sm-8 text-break"
                                id="detailPatientEmergencyContact">—</dd>
                        </dl>
                    </section>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button"
                        class="btn btn-outline-secondary"
                        data-bs-dismiss="modal">
                    Close
                </button>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/doctor/consultations.js') ?>"></script>
<?= $this->endSection() ?>
