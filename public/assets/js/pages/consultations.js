(function ($) {
    'use strict';

    const pageSize = 100;
    let appointments = [];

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

    function formatAppointmentDate(value, timezone) {
        const date = parseAppointmentDate(value);
        if (!date) {
            return '—';
        }

        return new Intl.DateTimeFormat('en-IN', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            timeZone: timezone || 'UTC'
        }).format(date);
    }

    function formatAppointmentTime(value, timezone) {
        const date = parseAppointmentDate(value);
        if (!date) {
            return '—';
        }

        return new Intl.DateTimeFormat('en-IN', {
            hour: 'numeric',
            minute: '2-digit',
            hour12: true,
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

    function statusBadge(status) {
        const variants = {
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
        const label = String(status || 'unknown')
            .replace(/_/g, ' ')
            .replace(/\b\w/g, character => character.toUpperCase());
        const variant = variants[status] || 'secondary';

        return `<span class="badge text-bg-${variant}">${escapeHtml(label)}</span>`;
    }

    function renderAppointments() {
        const selectedStatus = $('#consultationsStatusFilter').val();
        const visibleAppointments = appointments.filter(appointment =>
            !selectedStatus || appointment.status === selectedStatus
        );

        $('#consultationsLoading').addClass('d-none');
        $('#consultationsTableContainer, #consultationsEmpty, #consultationsCount')
            .addClass('d-none');

        if (visibleAppointments.length === 0) {
            $('#consultationsEmptyMessage').text(
                appointments.length === 0
                    ? 'You have not booked any consultations yet.'
                    : 'No consultations match this status.'
            );
            $('#consultationsEmpty').removeClass('d-none');
            return;
        }

        const rows = visibleAppointments.map(appointment => {
            const timezone = appointment.timezone || 'UTC';
            const doctor = appointment.doctor_name || 'Doctor';
            const qualification = appointment.doctor_qualification || '';
            const mode = appointment.consultation_mode === 'video'
                ? 'Video consultation'
                : appointment.consultation_mode === 'in_person'
                    ? 'In person'
                    : '—';

            return `
                <tr>
                    <td>
                        <span class="fw-semibold">
                            ${escapeHtml(appointment.appointment_number || '—')}
                        </span>
                    </td>
                    <td>
                        <div class="fw-semibold">${escapeHtml(doctor)}</div>
                        <div class="small text-muted">
                            ${escapeHtml(qualification)}
                        </div>
                    </td>
                    <td>
                        <div>${escapeHtml(formatAppointmentDate(
                            appointment.scheduled_start_at,
                            timezone
                        ))}</div>
                        <div class="small text-muted">
                            ${escapeHtml(formatAppointmentTime(
                                appointment.scheduled_start_at,
                                timezone
                            ))} – ${escapeHtml(formatAppointmentTime(
                                appointment.scheduled_end_at,
                                timezone
                            ))}
                        </div>
                    </td>
                    <td>${escapeHtml(mode)}</td>
                    <td>${escapeHtml(formatFee(appointment.consultation_fee))}</td>
                    <td>${statusBadge(appointment.status)}</td>
                </tr>
            `;
        });

        $('#consultationsTable').html(rows.join(''));
        $('#consultationsTableContainer, #consultationsCount')
            .removeClass('d-none');
        $('#consultationsCount').text(
            `Showing ${visibleAppointments.length} of ${appointments.length} appointments`
        );
    }

    async function fetchAppointments() {
        const results = [];
        let offset = 0;

        while (true) {
            const params = new URLSearchParams({
                limit: String(pageSize),
                offset: String(offset)
            });
            const response = await MediAssistAPI.request(
                `/appointments/patient/me?${params.toString()}`
            );
            const batch = Array.isArray(response.data) ? response.data : [];
            results.push(...batch);

            if (batch.length < pageSize) {
                return results;
            }

            offset += batch.length;
        }
    }

    async function initializeConsultations() {
        const requestedStatus = new URLSearchParams(window.location.search)
            .get('status');
        const validStatuses = new Set([
            'pending',
            'confirmed',
            'rejected',
            'cancelled',
            'completed',
            'no_show'
        ]);

        if (validStatuses.has(requestedStatus)) {
            $('#consultationsStatusFilter').val(requestedStatus);
        }

        $('#consultationsStatusFilter').on('change', renderAppointments);

        try {
            appointments = await fetchAppointments();
            renderAppointments();
        } catch (error) {
            $('#consultationsLoading').addClass('d-none');

            if (error.status === 401) {
                window.location.replace('/login');
                return;
            }

            $('#consultationsError')
                .removeClass('d-none')
                .text(error.status === 403
                    ? 'Consultation history is available to patient accounts.'
                    : error.message || 'Unable to load your consultations.');
        }
    }

    $(document).ready(initializeConsultations);
})(jQuery);
