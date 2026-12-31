(function () {
    'use strict';

    const pageSizeInput = document.getElementById(
        'adminConsultationsPerPage'
    );
    if (!pageSizeInput) {
        return;
    }

    const state = {
        page: 1,
        perPage: Number(pageSizeInput.value),
        search: '',
        status: ''
    };
    const statusLabels = {
        pending_payment: 'Partially booked — awaiting payment',
        pending: 'Pending',
        confirmed: 'Booked',
        rejected: 'Rejected',
        cancelled: 'Cancelled',
        completed: 'Completed',
        no_show: 'No show',
        expired: 'Expired',
        refunded: 'Refunded'
    };
    const statusVariants = {
        pending_payment: 'warning',
        pending: 'warning',
        confirmed: 'success',
        rejected: 'danger',
        cancelled: 'secondary',
        completed: 'primary',
        no_show: 'dark',
        expired: 'secondary',
        refunded: 'info'
    };
    const loading = document.getElementById('adminConsultationsLoading');
    const empty = document.getElementById('adminConsultationsEmpty');
    const alert = document.getElementById('adminConsultationsAlert');
    const tableContainer = document.getElementById(
        'adminConsultationsTableContainer'
    );
    const table = document.getElementById('adminConsultationsTable');
    const pagination = document.getElementById(
        'adminConsultationsPagination'
    );

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, character => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        })[character]);
    }

    function parseAppointmentDate(value) {
        if (!value) {
            return null;
        }

        let normalized = String(value).trim();
        if (/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test(normalized)) {
            normalized = normalized.replace(' ', 'T') + 'Z';
        }

        const date = new Date(normalized);
        return Number.isNaN(date.getTime()) ? null : date;
    }

    function formatDate(value, timezone, options) {
        const date = parseAppointmentDate(value);
        if (!date) {
            return '—';
        }

        return new Intl.DateTimeFormat('en-IN', {
            ...options,
            timeZone: timezone || 'UTC'
        }).format(date);
    }

    function formatFee(value) {
        if (value === null || value === undefined || value === '') {
            return '—';
        }

        const fee = Number(value);
        if (!Number.isFinite(fee)) {
            return '—';
        }

        return new Intl.NumberFormat('en-IN', {
            style: 'currency',
            currency: 'INR',
            maximumFractionDigits: 2
        }).format(fee);
    }

    function renderStatus(status) {
        const normalizedStatus = String(status || 'unknown');
        const label = statusLabels[normalizedStatus] || normalizedStatus
            .replace(/_/g, ' ')
            .replace(/\b\w/g, character => character.toUpperCase());
        const variant = statusVariants[normalizedStatus] || 'secondary';

        return `<span class="badge text-bg-${variant}">${escapeHtml(label)}</span>`;
    }

    function renderAppointment(appointment) {
        const timezone = appointment.timezone || 'UTC';
        const date = formatDate(appointment.scheduled_start_at, timezone, {
            day: '2-digit',
            month: 'short',
            year: 'numeric'
        });
        const startTime = formatDate(
            appointment.scheduled_start_at,
            timezone,
            {
                hour: 'numeric',
                minute: '2-digit',
                hour12: true
            }
        );
        const endTime = formatDate(
            appointment.scheduled_end_at,
            timezone,
            {
                hour: 'numeric',
                minute: '2-digit',
                hour12: true
            }
        );
        const mode = appointment.consultation_mode === 'video'
            ? 'Video'
            : appointment.consultation_mode === 'in_person'
                ? 'In person'
                : '—';

        return `
            <tr>
                <td class="fw-semibold">
                    ${escapeHtml(appointment.appointment_number || '—')}
                </td>
                <td>
                    <div class="fw-semibold">
                        ${escapeHtml(appointment.patient_name || 'Patient')}
                    </div>
                    <div class="small text-muted">
                        ${escapeHtml(appointment.patient_email || '')}
                    </div>
                </td>
                <td>
                    <div class="fw-semibold">
                        ${escapeHtml(appointment.doctor_name || 'Doctor')}
                    </div>
                    <div class="small text-muted">
                        ${escapeHtml(appointment.doctor_qualification || '')}
                    </div>
                </td>
                <td>
                    <div>${escapeHtml(date)}</div>
                    <div class="small text-muted">
                        ${escapeHtml(`${startTime} – ${endTime}`)}
                    </div>
                </td>
                <td>${escapeHtml(mode)}</td>
                <td>${escapeHtml(formatFee(appointment.consultation_fee))}</td>
                <td>${renderStatus(appointment.status)}</td>
            </tr>
        `;
    }

    function renderResults(response) {
        if (
            !Array.isArray(response.data)
            || !response.meta?.pagination
        ) {
            throw new Error('Invalid consultations response.');
        }

        const { current_page: currentPage, per_page: perPage, total, total_pages: totalPages } =
            response.meta.pagination;
        const normalizedTotal = Number(total);
        const normalizedPage = Number(currentPage);
        const normalizedPerPage = Number(perPage);
        const normalizedTotalPages = Number(totalPages);
        if (
            !Number.isInteger(normalizedTotal)
            || !Number.isInteger(normalizedPage)
            || !Number.isInteger(normalizedPerPage)
            || !Number.isInteger(normalizedTotalPages)
        ) {
            throw new Error('Invalid consultations pagination response.');
        }

        state.page = normalizedPage;
        state.perPage = normalizedPerPage;
        loading.classList.add('d-none');
        alert.classList.add('d-none');

        if (response.data.length === 0) {
            table.replaceChildren();
            tableContainer.classList.add('d-none');
            pagination.classList.add('d-none');
            empty.classList.remove('d-none');
            document.getElementById(
                'adminConsultationsRecordInfo'
            ).textContent = `Showing 0 of ${normalizedTotal} consultations`;
            return;
        }

        empty.classList.add('d-none');
        table.innerHTML = response.data.map(renderAppointment).join('');
        tableContainer.classList.remove('d-none');

        const firstResult = (state.page - 1) * state.perPage + 1;
        const lastResult = Math.min(
            state.page * state.perPage,
            normalizedTotal
        );
        document.getElementById(
            'adminConsultationsRecordInfo'
        ).textContent =
            `Showing ${firstResult}-${lastResult} of ${normalizedTotal} consultations`;

        const pageCount = Math.max(1, normalizedTotalPages);
        document.getElementById(
            'adminConsultationsPageInfo'
        ).textContent = `Page ${state.page} of ${pageCount}`;
        document.getElementById(
            'adminConsultationsPrevious'
        ).disabled = state.page <= 1;
        document.getElementById(
            'adminConsultationsNext'
        ).disabled = state.page >= pageCount;
        pagination.classList.toggle('d-none', pageCount <= 1);
    }

    async function loadConsultations() {
        loading.classList.remove('d-none');
        empty.classList.add('d-none');
        alert.classList.add('d-none');
        tableContainer.classList.add('d-none');
        pagination.classList.add('d-none');
        document.getElementById(
            'adminConsultationsRecordInfo'
        ).textContent = 'Loading consultations...';

        const params = new URLSearchParams({
            page: String(state.page),
            perPage: String(state.perPage)
        });
        if (state.search) {
            params.set('search', state.search);
        }
        if (state.status) {
            params.set('status', state.status);
        }

        try {
            const response = await MediAssistAPI.request(
                `/appointments/admin?${params.toString()}`
            );
            if (!response.success) {
                throw new Error(
                    response.message || 'Unable to load consultations.'
                );
            }

            renderResults(response);
        } catch (error) {
            loading.classList.add('d-none');
            document.getElementById(
                'adminConsultationsRecordInfo'
            ).textContent = '';

            if (error.status === 401) {
                window.location.replace('/login');
                return;
            }

            alert.textContent = error.status === 403
                ? 'Administrator access is required to view consultations.'
                : error.message || 'Unable to load consultations.';
            alert.classList.remove('d-none');
            console.error('Unable to load admin consultations.', error);
        }
    }

    function initialize() {
        let searchTimeout;

        document.getElementById(
            'adminConsultationsSearch'
        ).addEventListener('input', event => {
            state.search = event.currentTarget.value.trim();
            state.page = 1;
            window.clearTimeout(searchTimeout);
            searchTimeout = window.setTimeout(loadConsultations, 250);
        });
        document.getElementById(
            'adminConsultationsStatus'
        ).addEventListener('change', event => {
            state.status = event.currentTarget.value;
            state.page = 1;
            void loadConsultations();
        });
        pageSizeInput.addEventListener('change', () => {
            state.perPage = Number(pageSizeInput.value);
            state.page = 1;
            void loadConsultations();
        });
        document.getElementById(
            'adminConsultationsPrevious'
        ).addEventListener('click', () => {
            if (state.page > 1) {
                state.page--;
                void loadConsultations();
            }
        });
        document.getElementById(
            'adminConsultationsNext'
        ).addEventListener('click', () => {
            state.page++;
            void loadConsultations();
        });

        void loadConsultations();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize, {
            once: true
        });
    } else {
        initialize();
    }
})();
