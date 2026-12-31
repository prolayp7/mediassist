<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid">

    <!-- Dashboard Header -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1">Patient Dashboard</h4>
            <p class="text-muted mb-0">
                Welcome back, <span id="patientName">Patient</span>.
                Here's your consultation overview.
            </p>
        </div>

        <a href="<?= base_url('doctors') ?>" class="btn btn-primary">
            Find a Doctor
        </a>
    </div>

    <!-- Summary Cards -->
    <div class="row g-3 mb-4">

        <div class="col-md-4">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <p class="text-muted mb-2">Total Consultations</p>
                    <h3 class="mb-0" id="totalConsultations">--</h3>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <p class="text-muted mb-2">Upcoming Consultations</p>
                    <h3 class="mb-0 text-primary" id="upcomingConsultations">--</h3>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <p class="text-muted mb-2">Completed Consultations</p>
                    <h3 class="mb-0 text-success" id="completedConsultations">--</h3>
                </div>
            </div>
        </div>

    </div>

    <!-- Upcoming Consultations -->
    <div class="card border-0 shadow-sm mb-4">

        <div class="card-header bg-white py-3">
            <div class="d-flex justify-content-between align-items-center">
                <h5 class="mb-0">Upcoming Consultations</h5>

                <a href="<?= base_url('consultations') ?>"
                   class="text-decoration-none small">
                    View All
                </a>
            </div>
        </div>

        <div class="card-body">

            <div id="upcomingConsultationsLoading"
                 class="text-center text-muted py-4">
                Loading consultations...
            </div>

            <div id="upcomingConsultationsEmpty"
                 class="text-center text-muted py-4 d-none">
                <p class="mb-2">You don't have any upcoming consultations.</p>

                <a href="<?= base_url('doctors') ?>"
                   class="btn btn-outline-primary btn-sm">
                    Book a Consultation
                </a>
            </div>

            <div id="upcomingConsultationsError"
                 class="alert alert-danger d-none">
                Unable to load your upcoming consultations.
            </div>

            <div class="table-responsive d-none"
                 id="upcomingConsultationsContainer"
                 data-consultation-url="<?= esc(base_url('consultations'), 'attr') ?>">

                <table class="table table-hover align-middle mb-0">

                    <thead>
                        <tr>
                            <th>Doctor</th>
                            <th>Date</th>
                            <th>Time</th>
                            <th>Consultation Type</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody id="upcomingConsultationsTable">
                        <!-- Populated through API -->
                    </tbody>

                </table>

            </div>

        </div>
    </div>

    <!-- Quick Actions -->
    <div class="card border-0 shadow-sm">

        <div class="card-header bg-white py-3">
            <h5 class="mb-0">Quick Actions</h5>
        </div>

        <div class="card-body">

            <div class="row g-3">

                <div class="col-md-4 col-sm-6">
                    <a href="<?= base_url('doctors') ?>"
                    class="btn btn-outline-primary w-100 py-3">
                        Find Doctors
                    </a>
                </div>

                <div class="col-md-4 col-sm-6">
                    <a href="<?= base_url('doctors') ?>"
                    class="btn btn-outline-primary w-100 py-3">
                        Book Consultation
                    </a>
                </div>

                <div class="col-md-4 col-sm-6">
                    <a href="<?= base_url('consultations') ?>"
                    class="btn btn-outline-primary w-100 py-3">
                        My Consultations
                    </a>
                </div>

                <div class="col-md-4 col-sm-6">
                    <a href="<?= base_url('consultations?status=completed') ?>"
                    class="btn btn-outline-primary w-100 py-3">
                        Consultation History
                    </a>
                </div>

                <div class="col-md-4 col-sm-6">
                    <a href="<?= base_url('profile') ?>"
                    class="btn btn-outline-primary w-100 py-3">
                        My Profile
                    </a>
                </div>

            </div>

        </div>
    </div>

</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/patient/dashboard.js') ?>"></script>
<?= $this->endSection() ?>