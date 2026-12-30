(function ($) {
    'use strict';

    const state = {
        page: 1,
        perPage: 10,
        search: '',
        status: 'active',
        sort: 'created_at',
        order: 'desc',
        totalPages: 0,
        requestId: 0
    };

    const canManagePatients =
        window.MEDIASSIST_CAN_MANAGE_PATIENTS === true;
    const patientTableColumnCount = canManagePatients ? 7 : 6;

    let searchTimer = null;
    let lastNonDeletedStatus = 'active';

    /**
     * Escape HTML before inserting API data into the page.
     */
    function escapeHtml(value) {
        return $('<div>').text(value ?? '').html();
    }

    /**
     * Display page alerts.
     */
    function showPatientsAlert(message, type = 'danger') {
        $('#patientsAlert')
            .removeClass('d-none alert-danger alert-success alert-warning')
            .addClass(`alert-${type}`)
            .text(message)
            .show();
    }

    function hidePatientsAlert() {
        $('#patientsAlert')
            .addClass('d-none')
            .text('');
    }

    function setPatientExportAvailability(hasRows) {
        $('#exportPatientsExcel, #exportPatientsPdf')
            .prop('disabled', !hasRows);
    }

    /**
     * Format dates for display.
     */
    function formatDate(value) {
        if (!value) {
            return '—';
        }

        const date = new Date(value);

        if (Number.isNaN(date.getTime())) {
            return escapeHtml(value);
        }

        return date.toLocaleDateString('en-IN', {
            day: '2-digit',
            month: 'short',
            year: 'numeric'
        });
    }

    /**
     * Format account status.
     */
    function renderStatus(patient) {
        if (patient.deleted_at) {
            return '<span class="badge text-bg-danger">Deleted</span>';
        }

        const status = String(patient.status || 'unknown').toLowerCase();

        const badgeClass = {
            active: 'success',
            inactive: 'secondary'
        }[status] || 'warning';

        return `
            <span class="badge text-bg-${badgeClass}">
                ${escapeHtml(status.charAt(0).toUpperCase() + status.slice(1))}
            </span>
        `;
    }

    /**
     * Render patient profile image or initials.
     */
    function renderPatientImage(patient) {
        const name = String(patient.name || 'Patient');
        const initials = name
            .trim()
            .split(/\s+/)
            .slice(0, 2)
            .map(part => part.charAt(0).toUpperCase())
            .join('');

        if (patient.profile_picture) {
            return `
                <span class="position-relative d-inline-flex me-2"
                      style="width:40px;height:40px;">
                    <img
                        src="/api/v1/patients/${encodeURIComponent(patient.user_id)}/picture"
                        alt="${escapeHtml(name)}"
                        class="rounded-circle"
                        width="40"
                        height="40"
                        style="object-fit: cover;"
                        onerror="this.style.display='none';this.nextElementSibling.style.display='inline-flex';"
                    >
                    <span
                        class="rounded-circle bg-light border align-items-center
                               justify-content-center"
                        style="display:none;width:40px;height:40px;"
                        aria-hidden="true"
                    >
                        <span class="small fw-semibold">
                            ${escapeHtml(initials || 'P')}
                        </span>
                    </span>
                </span>
            `;
        }

        return `
            <span
                class="rounded-circle bg-light border d-inline-flex
                       align-items-center justify-content-center me-2"
                style="width:40px;height:40px;"
            >
                <span class="small fw-semibold">
                    ${escapeHtml(initials || 'P')}
                </span>
            </span>
        `;
    }

    /**
     * Render one patient row.
     */
    function renderPatientRow(patient) {
        return `
            <tr>
                <td>
                    <div class="d-flex align-items-center">
                        ${renderPatientImage(patient)}
                        <div>
                            <div class="fw-semibold">
                                ${escapeHtml(patient.name || '—')}
                            </div>
                            <div class="small text-muted">
                                ID: ${escapeHtml(patient.user_id)}
                            </div>
                        </div>
                    </div>
                </td>

                <td>
                    <div>${escapeHtml(patient.email || '—')}</div>
                    <div class="small text-muted">
                        ${escapeHtml(patient.phone || '—')}
                    </div>
                </td>

                <td>${formatDate(patient.date_of_birth)}</td>

                <td>
                    ${escapeHtml(patient.gender || '—')}
                </td>

                <td>${renderStatus(patient)}</td>

                <td>${formatDate(patient.created_at)}</td>

                ${canManagePatients
                    ? `<td>${renderPatientActions(patient)}</td>`
                    : ''}
            </tr>
        `;
    }

    function renderPatientActions(patient) {
        const isDeleted = Boolean(patient.deleted_at);
        const roles = String(patient.roles || '')
            .split(',')
            .map(role => role.trim().toLowerCase())
            .filter(Boolean);
        const hasOtherRoles = roles.some(role => role !== 'patient');
        const action = isDeleted ? 'restore' : 'delete';
        const label = isDeleted ? 'Restore' : 'Delete';
        const buttonClass = isDeleted
            ? 'btn-outline-success'
            : 'btn-outline-danger';
        const title = hasOtherRoles
            ? 'Accounts with other roles cannot be managed from this list.'
            : label;

        return `
            <button
                type="button"
                class="btn btn-sm ${buttonClass}"
                data-patient-action="${action}"
                data-user-id="${escapeHtml(patient.user_id)}"
                data-patient-name="${escapeHtml(patient.name || 'this patient')}"
                title="${escapeHtml(title)}"
                ${hasOtherRoles ? 'disabled' : ''}
            >
                ${label}
            </button>
        `;
    }

    /**
     * Render loading state.
     */
    function renderLoading() {
        $('#patientsTableBody').html(`
            <tr>
                <td colspan="${patientTableColumnCount}" class="text-center py-4 text-muted">
                    Loading patients...
                </td>
            </tr>
        `);
    }

    /**
     * Render empty state.
     */
    function renderEmpty() {
        const emptyMessage = state.status === 'deleted'
            ? 'No deleted patients found.'
            : 'No patients found.';

        $('#patientsTableBody').html(`
            <tr>
                <td colspan="${patientTableColumnCount}" class="text-center py-4 text-muted">
                    ${emptyMessage}
                </td>
            </tr>
        `);

        $('#patientPagination').empty();
        $('#patientRecordInfo').text('Showing 0 records');
        $('#patientPageInfo').text('Page 0 of 0');
    }

    /**
     * Render pagination controls.
     */
    function renderPagination(meta) {
        const pagination = meta.pagination || {};

        const currentPage = Number(pagination.current_page || 1);
        const totalPages = Number(pagination.total_pages || 0);

        state.totalPages = totalPages;

        $('#patientPageInfo').text(
            totalPages > 0
                ? `Page ${currentPage} of ${totalPages}`
                : 'Page 0 of 0'
        );

        const $pagination = $('#patientPagination');
        $pagination.empty();

        if (totalPages <= 1) {
            return;
        }

        function addPage(label, page, disabled = false, active = false) {
            const $item = $('<li>', {
                class: `page-item${disabled ? ' disabled' : ''}${active ? ' active' : ''}`
            });

            const $button = $('<button>', {
                type: 'button',
                class: 'page-link',
                text: label
            });

            if (!disabled && !active) {
                $button.attr('data-page', page);
            }

            $item.append($button);
            $pagination.append($item);
        }

        addPage('Previous', currentPage - 1, currentPage <= 1);

        const startPage = Math.max(1, currentPage - 2);
        const endPage = Math.min(totalPages, currentPage + 2);

        for (let page = startPage; page <= endPage; page++) {
            addPage(
                String(page),
                page,
                false,
                page === currentPage
            );
        }

        addPage('Next', currentPage + 1, currentPage >= totalPages);
    }

    /**
     * Load patient records from the API.
     */
    async function loadPatients() {
        const requestId = ++state.requestId;

        hidePatientsAlert();
        setPatientExportAvailability(false);
        renderLoading();

        const params = new URLSearchParams({
            page: state.page,
            perPage: state.perPage,
            search: state.search,
            status: state.status,
            sort: state.sort,
            order: state.order
        });

        try {
            const result = await MediAssistAPI.request(
                `/patients?${params.toString()}`
            );

            // Ignore older responses if a newer request has started.
            if (requestId !== state.requestId) {
                return;
            }

            const patients = Array.isArray(result.data)
                ? result.data
                : [];

            const meta = result.meta || {};
            const total = Number(meta.recordsFiltered || 0);
            const totalRecords = Number(meta.recordsTotal || 0);
            setPatientExportAvailability(total > 0);

            if (patients.length === 0) {
                renderEmpty();
                return;
            }

            $('#patientsTableBody').html(
                patients.map(renderPatientRow).join('')
            );

            const start = ((state.page - 1) * state.perPage) + 1;
            const end = Math.min(start + patients.length - 1, total);

            $('#patientRecordInfo').text(
                `Showing ${start} to ${end} of ${total} filtered records (${totalRecords} total)`
            );

            renderPagination(meta);

        } catch (error) {
            if (requestId !== state.requestId) {
                return;
            }

            $('#patientsTableBody').html(`
                <tr>
                    <td colspan="${patientTableColumnCount}" class="text-center py-4 text-danger">
                        Unable to load patients.
                    </td>
                </tr>
            `);

            $('#patientPagination').empty();
            $('#patientRecordInfo').text('');

            if (error.status === 401) {
                showPatientsAlert(
                    'Your session has expired. Please sign in again.'
                );
            } else if (error.status === 403) {
                showPatientsAlert(
                    'You do not have permission to view patient records.'
                );
            } else {
                showPatientsAlert(
                    error.message || 'Unable to load patients.'
                );
            }
        }
    }

    function exportPatients(format) {
        const params = new URLSearchParams({
            search: $('#patientSearch').val().trim(),
            status: $('#patientStatusFilter').val(),
            sort: $('#patientSort').val(),
            order: $('#patientOrder').val()
        });

        window.location.assign(
            `${MediAssistAPI.baseURL}/patients/export/${format}?${params.toString()}`
        );
    }

    function updateDeletedPatientsToggle() {
        $('#toggleDeletedPatients').text(
            state.status === 'deleted'
                ? 'View active patients'
                : 'View deleted patients'
        );
    }

    /**
     * Initialize event handlers.
     */
    function initializePatientsPage() {

        if (canManagePatients) {
            updateDeletedPatientsToggle();

            $('#toggleDeletedPatients').on('click', function () {
                if (state.status === 'deleted') {
                    state.status = lastNonDeletedStatus;
                } else {
                    lastNonDeletedStatus = state.status;
                    state.status = 'deleted';
                }
                $('#patientStatusFilter').val(state.status);
                state.page = 1;
                updateDeletedPatientsToggle();
                loadPatients();
            });
        }

        if (canManagePatients) {
            $('#patientsTableBody').on(
                'click',
                '[data-patient-action]',
                async function () {
                    const $button = $(this);
                    const action = $button.attr('data-patient-action');
                    const userId = $button.attr('data-user-id');
                    const patientName = $button.attr('data-patient-name');

                    if (
                        action === 'delete' &&
                        !window.confirm(
                            `Soft-delete ${patientName}? You can restore this patient later.`
                        )
                    ) {
                        return;
                    }

                    const isRestore = action === 'restore';
                    const endpoint = `/patients/${encodeURIComponent(userId)}${isRestore ? '/restore' : ''}`;

                    $button.prop('disabled', true);

                    try {
                        await MediAssistAPI.request(endpoint, {
                            method: isRestore ? 'PATCH' : 'DELETE'
                        });

                        state.page = 1;
                        await loadPatients();
                    } catch (error) {
                        $button.prop('disabled', false);
                        showPatientsAlert(
                            error.message || `Unable to ${isRestore ? 'restore' : 'delete'} patient.`
                        );
                    }
                }
            );
        }

        $('#exportPatientsExcel').on('click', function () {
            exportPatients('excel');
        });

        $('#exportPatientsPdf').on('click', function () {
            exportPatients('pdf');
        });

        // Search with debounce.
        $('#patientSearch').on('input', function () {
            clearTimeout(searchTimer);
            setPatientExportAvailability(false);

            const searchValue = $(this).val().trim();

            searchTimer = setTimeout(function () {
                state.search = searchValue;
                state.page = 1;

                loadPatients();
            }, 400);
        });

        // Status filter.
        $('#patientStatusFilter').on('change', function () {
            state.status = $(this).val();
            if (state.status !== 'deleted') {
                lastNonDeletedStatus = state.status;
            }
            state.page = 1;
            updateDeletedPatientsToggle();

            loadPatients();
        });

        // Sorting.
        $('#patientSort, #patientOrder').on('change', function () {
            state.sort = $('#patientSort').val();
            state.order = $('#patientOrder').val();
            state.page = 1;

            loadPatients();
        });

        // Page size.
        $('#patientPerPage').on('change', function () {
            state.perPage = Number($(this).val());
            state.page = 1;

            loadPatients();
        });

        // Pagination.
        $('#patientPagination').on(
            'click',
            '[data-page]',
            function () {
                const page = Number($(this).attr('data-page'));

                if (
                    page < 1 ||
                    page > state.totalPages ||
                    page === state.page
                ) {
                    return;
                }

                state.page = page;
                loadPatients();
            }
        );

        // Initial listing.
        loadPatients();
    }

    $(document).ready(function () {
        initializePatientsPage();
    });

})(jQuery);