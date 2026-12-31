(function () {
    'use strict';

    const pageSizeInput = document.getElementById(
        'doctorConsultationsPerPage'
    );
    if (!pageSizeInput) {
        return;
    }

    const state = {
        appointments: [],
        page: 1,
        perPage: Number(pageSizeInput.value),
        search: '',
        status: ''
    };
    const statusLabels = {
        pending_payment: 'Awaiting payment',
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
    const loading = document.getElementById('doctorConsultationsLoading');
    const error = document.getElementById('doctorConsultationsError');
    const empty = document.getElementById('doctorConsultationsEmpty');
    const tableContainer = document.getElementById(
        'doctorConsultationsTableContainer'
    );
    const table = document.getElementById('doctorConsultationsTable');
    const pagination = document.getElementById(
        'doctorConsultationsPagination'
    );
    const detailsModalElement = document.getElementById(
        'doctorConsultationDetailsModal'
    );
    const detailsModal =
        bootstrap.Modal.getOrCreateInstance(detailsModalElement);
    const detailsLoading = document.getElementById(
        'doctorConsultationDetailsLoading'
    );
    const detailsError = document.getElementById(
        'doctorConsultationDetailsError'
    );
    const detailsContent = document.getElementById(
        'doctorConsultationDetailsContent'
    );
    let detailsRequestId = 0;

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
                <td>${escapeHtml(appointment.patient_name || 'Patient')}</td>
                <td>
                    <div>${escapeHtml(date)}</div>
                    <div class="small text-muted">
                        ${escapeHtml(`${startTime} – ${endTime}`)}
                    </div>
                </td>
                <td>${escapeHtml(mode)}</td>
                <td>${escapeHtml(formatFee(appointment.consultation_fee))}</td>
                <td>${renderStatus(appointment.status)}</td>
                <td>
                    <button type="button"
                            class="btn btn-sm btn-outline-primary"
                            data-appointment-details
                            data-appointment-id="${escapeHtml(appointment.id)}">
                        View details
                    </button>
                </td>
            </tr>
        `;
    }

    function setDetailText(id, value) {
        const element = document.getElementById(id);
        element.textContent = value === null || value === undefined || value === ''
            ? '—'
            : String(value);
    }

    function formatPatientDate(value) {
        if (!value) {
            return '—';
        }

        const date = new Date(`${String(value).slice(0, 10)}T00:00:00`);
        if (Number.isNaN(date.getTime())) {
            return '—';
        }

        return new Intl.DateTimeFormat('en-IN', {
            day: '2-digit',
            month: 'short',
            year: 'numeric'
        }).format(date);
    }

    function populateAppointmentDetails(appointment) {
        const patient = appointment.patient || {};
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
        const emergencyContact = [
            patient.emergency_contact_name,
            patient.emergency_contact_phone
        ].filter(Boolean).join(' · ');
        const gender = patient.gender
            ? String(patient.gender)
                .replace(/_/g, ' ')
                .replace(/\b\w/g, character => character.toUpperCase())
            : '—';

        setDetailText(
            'detailAppointmentNumber',
            appointment.appointment_number
        );
        document.getElementById('detailAppointmentStatus').innerHTML =
            renderStatus(appointment.status);
        setDetailText(
            'detailAppointmentTime',
            `${date} · ${startTime} – ${endTime} (${timezone})`
        );
        setDetailText('detailConsultationMode', mode);
        setDetailText(
            'detailConsultationFee',
            formatFee(appointment.consultation_fee)
        );
        setDetailText('detailReasonForVisit', appointment.reason_for_visit);
        setDetailText(
            'detailCancellationReason',
            appointment.cancellation_reason
        );
        setDetailText('detailPatientName', patient.name);
        setDetailText('detailPatientEmail', patient.email);
        setDetailText('detailPatientPhone', patient.phone);
        setDetailText(
            'detailPatientDateOfBirth',
            formatPatientDate(patient.date_of_birth)
        );
        setDetailText('detailPatientGender', gender);
        setDetailText('detailPatientEmergencyContact', emergencyContact);
    }

    async function showAppointmentDetails(appointmentId) {
        const requestId = ++detailsRequestId;
        detailsLoading.classList.remove('d-none');
        detailsError.classList.add('d-none');
        detailsContent.classList.add('d-none');
        detailsModal.show();

        try {
            const response = await MediAssistAPI.request(
                `/appointments/${encodeURIComponent(appointmentId)}`
            );

            if (!response.success || !response.data) {
                throw new Error(
                    response.message || 'Unable to load consultation details.'
                );
            }

            if (requestId !== detailsRequestId) {
                return;
            }

            populateAppointmentDetails(response.data);
            detailsLoading.classList.add('d-none');
            detailsContent.classList.remove('d-none');
        } catch (requestError) {
            if (requestId !== detailsRequestId) {
                return;
            }

            detailsLoading.classList.add('d-none');
            if (requestError.status === 401) {
                window.location.replace('/login');
                return;
            }

            detailsError.textContent = requestError.status === 403
                ? 'You are not authorized to view this consultation.'
                : requestError.status === 404
                    ? 'This consultation could not be found.'
                    : requestError.message
                        || 'Unable to load consultation details.';
            detailsError.classList.remove('d-none');
            console.error(
                'Unable to load consultation details.',
                requestError
            );
        }
    }

    function render() {
        const filteredAppointments = state.appointments.filter(appointment => {
            return (!state.status || appointment.status === state.status)
                && (
                    !state.search
                    || `${appointment.appointment_number || ''} ${
                        appointment.patient_name || ''
                    }`.toLowerCase().includes(state.search)
                );
        });
        const pageCount = Math.max(
            1,
            Math.ceil(filteredAppointments.length / state.perPage)
        );
        state.page = Math.min(state.page, pageCount);

        const start = (state.page - 1) * state.perPage;
        const pageAppointments = filteredAppointments.slice(
            start,
            start + state.perPage
        );

        loading.classList.add('d-none');
        error.classList.add('d-none');

        if (filteredAppointments.length === 0) {
            table.replaceChildren();
            tableContainer.classList.add('d-none');
            pagination.classList.add('d-none');
            document.getElementById(
                'doctorConsultationsEmptyMessage'
            ).textContent = state.appointments.length === 0
                ? 'You do not have any consultations yet.'
                : 'No consultations match the selected filters.';
            empty.classList.remove('d-none');
            document.getElementById(
                'doctorConsultationsCount'
            ).textContent = 'Showing 0 consultations';
            return;
        }

        empty.classList.add('d-none');
        table.innerHTML = pageAppointments.map(renderAppointment).join('');
        tableContainer.classList.remove('d-none');

        const firstResult = start + 1;
        const lastResult = Math.min(
            start + state.perPage,
            filteredAppointments.length
        );
        document.getElementById(
            'doctorConsultationsCount'
        ).textContent =
            `Showing ${firstResult}-${lastResult} of ${filteredAppointments.length} consultations`;
        document.getElementById(
            'doctorConsultationsPageInfo'
        ).textContent = `Page ${state.page} of ${pageCount}`;
        document.getElementById(
            'doctorConsultationsPrevious'
        ).disabled = state.page <= 1;
        document.getElementById(
            'doctorConsultationsNext'
        ).disabled = state.page >= pageCount;
        pagination.classList.toggle('d-none', pageCount <= 1);
    }

    async function fetchAppointments() {
        const appointments = [];
        let offset = 0;

        while (true) {
            const params = new URLSearchParams({
                limit: '100',
                offset: String(offset)
            });
            const response = await MediAssistAPI.request(
                `/appointments/doctor/me?${params.toString()}`
            );

            if (!response.success || !Array.isArray(response.data)) {
                throw new Error(
                    response.message || 'Invalid consultations response.'
                );
            }

            appointments.push(...response.data);
            if (response.data.length < 100) {
                return appointments;
            }

            offset += response.data.length;
        }
    }

    async function loadAppointments() {
        loading.classList.remove('d-none');
        tableContainer.classList.add('d-none');
        empty.classList.add('d-none');
        error.classList.add('d-none');

        try {
            state.appointments = await fetchAppointments();
            render();
        } catch (requestError) {
            loading.classList.add('d-none');

            if (requestError.status === 401) {
                window.location.replace('/login');
                return;
            }

            error.textContent = requestError.status === 403
                ? 'Consultations are available to doctor accounts.'
                : requestError.message || 'Unable to load your consultations.';
            error.classList.remove('d-none');
            console.error('Unable to load doctor consultations.', requestError);
        }
    }

    function initialize() {
        let searchTimeout;

        document.getElementById(
            'doctorConsultationsSearch'
        ).addEventListener('input', event => {
            state.search = event.currentTarget.value.trim().toLowerCase();
            state.page = 1;
            window.clearTimeout(searchTimeout);
            searchTimeout = window.setTimeout(render, 250);
        });
        document.getElementById(
            'doctorConsultationsStatus'
        ).addEventListener('change', event => {
            state.status = event.currentTarget.value;
            state.page = 1;
            render();
        });
        pageSizeInput.addEventListener('change', () => {
            state.perPage = Number(pageSizeInput.value);
            state.page = 1;
            render();
        });
        document.getElementById(
            'doctorConsultationsPrevious'
        ).addEventListener('click', () => {
            if (state.page > 1) {
                state.page--;
                render();
            }
        });
        document.getElementById(
            'doctorConsultationsNext'
        ).addEventListener('click', () => {
            state.page++;
            render();
        });
        table.addEventListener('click', event => {
            const button = event.target.closest(
                '[data-appointment-details]'
            );
            if (button) {
                showAppointmentDetails(button.dataset.appointmentId);
            }
        });
        detailsModalElement.addEventListener(
            'hidden.bs.modal',
            () => {
                detailsRequestId++;
            }
        );

        void loadAppointments();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize, {
            once: true
        });
    } else {
        initialize();
    }
})();
