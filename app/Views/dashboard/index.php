<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="mb-4">
    <h4 class="mb-1">Dashboard</h4>
    <p class="text-muted mb-0">
        Welcome to MediAssist Healthcare Consultation Platform.
    </p>
</div>

<div class="row g-3">

    <div class="col-md-4">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <div class="text-muted mb-2">Appointments</div>
                <h4 class="mb-0">--</h4>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <div class="text-muted mb-2">Profile</div>
                <h4 class="mb-0">View Profile</h4>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <div class="text-muted mb-2">Consultations</div>
                <h4 class="mb-0">--</h4>
            </div>
        </div>
    </div>

</div>

<div class="card border-0 shadow-sm mt-4">

    <div class="card-body">

        <h5 class="mb-3">Getting Started</h5>

        <p class="text-muted mb-0">
            Your MediAssist dashboard is ready. Application features
            will appear here based on your account permissions.
        </p>

    </div>

</div>

<?= $this->endSection() ?>