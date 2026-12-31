(function () {
    'use strict';

    const pageSize = 100;
    const upcomingStatuses = new Set([
        'pending',
        'pending_payment',
        'confirmed'
    ]);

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

    function formatAppointmentDate(value, timezone, options) {
        const date = parseAppointmentDate(value);
        if (!date) {
            return '—';
        }

        return new Intl.DateTimeFormat('en-IN', {
            ...options,
            timeZone: timezone || 'UTC'
        }).format(date);
    }

    function formatAppointmentTime(value, timezone) {
        return formatAppointmentDate(value, timezone, {
            hour: 'numeric',
            minute: '2-digit',
            hour12: true
        });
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
        const normalizedStatus = String(status || 'unknown');
        const label = normalizedStatus
            .replace(/_/g, ' ')
            .replace(/\b\w/g, character => character.toUpperCase());
        const variant = Object.hasOwn(variants, normalizedStatus)
            ? variants[normalizedStatus]
            : 'secondary';

        return `<span class="badge text-bg-${variant}">${escapeHtml(label)}</span>`;
    }

    async function fetchAppointments() {
        const appointments = [];
        let offset = 0;

        while (true) {
            const params = new URLSearchParams({
                limit: String(pageSize),
                offset: String(offset)
            });
            const response = await MediAssistAPI.request(
                `/appointments/patient/me?${params.toString()}`
            );

            if (!response.success || !Array.isArray(response.data)) {
                throw new Error(
                    response.message || 'Invalid appointments response.'
                );
            }

            appointments.push(...response.data);
            if (response.data.length < pageSize) {
                return appointments;
            }

            offset += response.data.length;
        }
    }

    function renderAppointments(appointments) {
        const totalCount = document.getElementById('totalConsultations');
        const upcomingCount = document.getElementById('upcomingConsultations');
        const completedCount = document.getElementById('completedConsultations');
        const loading = document.getElementById('upcomingConsultationsLoading');
        const empty = document.getElementById('upcomingConsultationsEmpty');
        const error = document.getElementById('upcomingConsultationsError');
        const container = document.getElementById(
            'upcomingConsultationsContainer'
        );
        const table = document.getElementById('upcomingConsultationsTable');
        const detailsUrl = container.dataset.consultationUrl || '/consultations';
        const now = Date.now();
        const upcoming = appointments
            .filter(appointment => {
                const start = parseAppointmentDate(
                    appointment.scheduled_start_at
                );

                return upcomingStatuses.has(appointment.status)
                    && start !== null
                    && start.getTime() >= now;
            })
            .sort((left, right) =>
                parseAppointmentDate(left.scheduled_start_at).getTime()
                - parseAppointmentDate(right.scheduled_start_at).getTime()
            );

        totalCount.textContent = String(appointments.length);
        upcomingCount.textContent = String(upcoming.length);
        completedCount.textContent = String(
            appointments.filter(appointment =>
                appointment.status === 'completed'
            ).length
        );
        loading.classList.add('d-none');
        error.classList.add('d-none');

        if (upcoming.length === 0) {
            table.replaceChildren();
            container.classList.add('d-none');
            empty.classList.remove('d-none');
            return;
        }

        empty.classList.add('d-none');
        table.innerHTML = upcoming.slice(0, 5).map(appointment => {
            const timezone = appointment.timezone || 'UTC';
            const startDate = formatAppointmentDate(
                appointment.scheduled_start_at,
                timezone,
                {
                    day: '2-digit',
                    month: 'short',
                    year: 'numeric'
                }
            );
            const startTime = formatAppointmentTime(
                appointment.scheduled_start_at,
                timezone
            );
            const endTime = formatAppointmentTime(
                appointment.scheduled_end_at,
                timezone
            );
            const mode = appointment.consultation_mode === 'video'
                ? 'Video consultation'
                : appointment.consultation_mode === 'in_person'
                    ? 'In person'
                    : '—';
            const appointmentId = Number(appointment.id);
            const action = Number.isSafeInteger(appointmentId)
                && appointmentId > 0
                ? `<a class="btn btn-outline-primary btn-sm" href="${escapeHtml(
                    detailsUrl
                )}/${appointmentId}">View</a>`
                : '—';

            return `
                <tr>
                    <td>${escapeHtml(appointment.doctor_name || 'Doctor')}</td>
                    <td>${escapeHtml(startDate)}</td>
                    <td>${escapeHtml(`${startTime} – ${endTime}`)}</td>
                    <td>${escapeHtml(mode)}</td>
                    <td>${statusBadge(appointment.status)}</td>
                    <td>${action}</td>
                </tr>
            `;
        }).join('');
        container.classList.remove('d-none');
    }

    async function loadPatientName() {
        try {
            const response = await MediAssistAPI.request('/auth/session');
            if (!response.authenticated) {
                window.location.replace('/login');
                return;
            }

            const user = response.data?.user;
            if (!user || typeof user !== 'object') {
                throw new Error('Authenticated session did not include user data.');
            }

            const name = user.first_name
                || String(user.name || '').trim().split(/\s+/)[0]
                || 'Patient';
            document.getElementById('patientName').textContent = name;
        } catch (error) {
            if (error.status === 401) {
                window.location.replace('/login');
                return;
            }

            console.error('Unable to load patient dashboard profile.', error);
        }
    }

    async function loadAppointments() {
        const loading = document.getElementById('upcomingConsultationsLoading');
        const errorMessage = document.getElementById(
            'upcomingConsultationsError'
        );

        try {
            const appointments = await fetchAppointments();
            renderAppointments(appointments);
        } catch (error) {
            loading.classList.add('d-none');

            if (error.status === 401) {
                window.location.replace('/login');
                return;
            }

            errorMessage.textContent = error.status === 403
                ? 'Consultation history is available to patient accounts.'
                : error.message || 'Unable to load your consultations.';
            errorMessage.classList.remove('d-none');
            console.error('Unable to load patient dashboard appointments.', error);
        }
    }

    function initializeDashboard() {
        void loadPatientName();
        void loadAppointments();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeDashboard, {
            once: true
        });
    } else {
        initializeDashboard();
    }
})();