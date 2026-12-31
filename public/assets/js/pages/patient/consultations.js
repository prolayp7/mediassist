(function () {
    'use strict';

    const page = document.getElementById('consultationPage');
    if (!page) {
        return;
    }

    const loading = document.getElementById('consultationLoading');
    const errorContainer = document.getElementById('consultationError');
    const details = document.getElementById('consultationDetails');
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

    function parseDate(value) {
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
        const date = parseDate(value);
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

    function setText(id, value) {
        document.getElementById(id).textContent = value || '—';
    }

    function renderStatus(status) {
        const normalizedStatus = String(status || 'unknown');
        const label = normalizedStatus
            .replace(/_/g, ' ')
            .replace(/\b\w/g, character => character.toUpperCase());
        const variant = Object.hasOwn(statusVariants, normalizedStatus)
            ? statusVariants[normalizedStatus]
            : 'secondary';
        const badge = document.createElement('span');

        badge.className = `badge text-bg-${variant}`;
        badge.textContent = label;
        document.getElementById('consultationStatus').replaceChildren(badge);
    }

    function renderAppointment(appointment) {
        const timezone = appointment.timezone || 'UTC';
        const doctor = appointment.doctor || {};
        const mode = appointment.consultation_mode === 'video'
            ? 'Video consultation'
            : appointment.consultation_mode === 'in_person'
                ? 'In person'
                : '—';
        const cancellationSection =
            document.getElementById('cancellationSection');

        setText('appointmentNumber', appointment.appointment_number);
        setText('consultationMode', mode);
        setText(
            'appointmentDate',
            formatDate(appointment.scheduled_start_at, timezone, {
                day: '2-digit',
                month: 'long',
                year: 'numeric'
            })
        );
        setText(
            'appointmentTime',
            `${formatDate(appointment.scheduled_start_at, timezone, {
                hour: 'numeric',
                minute: '2-digit',
                hour12: true
            })} – ${formatDate(appointment.scheduled_end_at, timezone, {
                hour: 'numeric',
                minute: '2-digit',
                hour12: true
            })}`
        );
        setText('consultationFee', formatFee(appointment.consultation_fee));
        setText(
            'bookingDate',
            formatDate(appointment.created_at, timezone, {
                day: '2-digit',
                month: 'long',
                year: 'numeric'
            })
        );
        setText('doctorName', doctor.name);
        setText('doctorQualification', doctor.qualification);
        setText('reasonForVisit', appointment.reason_for_visit);
        renderStatus(appointment.status);

        if (
            appointment.cancellation_reason
            || ['cancelled', 'refunded'].includes(appointment.status)
        ) {
            setText(
                'cancellationReason',
                appointment.cancellation_reason || 'No reason provided.'
            );
            cancellationSection.classList.remove('d-none');
        }

        loading.classList.add('d-none');
        details.classList.remove('d-none');
    }

    function showError(message) {
        loading.classList.add('d-none');
        errorContainer.textContent = message;
        errorContainer.classList.remove('d-none');
    }

    async function loadAppointment() {
        const appointmentId = Number(page.dataset.appointmentId);
        if (!Number.isSafeInteger(appointmentId) || appointmentId <= 0) {
            showError('The consultation ID is invalid.');
            return;
        }

        try {
            const response = await MediAssistAPI.request(
                `/appointments/${appointmentId}`
            );

            if (!response.success || !response.data) {
                throw new Error(
                    response.message || 'Unable to load consultation details.'
                );
            }

            renderAppointment(response.data);
        } catch (error) {
            if (error.status === 401) {
                window.location.replace('/login');
                return;
            }

            showError(error.status === 403
                ? 'You are not authorized to view this consultation.'
                : error.status === 404
                    ? 'This consultation could not be found.'
                    : error.message || 'Unable to load consultation details.');
            console.error('Unable to load consultation details.', error);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', loadAppointment, {
            once: true
        });
    } else {
        void loadAppointment();
    }
})();