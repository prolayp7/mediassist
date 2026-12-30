<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h4 class="mb-1">Doctor Management</h4>
            <p class="text-muted mb-0">View and manage registered doctors.</p>
        </div>
        <div class="d-flex gap-2">
            <?php if ($canManageDoctors): ?>
                <button type="button" id="toggleDeletedDoctors"
                        class="btn btn-outline-secondary">
                    View deleted doctors
                </button>
            <?php endif; ?>
            <button type="button" id="exportDoctorsExcel"
                    class="btn btn-outline-success" disabled>
                Export Excel
            </button>
            <button type="button" id="exportDoctorsPdf"
                    class="btn btn-outline-danger" disabled>
                Export PDF
            </button>
        </div>
    </div>

    <div id="doctorsAlert" class="alert d-none" role="alert"></div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="row g-3 mb-4">
                <div class="col-lg-4 col-md-6">
                    <label for="doctorSearch" class="form-label">Search doctors</label>
                    <input type="search" id="doctorSearch" class="form-control"
                           placeholder="Name, email, phone, registration or qualification...">
                </div>

                <div class="col-lg-2 col-md-3">
                    <label for="doctorStatusFilter" class="form-label">Account status</label>
                    <select id="doctorStatusFilter" class="form-select">
                        <option value="active" selected>Active</option>
                        <option value="inactive">Inactive</option>
                        <option value="deleted">Deleted</option>
                        <option value="all">All statuses</option>
                    </select>
                </div>

                <div class="col-lg-2 col-md-3">
                    <label for="doctorVerificationFilter" class="form-label">Verification</label>
                    <select id="doctorVerificationFilter" class="form-select">
                        <option value="all" selected>All</option>
                        <option value="pending">Pending</option>
                        <option value="verified">Verified</option>
                        <option value="rejected">Rejected</option>
                    </select>
                </div>

                <div class="col-lg-2 col-md-3">
                    <label for="doctorSort" class="form-label">Sort by</label>
                    <select id="doctorSort" class="form-select">
                        <option value="created_at">Registration date</option>
                        <option value="name">Name</option>
                        <option value="email">Email</option>
                        <option value="experience_years">Experience</option>
                        <option value="consultation_fee">Consultation fee</option>
                        <option value="verification_status">Verification</option>
                        <option value="status">Account status</option>
                    </select>
                </div>

                <div class="col-lg-2 col-md-3">
                    <label for="doctorOrder" class="form-label">Order</label>
                    <select id="doctorOrder" class="form-select">
                        <option value="desc">Descending</option>
                        <option value="asc">Ascending</option>
                    </select>
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                <div class="d-flex align-items-center gap-2">
                    <label for="doctorPerPage" class="small text-muted">Show</label>
                    <select id="doctorPerPage" class="form-select form-select-sm"
                            style="width: 75px;">
                        <option value="10" selected>10</option>
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>
                    <span class="small text-muted">entries</span>
                </div>
                <div id="doctorRecordInfo" class="small text-muted">Loading doctors...</div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Doctor</th>
                            <th>Contact</th>
                            <th>Specializations</th>
                            <th>Qualification</th>
                            <th>Experience</th>
                            <th>Fee</th>
                            <th>Verification</th>
                            <th>Status</th>
                            <th>Registered</th>
                            <?php if ($canManageDoctors): ?>
                                <th>Actions</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="doctorsTableBody">
                        <tr>
                            <td colspan="<?= $canManageDoctors ? 10 : 9 ?>"
                                class="text-center py-4 text-muted">
                                Loading doctors...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center mt-3">
                <div id="doctorPageInfo" class="small text-muted"></div>
                <nav aria-label="Doctor pagination">
                    <ul id="doctorPagination" class="pagination pagination-sm mb-0"></ul>
                </nav>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
    window.MEDIASSIST_BASE_URL = <?= json_encode(rtrim(base_url(), '/')) ?>;
    window.MEDIASSIST_CAN_MANAGE_DOCTORS = <?= json_encode($canManageDoctors) ?>;
</script>
<script src="<?= base_url('assets/js/pages/admin/doctors.js') ?>"></script>
<?= $this->endSection() ?>
