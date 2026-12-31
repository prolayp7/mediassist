<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid">

    <div class="mb-4">
        <h4 class="mb-1">Doctor Dashboard</h4>
        <p class="text-muted mb-0">
            Your consultation and availability overview.
        </p>
    </div>

    <div id="doctorDashboardError"
         class="alert alert-danger d-none"
         role="alert"></div>

    <div class="row g-3 mb-4">

        <div class="col-md-4">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <p class="text-muted mb-2">Today's Appointments</p>
                    <h3 id="doctorTodayAppointments">--</h3>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <p class="text-muted mb-2">Upcoming Appointments</p>
                    <h3 id="doctorUpcomingAppointments">--</h3>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <p class="text-muted mb-2">Completed Consultations</p>
                    <h3 id="doctorCompletedAppointments">--</h3>
                </div>
            </div>
        </div>

    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3">
            <h5 class="mb-0">Doctor Actions</h5>
        </div>

        <div class="card-body">

            <div class="row g-3">

                <div class="col-md-4">
                    <a href="<?= base_url('doctor/consultations') ?>"
                       class="btn btn-outline-primary w-100 py-3">
                        My Appointments
                    </a>
                </div>

                <div class="col-md-4">
                    <a href="<?= base_url('doctor/availability') ?>"
                       class="btn btn-outline-primary w-100 py-3">
                        Manage Availability
                    </a>
                </div>

                <div class="col-md-4">
                    <a href="<?= base_url('doctor/profile') ?>"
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
<script src="<?= base_url('assets/js/pages/doctor/dashboard.js') ?>"></script>
<?= $this->endSection() ?>