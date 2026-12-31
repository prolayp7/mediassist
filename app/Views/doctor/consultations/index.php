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

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/doctor/consultations.js') ?>"></script>
<?= $this->endSection() ?>
