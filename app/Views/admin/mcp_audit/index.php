<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid py-4">
    <div class="mb-4">
        <h1 class="h4 mb-1">MCP Audit Dashboard</h1>
        <p class="text-muted mb-0">
            Review tool execution and authentication audit records.
        </p>
    </div>

    <div class="row g-3 mb-4" aria-label="Loaded page summary">
        <div class="col-6 col-xl">
            <div class="card h-100 border-0 shadow-sm">
                <div class="card-body">
                    <div class="small text-muted">Tool executions</div>
                    <div id="auditSummaryTotal" class="fs-4 fw-semibold"
                         aria-live="polite">—</div>
                    <div class="small text-muted">Current loaded page</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl">
            <div class="card h-100 border-0 shadow-sm">
                <div class="card-body">
                    <div class="small text-muted">Successful</div>
                    <div id="auditSummarySuccess" class="fs-4 fw-semibold"
                         aria-live="polite">—</div>
                    <div class="small text-muted">Current loaded page</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl">
            <div class="card h-100 border-0 shadow-sm">
                <div class="card-body">
                    <div class="small text-muted">Failed</div>
                    <div id="auditSummaryFailure" class="fs-4 fw-semibold"
                         aria-live="polite">—</div>
                    <div class="small text-muted">Current loaded page</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl">
            <div class="card h-100 border-0 shadow-sm">
                <div class="card-body">
                    <div class="small text-muted">Authentication failures</div>
                    <div id="auditSummaryAuthFailure" class="fs-4 fw-semibold"
                         aria-live="polite">—</div>
                    <div class="small text-muted">Current loaded auth page</div>
                </div>
            </div>
        </div>
        <div class="col-12 col-xl">
            <div class="card h-100 border-0 shadow-sm">
                <div class="card-body">
                    <div class="small text-muted">Average execution time</div>
                    <div id="auditSummaryDuration" class="fs-4 fw-semibold"
                         aria-live="polite">—</div>
                    <div class="small text-muted">Current loaded page</div>
                </div>
            </div>
        </div>
    </div>

    <ul class="nav nav-tabs mb-3" id="mcpAuditTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active"
                    id="toolLogsTab"
                    data-bs-toggle="tab"
                    data-bs-target="#toolLogsPanel"
                    type="button"
                    role="tab"
                    aria-controls="toolLogsPanel"
                    aria-selected="true">
                Tool Execution Logs
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link"
                    id="authLogsTab"
                    data-bs-toggle="tab"
                    data-bs-target="#authLogsPanel"
                    type="button"
                    role="tab"
                    aria-controls="authLogsPanel"
                    aria-selected="false">
                Authentication Logs
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <section class="tab-pane fade show active"
                 id="toolLogsPanel"
                 role="tabpanel"
                 aria-labelledby="toolLogsTab"
                 tabindex="0">
            <div id="toolLogsAlert"
                 class="alert alert-danger d-none"
                 role="alert"
                 aria-live="assertive">
                <span id="toolLogsError"></span>
                <button type="button"
                        id="toolLogsRetry"
                        class="btn btn-sm btn-outline-danger ms-2">
                    Retry
                </button>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <form id="toolLogsFilters" class="row g-3 mb-4">
                        <div class="col-sm-6 col-lg-3">
                            <label for="toolNameFilter" class="form-label">
                                Tool name
                            </label>
                            <input type="text"
                                   id="toolNameFilter"
                                   name="tool_name"
                                   class="form-control"
                                   maxlength="200"
                                   autocomplete="off">
                        </div>
                        <div class="col-sm-6 col-lg-2">
                            <label for="toolStatusFilter" class="form-label">
                                Execution status
                            </label>
                            <select id="toolStatusFilter"
                                    name="status"
                                    class="form-select">
                                <option value="">All statuses</option>
                                <option value="success">Success</option>
                                <option value="failure">Failure</option>
                            </select>
                        </div>
                        <div class="col-sm-6 col-lg-2">
                            <label for="toolUserFilter" class="form-label">
                                User ID
                            </label>
                            <input type="number"
                                   id="toolUserFilter"
                                   name="user_id"
                                   class="form-control"
                                   min="1"
                                   step="1"
                                   inputmode="numeric">
                        </div>
                        <div class="col-sm-6 col-lg-2">
                            <label for="toolErrorFilter" class="form-label">
                                Error category
                            </label>
                            <input type="text"
                                   id="toolErrorFilter"
                                   name="error_category"
                                   class="form-control"
                                   maxlength="200"
                                   autocomplete="off">
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label for="toolDateFrom" class="form-label">
                                Start date
                            </label>
                            <input type="date"
                                   id="toolDateFrom"
                                   name="date_from"
                                   class="form-control">
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label for="toolDateTo" class="form-label">
                                End date
                            </label>
                            <input type="date"
                                   id="toolDateTo"
                                   name="date_to"
                                   class="form-control">
                        </div>
                        <div class="col-12 d-flex flex-wrap gap-2">
                            <button type="submit"
                                    id="toolLogsApply"
                                    class="btn btn-primary">
                                Apply filters
                            </button>
                            <button type="reset"
                                    id="toolLogsReset"
                                    class="btn btn-outline-secondary">
                                Reset filters
                            </button>
                        </div>
                    </form>

                    <div class="d-flex flex-wrap justify-content-between
                                align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center gap-2">
                            <label for="toolLogsPerPage" class="small text-muted">
                                Rows per page
                            </label>
                            <select id="toolLogsPerPage"
                                    class="form-select form-select-sm"
                                    style="width: auto">
                                <option value="20" selected>20</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </select>
                        </div>
                        <div id="toolLogsRecordInfo"
                             class="small text-muted"
                             aria-live="polite"></div>
                    </div>

                    <div id="toolLogsLoading"
                         class="text-center text-muted py-5"
                         role="status"
                         aria-live="polite">
                        Loading tool execution logs…
                    </div>
                    <div id="toolLogsEmpty"
                         class="text-center text-muted py-5 d-none">
                        No tool execution logs match the selected filters.
                    </div>

                    <div id="toolLogsTableContainer"
                         class="table-responsive d-none">
                        <table class="table table-hover align-middle mb-0">
                            <caption class="visually-hidden">
                                MCP tool execution audit records
                            </caption>
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">ID</th>
                                    <th scope="col">User ID</th>
                                    <th scope="col">Tool name</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Error category</th>
                                    <th scope="col">Execution time</th>
                                    <th scope="col">Executed at (UTC)</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="toolLogsTable"></tbody>
                        </table>
                    </div>

                    <div class="d-flex flex-wrap justify-content-between
                                align-items-center gap-3 mt-3">
                        <div id="toolLogsPageInfo"
                             class="small text-muted"
                             aria-live="polite"></div>
                        <nav id="toolLogsPagination"
                             class="d-none"
                             aria-label="Tool execution log pages">
                            <ul class="pagination pagination-sm mb-0">
                                <li class="page-item">
                                    <button type="button"
                                            id="toolLogsPrevious"
                                            class="page-link">Previous</button>
                                </li>
                                <li class="page-item disabled">
                                    <span id="toolLogsPageLabel"
                                          class="page-link"></span>
                                </li>
                                <li class="page-item">
                                    <button type="button"
                                            id="toolLogsNext"
                                            class="page-link">Next</button>
                                </li>
                            </ul>
                        </nav>
                    </div>
                </div>
            </div>
        </section>

        <section class="tab-pane fade"
                 id="authLogsPanel"
                 role="tabpanel"
                 aria-labelledby="authLogsTab"
                 tabindex="0">
            <div id="authLogsAlert"
                 class="alert alert-danger d-none"
                 role="alert"
                 aria-live="assertive">
                <span id="authLogsError"></span>
                <button type="button"
                        id="authLogsRetry"
                        class="btn btn-sm btn-outline-danger ms-2">
                    Retry
                </button>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <form id="authLogsFilters" class="row g-3 mb-4">
                        <div class="col-sm-6 col-lg-3">
                            <label for="authStatusFilter" class="form-label">
                                Status
                            </label>
                            <select id="authStatusFilter"
                                    name="status"
                                    class="form-select">
                                <option value="">All statuses</option>
                                <option value="success">Success</option>
                                <option value="failure">Failure</option>
                            </select>
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label for="authErrorFilter" class="form-label">
                                Error category
                            </label>
                            <input type="text"
                                   id="authErrorFilter"
                                   name="error_category"
                                   class="form-control"
                                   maxlength="200"
                                   autocomplete="off">
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label for="authDateFrom" class="form-label">
                                Start date
                            </label>
                            <input type="date"
                                   id="authDateFrom"
                                   name="date_from"
                                   class="form-control">
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label for="authDateTo" class="form-label">
                                End date
                            </label>
                            <input type="date"
                                   id="authDateTo"
                                   name="date_to"
                                   class="form-control">
                        </div>
                        <div class="col-12 d-flex flex-wrap gap-2">
                            <button type="submit"
                                    id="authLogsApply"
                                    class="btn btn-primary">
                                Apply filters
                            </button>
                            <button type="reset"
                                    id="authLogsReset"
                                    class="btn btn-outline-secondary">
                                Reset filters
                            </button>
                        </div>
                    </form>

                    <div class="d-flex flex-wrap justify-content-between
                                align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center gap-2">
                            <label for="authLogsPerPage" class="small text-muted">
                                Rows per page
                            </label>
                            <select id="authLogsPerPage"
                                    class="form-select form-select-sm"
                                    style="width: auto">
                                <option value="20" selected>20</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </select>
                        </div>
                        <div id="authLogsRecordInfo"
                             class="small text-muted"
                             aria-live="polite"></div>
                    </div>

                    <div id="authLogsLoading"
                         class="text-center text-muted py-5"
                         role="status"
                         aria-live="polite">
                        Loading authentication logs…
                    </div>
                    <div id="authLogsEmpty"
                         class="text-center text-muted py-5 d-none">
                        No authentication logs match the selected filters.
                    </div>

                    <div id="authLogsTableContainer"
                         class="table-responsive d-none">
                        <table class="table table-hover align-middle mb-0">
                            <caption class="visually-hidden">
                                MCP authentication audit records
                            </caption>
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">ID</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Error category</th>
                                    <th scope="col">Timestamp (UTC)</th>
                                </tr>
                            </thead>
                            <tbody id="authLogsTable"></tbody>
                        </table>
                    </div>

                    <div class="d-flex flex-wrap justify-content-between
                                align-items-center gap-3 mt-3">
                        <div id="authLogsPageInfo"
                             class="small text-muted"
                             aria-live="polite"></div>
                        <nav id="authLogsPagination"
                             class="d-none"
                             aria-label="Authentication log pages">
                            <ul class="pagination pagination-sm mb-0">
                                <li class="page-item">
                                    <button type="button"
                                            id="authLogsPrevious"
                                            class="page-link">Previous</button>
                                </li>
                                <li class="page-item disabled">
                                    <span id="authLogsPageLabel"
                                          class="page-link"></span>
                                </li>
                                <li class="page-item">
                                    <button type="button"
                                            id="authLogsNext"
                                            class="page-link">Next</button>
                                </li>
                            </ul>
                        </nav>
                    </div>
                </div>
            </div>
        </section>
    </div>
</div>

<div class="modal fade"
     id="toolAuditDetailsModal"
     tabindex="-1"
     aria-labelledby="toolAuditDetailsTitle"
     aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="toolAuditDetailsTitle">
                    Tool execution details
                </h2>
                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <dl id="toolAuditDetailsFields"
                    class="row mb-4"></dl>
                <h3 class="h6">Arguments</h3>
                <pre id="toolAuditArguments"
                     class="bg-light border rounded p-3 text-break"
                     style="white-space: pre-wrap"></pre>
                <h3 class="h6 mt-4">Result summary</h3>
                <pre id="toolAuditResult"
                     class="bg-light border rounded p-3 text-break"
                     style="white-space: pre-wrap"></pre>
                <p class="small text-muted mb-0">
                    Credential, personal, and health-related values are masked
                    where their field names can be identified.
                </p>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/admin/mcp-audit.js') ?>"></script>
<?= $this->endSection() ?>
