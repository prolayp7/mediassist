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

    let searchTimer = null;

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
            </tr>
        `;
    }

    /**
     * Render loading state.
     */
    function renderLoading() {
        $('#patientsTableBody').html(`
            <tr>
                <td colspan="6" class="text-center py-4 text-muted">
                    Loading patients...
                </td>
            </tr>
        `);
    }

    /**
     * Render empty state.
     */
    function renderEmpty() {
        $('#patientsTableBody').html(`
            <tr>
                <td colspan="6" class="text-center py-4 text-muted">
                    No patients found.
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
                    <td colspan="6" class="text-center py-4 text-danger">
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

    /**
     * Initialize event handlers.
     */
    function initializePatientsPage() {

        $('#exportPatientsExcel').on('click', function () {
            exportPatients('excel');
        });

        $('#exportPatientsPdf').on('click', function () {
            exportPatients('pdf');
        });

        // Search with debounce.
        $('#patientSearch').on('input', function () {
            clearTimeout(searchTimer);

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
            state.page = 1;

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