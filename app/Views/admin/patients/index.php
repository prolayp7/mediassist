<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid py-4">

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h4 class="mb-1">Patient Management</h4>
            <p class="text-muted mb-0">
                View and manage registered patients.
            </p>
        </div>
        <div class="d-flex gap-2">
            <?php if ($canManagePatients): ?>
                <button type="button" id="toggleDeletedPatients"
                        class="btn btn-outline-secondary">
                    View deleted patients
                </button>
            <?php endif; ?>
            <button type="button" id="exportPatientsExcel"
                    class="btn btn-outline-success" disabled>
                Export Excel
            </button>
            <button type="button" id="exportPatientsPdf"
                    class="btn btn-outline-danger" disabled>
                Export PDF
            </button>
        </div>
    </div>

    <div id="patientsAlert"
         class="alert d-none"
         role="alert"></div>

    <div class="card border-0 shadow-sm">

        <div class="card-body">

            <!-- Search and filters -->
            <div class="row g-3 mb-4">

                <div class="col-lg-4 col-md-6">
                    <label for="patientSearch" class="form-label">
                        Search patients
                    </label>

                    <input
                        type="search"
                        id="patientSearch"
                        class="form-control"
                        placeholder="Name, email or phone..."
                    >
                </div>

                <div class="col-lg-2 col-md-3">
                    <label for="patientStatusFilter" class="form-label">
                        Status
                    </label>

                    <select id="patientStatusFilter" class="form-select">
                        <option value="active" selected>Active</option>
                        <option value="inactive">Inactive</option>
                        <option value="deleted">Deleted</option>
                        <option value="all">All statuses</option>
                    </select>
                </div>

                <div class="col-lg-2 col-md-3">
                    <label for="patientSort" class="form-label">
                        Sort by
                    </label>

                    <select id="patientSort" class="form-select">
                        <option value="created_at">Registration date</option>
                        <option value="name">Name</option>
                        <option value="email">Email</option>
                        <option value="date_of_birth">Date of birth</option>
                        <option value="status">Status</option>
                    </select>
                </div>

                <div class="col-lg-2 col-md-3">
                    <label for="patientOrder" class="form-label">
                        Order
                    </label>

                    <select id="patientOrder" class="form-select">
                        <option value="desc">Descending</option>
                        <option value="asc">Ascending</option>
                    </select>
                </div>

            </div>

            <!-- Table information -->
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">

                <div class="d-flex align-items-center gap-2">
                    <label for="patientPerPage" class="small text-muted">
                        Show
                    </label>

                    <select id="patientPerPage"
                            class="form-select form-select-sm"
                            style="width: 75px;">
                        <option value="10" selected>10</option>
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>

                    <span class="small text-muted">entries</span>
                </div>

                <div id="patientRecordInfo"
                     class="small text-muted">
                    Loading patients...
                </div>

            </div>

            <!-- Patients table -->
            <div class="table-responsive">

                <table class="table table-hover align-middle">

                    <thead class="table-light">
                        <tr>
                            <th>Patient</th>
                            <th>Contact</th>
                            <th>Date of Birth</th>
                            <th>Gender</th>
                            <th>Status</th>
                            <th>Registered</th>
                            <?php if ($canManagePatients): ?>
                                <th>Actions</th>
                            <?php endif; ?>
                        </tr>
                    </thead>

                    <tbody id="patientsTableBody">

                        <tr>
                            <td colspan="<?= $canManagePatients ? 7 : 6 ?>"
                                class="text-center py-4 text-muted">
                                Loading patients...
                            </td>
                        </tr>

                    </tbody>

                </table>

            </div>

            <!-- Pagination -->
            <div class="d-flex flex-wrap justify-content-between align-items-center mt-3">

                <div id="patientPageInfo"
                     class="small text-muted">
                </div>

                <nav aria-label="Patient pagination">
                    <ul id="patientPagination"
                        class="pagination pagination-sm mb-0">
                    </ul>
                </nav>

            </div>

        </div>
    </div>

</div>

<?= $this->endSection() ?>


<?= $this->section('scripts') ?>


<script>
    window.MEDIASSIST_BASE_URL = <?= json_encode(rtrim(base_url(), '/')) ?>;
    window.MEDIASSIST_CAN_MANAGE_PATIENTS = <?= json_encode($canManagePatients) ?>;
</script>

<script src="<?= base_url('assets/js/pages/admin/patients.js') ?>"></script>

<?= $this->endSection() ?>