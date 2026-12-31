<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid"
     id="consultationPage"
     data-appointment-id="<?= esc((string) $appointmentId, 'attr') ?>">

    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1">Consultation Details</h4>
            <p class="text-muted mb-0">
                View your appointment information.
            </p>
        </div>

        <a href="<?= base_url('/') ?>" class="btn btn-outline-secondary btn-sm">
            Back to Dashboard
        </a>
    </div>

    <div id="consultationLoading" class="text-center py-5">
        <div class="spinner-border text-primary" role="status"></div>
        <p class="text-muted mt-2">Loading consultation details...</p>
    </div>

    <div id="consultationError" class="alert alert-danger d-none"></div>

    <div id="consultationDetails" class="d-none">

        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white py-3 d-flex justify-content-between">
                <h5 class="mb-0">Appointment Information</h5>
                <span id="consultationStatus"></span>
            </div>

            <div class="card-body">
                <div class="row g-3">

                    <div class="col-md-6">
                        <small class="text-muted">Appointment Number</small>
                        <p class="mb-0 fw-semibold" id="appointmentNumber">—</p>
                    </div>

                    <div class="col-md-6">
                        <small class="text-muted">Consultation Mode</small>
                        <p class="mb-0" id="consultationMode">—</p>
                    </div>

                    <div class="col-md-6">
                        <small class="text-muted">Appointment Date</small>
                        <p class="mb-0" id="appointmentDate">—</p>
                    </div>

                    <div class="col-md-6">
                        <small class="text-muted">Appointment Time</small>
                        <p class="mb-0" id="appointmentTime">—</p>
                    </div>

                    <div class="col-md-6">
                        <small class="text-muted">Consultation Fee</small>
                        <p class="mb-0" id="consultationFee">—</p>
                    </div>

                    <div class="col-md-6">
                        <small class="text-muted">Booking Date</small>
                        <p class="mb-0" id="bookingDate">—</p>
                    </div>

                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white py-3">
                <h5 class="mb-0">Doctor Information</h5>
            </div>

            <div class="card-body">
                <p class="mb-1 fw-semibold" id="doctorName">—</p>
                <p class="text-muted mb-0" id="doctorQualification">—</p>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white py-3">
                <h5 class="mb-0">Reason for Visit</h5>
            </div>

            <div class="card-body">
                <p class="mb-0" id="reasonForVisit">—</p>
            </div>
        </div>

        <div id="cancellationSection" class="card border-0 shadow-sm d-none">
            <div class="card-header bg-white py-3">
                <h5 class="mb-0">Cancellation Information</h5>
            </div>

            <div class="card-body">
                <p class="mb-0" id="cancellationReason">—</p>
            </div>
        </div>

    </div>

</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/patient/consultations.js') ?>"></script>
<?= $this->endSection() ?>