<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid py-4">
    <div class="mb-4">
        <h4 class="mb-1">Consultation Management</h4>
        <p class="text-muted mb-0">
            Review patient bookings, payment holds, cancellations, and completed consultations.
        </p>
    </div>

    <div id="adminConsultationsAlert"
         class="alert alert-danger d-none"
         role="alert"></div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="row g-3 mb-4">
                <div class="col-lg-6 col-md-8">
                    <label for="adminConsultationsSearch" class="form-label">
                        Search consultations
                    </label>
                    <input type="search"
                           id="adminConsultationsSearch"
                           class="form-control"
                           placeholder="Appointment number, patient, doctor, or email">
                </div>

                <div class="col-lg-3 col-md-4">
                    <label for="adminConsultationsStatus" class="form-label">
                        Consultation status
                    </label>
                    <select id="adminConsultationsStatus" class="form-select">
                        <option value="">All statuses</option>
                        <option value="pending_payment">
                            Partially booked — awaiting payment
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
                    <label for="adminConsultationsPerPage" class="form-label">
                        Rows per page
                    </label>
                    <select id="adminConsultationsPerPage" class="form-select">
                        <option value="10">10</option>
                        <option value="25" selected>25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>
                </div>
            </div>

            <div id="adminConsultationsLoading"
                 class="text-center text-muted py-5">
                Loading consultations...
            </div>

            <div id="adminConsultationsEmpty"
                 class="text-center text-muted py-5 d-none">
                No consultations match the selected filters.
            </div>

            <div id="adminConsultationsTableContainer"
                 class="table-responsive d-none">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Appointment</th>
                            <th>Patient</th>
                            <th>Doctor</th>
                            <th>Date and time</th>
                            <th>Mode</th>
                            <th>Fee</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody id="adminConsultationsTable"></tbody>
                </table>
            </div>

            <div class="d-flex flex-wrap justify-content-between
                        align-items-center gap-3 mt-3">
                <div id="adminConsultationsRecordInfo"
                     class="small text-muted"
                     aria-live="polite"></div>

                <nav id="adminConsultationsPagination"
                     class="d-none"
                     aria-label="Consultation pages">
                    <ul class="pagination pagination-sm mb-0">
                        <li class="page-item">
                            <button type="button"
                                    id="adminConsultationsPrevious"
                                    class="page-link">
                                Previous
                            </button>
                        </li>
                        <li class="page-item disabled">
                            <span id="adminConsultationsPageInfo"
                                  class="page-link"></span>
                        </li>
                        <li class="page-item">
                            <button type="button"
                                    id="adminConsultationsNext"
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
<script src="<?= base_url('assets/js/pages/admin/consultations.js') ?>"></script>
<?= $this->endSection() ?>
