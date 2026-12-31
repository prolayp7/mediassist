<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h4 class="mb-1">My Consultations</h4>
            <p class="text-muted mb-0">
                Review your appointment requests and consultation history.
            </p>
        </div>
        <a href="<?= base_url('doctors') ?>" class="btn btn-primary">
            Find a Doctor
        </a>
    </div>

    <div id="consultationsError" class="alert alert-danger d-none"
         role="alert"></div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 d-flex flex-wrap
                    justify-content-between align-items-center gap-3">
            <h5 class="mb-0">Appointments</h5>
            <div class="d-flex align-items-center gap-2">
                <label for="consultationsStatusFilter"
                       class="small text-muted">Status</label>
                <select id="consultationsStatusFilter"
                        class="form-select form-select-sm"
                        style="width: 170px;">
                    <option value="">All statuses</option>
                    <option value="pending_payment">Pending payment</option>
                    <option value="pending">Pending</option>
                    <option value="confirmed">Confirmed</option>
                    <option value="rejected">Rejected</option>
                    <option value="cancelled">Cancelled</option>
                    <option value="completed">Completed</option>
                    <option value="no_show">No show</option>
                    <option value="expired">Expired</option>
                    <option value="refunded">Refunded</option>
                </select>
            </div>
        </div>

        <div class="card-body">
            <div id="consultationsLoading" class="text-center text-muted py-5">
                Loading your consultations...
            </div>

            <div id="consultationsEmpty"
                 class="text-center text-muted py-5 d-none">
                <p id="consultationsEmptyMessage" class="mb-3">
                    You have not booked any consultations yet.
                </p>
                <a href="<?= base_url('doctors') ?>"
                   class="btn btn-outline-primary btn-sm">Find a Doctor</a>
            </div>

            <div id="consultationsTableContainer"
                 class="table-responsive d-none">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Appointment</th>
                            <th>Doctor</th>
                            <th>Date &amp; time</th>
                            <th>Mode</th>
                            <th>Fee</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody id="consultationsTable"></tbody>
                </table>
            </div>

            <div id="consultationsCount"
                 class="small text-muted mt-3 d-none"></div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/consultations.js') ?>"></script>
<?= $this->endSection() ?>
