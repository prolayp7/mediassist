<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid">

    <div class="mb-4">
        <h4 class="mb-1">Admin Dashboard</h4>
        <p class="text-muted mb-0">
            MediAssist application overview.
        </p>
    </div>

    <div class="row g-3 mb-4">

        <div class="col-md-3">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <p class="text-muted mb-2">Total Patients</p>
                    <h3 id="adminTotalPatients">
                        <?= esc(number_format($metrics['patients'])) ?>
                    </h3>
                </div>
            </div>
        </div>

        <div class="col-md-3">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <p class="text-muted mb-2">Total Doctors</p>
                    <h3 id="adminTotalDoctors">
                        <?= esc(number_format($metrics['doctors'])) ?>
                    </h3>
                </div>
            </div>
        </div>

        <div class="col-md-3">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <p class="text-muted mb-2">Total Appointments</p>
                    <h3 id="adminTotalAppointments">
                        <?= esc(number_format($metrics['appointments'])) ?>
                    </h3>
                </div>
            </div>
        </div>

        <div class="col-md-3">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <p class="text-muted mb-2">Pending Appointments</p>
                    <h3 id="adminPendingAppointments">
                        <?= esc(number_format($metrics['pendingAppointments'])) ?>
                    </h3>
                </div>
            </div>
        </div>

    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3">
            <h5 class="mb-0">Administration</h5>
        </div>

        <div class="card-body">

            <div class="row g-3">

                <div class="col-md-3">
                    <a href="<?= base_url('admin/users') ?>"
                       class="btn btn-outline-primary w-100 py-3">
                        Manage Users
                    </a>
                </div>

                <div class="col-md-3">
                    <a href="<?= base_url('admin/doctors') ?>"
                       class="btn btn-outline-primary w-100 py-3">
                        Manage Doctors
                    </a>
                </div>

                <div class="col-md-3">
                    <a href="<?= base_url('admin/consultations') ?>"
                       class="btn btn-outline-primary w-100 py-3">
                        Manage Appointments
                    </a>
                </div>

                <div class="col-md-3">
                    <a href="<?= base_url('admin/roles') ?>"
                       class="btn btn-outline-primary w-100 py-3">
                        Roles & Permissions
                    </a>
                </div>

            </div>

        </div>
    </div>

</div>

<?= $this->endSection() ?>