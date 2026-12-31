(function () {
    'use strict';

    const pageSize = 100;
    const activeStatuses = new Set([
        'pending',
        'pending_payment',
        'confirmed'
    ]);
    const todayCount = document.getElementById('doctorTodayAppointments');
    if (!todayCount) {
        return;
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

    function localDateKey(date, timezone) {
        const parts = new Intl.DateTimeFormat('en-CA', {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            timeZone: timezone || 'UTC'
        }).formatToParts(date);
        const partValue = type =>
            parts.find(part => part.type === type)?.value;

        return `${partValue('year')}-${partValue('month')}-${partValue('day')}`;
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
                `/appointments/doctor/me?${params.toString()}`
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
        const now = new Date();
        let today = 0;
        let upcoming = 0;
        let completed = 0;

        appointments.forEach(appointment => {
            if (appointment.status === 'completed') {
                completed++;
            }

            if (!activeStatuses.has(appointment.status)) {
                return;
            }

            const start = parseAppointmentDate(
                appointment.scheduled_start_at
            );
            if (!start) {
                return;
            }

            if (
                localDateKey(start, appointment.timezone)
                === localDateKey(now, appointment.timezone)
            ) {
                today++;
            }

            if (start.getTime() >= now.getTime()) {
                upcoming++;
            }
        });

        todayCount.textContent = String(today);
        document.getElementById(
            'doctorUpcomingAppointments'
        ).textContent = String(upcoming);
        document.getElementById(
            'doctorCompletedAppointments'
        ).textContent = String(completed);
    }

    async function loadDashboard() {
        const errorContainer = document.getElementById(
            'doctorDashboardError'
        );

        try {
            const appointments = await fetchAppointments();
            renderAppointments(appointments);
            errorContainer.classList.add('d-none');
        } catch (error) {
            if (error.status === 401) {
                window.location.replace('/login');
                return;
            }

            errorContainer.textContent = error.status === 403
                ? 'Appointment statistics are available to doctor accounts.'
                : error.message || 'Unable to load your appointments.';
            errorContainer.classList.remove('d-none');
            console.error('Unable to load doctor dashboard appointments.', error);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', loadDashboard, {
            once: true
        });
    } else {
        void loadDashboard();
    }
})();
