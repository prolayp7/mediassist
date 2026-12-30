<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h4 class="mb-1">Find a Doctor</h4>
            <p class="text-muted mb-0">
                Browse active, verified doctors and their specialties.
            </p>
        </div>
    </div>

    <div id="doctorDirectoryAlert" class="alert d-none" role="alert"></div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="row g-3 align-items-end mb-4">
                <div class="col-xl-5 col-lg-4 col-md-12">
                    <label for="doctorDirectorySearch" class="form-label">
                        Search doctors
                    </label>
                    <input type="search" id="doctorDirectorySearch"
                           class="form-control"
                           placeholder="Name, qualification or biography">
                </div>
                <div class="col-xl-3 col-lg-3 col-md-6">
                    <label for="doctorDirectorySpecialization" class="form-label">
                        Specialization / department
                    </label>
                    <select id="doctorDirectorySpecialization" class="form-select">
                        <option value="">All specialties</option>
                    </select>
                </div>
                <div class="col-xl-2 col-lg-3 col-md-6">
                    <label for="doctorDirectorySort" class="form-label">
                        Sort by
                    </label>
                    <select id="doctorDirectorySort" class="form-select">
                        <option value="name">Name</option>
                        <option value="experience_years">Experience</option>
                        <option value="consultation_fee">Consultation fee</option>
                        <option value="qualification">Qualification</option>
                    </select>
                </div>
                <div class="col-xl-2 col-lg-2 col-md-6">
                    <label for="doctorDirectoryOrder" class="form-label">
                        Order
                    </label>
                    <select id="doctorDirectoryOrder" class="form-select">
                        <option value="asc">Ascending</option>
                        <option value="desc">Descending</option>
                    </select>
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                <div class="d-flex align-items-center gap-2">
                    <label for="doctorDirectoryPerPage" class="small text-muted">
                        Show
                    </label>
                    <select id="doctorDirectoryPerPage"
                            class="form-select form-select-sm"
                            style="width: 80px;">
                        <option value="12" selected>12</option>
                        <option value="24">24</option>
                        <option value="48">48</option>
                    </select>
                    <span class="small text-muted">doctors</span>
                </div>
                <div id="doctorDirectoryRecordInfo" class="small text-muted">
                    Loading doctors...
                </div>
            </div>

            <div id="doctorDirectoryCards" class="row g-3">
                <div class="col-12 text-center text-muted py-5">
                    Loading doctors...
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center mt-4">
                <div id="doctorDirectoryPageInfo" class="small text-muted"></div>
                <nav aria-label="Doctor directory pagination">
                    <ul id="doctorDirectoryPagination"
                        class="pagination pagination-sm mb-0"></ul>
                </nav>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/doctors.js') ?>"></script>
<?= $this->endSection() ?>
