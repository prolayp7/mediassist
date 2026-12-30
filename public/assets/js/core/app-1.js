(function ($) {
    'use strict';

    /**
     * Display login messages.
     */
    function showLoginAlert(message, type = 'danger') {

        const safeMessage = $('<div>')
            .text(message ?? '')
            .html();

        $('#loginAlert').html(`
            <div class="alert alert-${type} alert-dismissible fade show"
                 role="alert">
                ${safeMessage}
                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="alert"></button>
            </div>
        `);
    }

    /**
     * Initialize login form.
     */
    function initializeLogin() {

        if (!$('#loginForm').length) {
            return;
        }

        const $loginButton = $('#loginButton');

        $loginButton.prop('disabled', true);

        // Check whether the user is already authenticated.
        MediAssistAPI.request('/auth/session')
            .then(function (response) {

                if (response.authenticated) {
                    window.location.replace('/');
                }

            })
            .catch(function () {
                showLoginAlert(
                    'Unable to check your authentication status. Please refresh the page.'
                );
            });

        // Initialize CSRF protection.
        MediAssistAPI.initializeCsrf()
            .then(function () {
                $loginButton.prop('disabled', false);
            })
            .catch(function () {
                showLoginAlert(
                    'Unable to initialize secure login. Please refresh the page.'
                );
            });

        $('#loginForm').on('submit', async function (event) {

            event.preventDefault();

            const email = $('#email').val().trim();
            const password = $('#password').val();

            $('#loginAlert').empty();

            if (!email || !password) {
                showLoginAlert('Please enter your email and password.');
                return;
            }

            if (!MediAssistAPI.csrfToken) {
                showLoginAlert(
                    'Security token is unavailable. Please refresh the page.'
                );
                return;
            }

            $loginButton
                .prop('disabled', true)
                .text('Signing in...');

            try {

                const response = await MediAssistAPI.request(
                    '/auth/login',
                    {
                        method: 'POST',

                        headers: {
                            'X-Auth-Mode': 'cookie'
                        },

                        body: JSON.stringify({
                            email: email,
                            password: password
                        })
                    }
                );

                if (!response.success) {
                    showLoginAlert(
                        response.message || 'Login failed.'
                    );
                    return;
                }

                window.location.replace('/');

            } catch (error) {

                switch (error.status) {

                    case 401:
                        showLoginAlert('Invalid email or password.');
                        break;

                    case 403:
                        showLoginAlert(
                            error.message || 'Security validation failed.'
                        );
                        break;

                    case 422:
                        showLoginAlert(
                            error.message || 'Please check your input.'
                        );
                        break;

                    case 429:
                        showLoginAlert(
                            error.message || 'Too many attempts. Please try again later.'
                        );
                        break;

                    default:
                        showLoginAlert(
                            error.message || 'Unable to sign in. Please try again.'
                        );
                }

            } finally {

                $loginButton
                    .prop('disabled', false)
                    .text('Sign In');
            }
        });
    }

    function initializeForgotPassword() {
        const $form = $('#forgotPasswordForm');

        if (!$form.length) {
            return;
        }

        const $email = $('#email');
        const $button = $('#forgotPasswordButton');
        const $alert = $('#forgotPasswordAlert');

        function showAlert(message, type = 'danger') {
            const safeMessage = $('<div>').text(message).html();

            $alert.html(`
                <div class="alert alert-${type} alert-dismissible fade show"
                    role="alert">
                    ${safeMessage}
                    <button type="button"
                            class="btn-close"
                            data-bs-dismiss="alert"
                            aria-label="Close"></button>
                </div>
            `);
        }

        $form.on('submit', async function (event) {
            event.preventDefault();

            $alert.empty();

            const email = $email.val().trim();

            // Client-side validation.
            if (!email || !$email[0].checkValidity()) {
                $email.addClass('is-invalid');
                $email.trigger('focus');

                showAlert('Please enter a valid email address.');

                return;
            }

            $email.removeClass('is-invalid');

            $button
                .prop('disabled', true)
                .text('Sending...');

            try {
                const response = await MediAssistAPI.request(
                    '/auth/forgot-password',
                    {
                        method: 'POST',
                        body: JSON.stringify({
                            email: email
                        })
                    }
                );

                showAlert(
                    response.message ||
                    'If an account exists with this email, password reset instructions will be sent.',
                    'success'
                );

                $form[0].reset();

            } catch (error) {
                if (error.status === 422) {
                    showAlert(
                        error.message || 'Please check your email address.'
                    );
                } else if (error.status === 403) {
                    showAlert('Your security token has expired. Please refresh the page and try again.');
                } else if (error.status === 429) {
                    showAlert('Too many requests. Please try again later.');
                } else {
                    showAlert(
                        error.message || 'Unable to process your request. Please try again.'
                    );
                }
            } finally {
                $button
                    .prop('disabled', false)
                    .text('Send Reset Instructions');
            }
        });

        $email.on('input', function () {
            $(this).removeClass('is-invalid');
        });
    }

    /**
     * Update authenticated navigation.
     */
    function updateNavigation(user) {

        $('#loginNavLink').addClass('d-none');

        $('#logoutButton').removeClass('d-none');

        const firstName = user?.first_name || user?.name || 'Account';

        $('#navbarUser')
            .text(`Welcome, ${firstName}`)
            .removeClass('d-none');
    }

    /**
     * Initialize authenticated navigation.
     */
    function initializeAuthenticatedNavigation() {

        // Public authentication pages do not require an existing session.
        const publicAuthPages = [
            '/login',
            '/register',
            '/forgot-password',
            '/reset-password'
        ];

        const currentPath = window.location.pathname.replace(/\/$/, '') || '/';

        if (publicAuthPages.includes(currentPath)) {
            return;
        }

        MediAssistAPI.request('/auth/me')
            .then(response => {
                const user = response.data?.user || response.data || {};
                updateNavigation(user);
            })
            .catch(error => {
                if (error.status === 401) {
                    window.location.replace('/login');
                }
            });
    }

    /**
     * Initialize logout.
     */
    function initializeLogout() {

        $('#logoutButton').on('click', async function () {

            const $button = $(this);

            $button
                .prop('disabled', true)
                .text('Logging out...');

            try {

                await MediAssistAPI.request('/auth/logout', {
                    method: 'POST'
                });

                window.location.replace('/login');

            } catch (error) {

                if (error.status === 401) {
                    window.location.replace('/login');
                    return;
                }

                alert(
                    error.message || 'Unable to log out. Please try again.'
                );

                $button
                    .prop('disabled', false)
                    .text('Logout');
            }
        });
    }


    function getApiData(response) {
    return response?.data ?? response;
}

function getPatientAppointments(response) {
    const data = getApiData(response);

    if (Array.isArray(data)) {
        return data;
    }

    if (Array.isArray(data?.appointments)) {
        return data.appointments;
    }

    if (Array.isArray(data?.items)) {
        return data.items;
    }

    if (Array.isArray(data?.results)) {
        return data.results;
    }

    return [];
}

function formatAppointmentDate(value) {
    if (!value) {
        return '—';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return new Intl.DateTimeFormat('en-IN', {
        day: '2-digit',
        month: 'short',
        year: 'numeric'
    }).format(date);
}

function formatAppointmentTime(value) {
    if (!value) {
        return '—';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return new Intl.DateTimeFormat('en-IN', {
        hour: '2-digit',
        minute: '2-digit',
        hour12: true
    }).format(date);
}

function getAppointmentStatusBadge(status) {
    const normalizedStatus = String(status || '')
        .toLowerCase()
        .replace(/-/g, '_');

    const statusConfig = {
        pending_payment: {
            label: 'Pending Payment',
            className: 'bg-warning text-dark'
        },
        confirmed: {
            label: 'Confirmed',
            className: 'bg-success'
        },
        completed: {
            label: 'Completed',
            className: 'bg-primary'
        },
        cancelled: {
            label: 'Cancelled',
            className: 'bg-secondary'
        },
        expired: {
            label: 'Expired',
            className: 'bg-secondary'
        },
        refunded: {
            label: 'Refunded',
            className: 'bg-info text-dark'
        }
    };

    const config = statusConfig[normalizedStatus] || {
        label: status || 'Unknown',
        className: 'bg-secondary'
    };

    return $('<span>')
        .addClass(`badge ${config.className}`)
        .text(config.label);
}

function renderPatientAppointments(appointments) {
    const $table = $('#upcomingConsultationsTable');
    const $loading = $('#upcomingConsultationsLoading');
    const $empty = $('#upcomingConsultationsEmpty');
    const $container = $('#upcomingConsultationsContainer');
    const $error = $('#upcomingConsultationsError');

    $loading.addClass('d-none');
    $error.addClass('d-none');

    const now = new Date();

    const normalizedAppointments = appointments.map(appointment => {
        const start = appointment.start_at
            || appointment.starts_at
            || appointment.scheduled_start_at
            || appointment.start_datetime
            || appointment.appointment_date;

        const end = appointment.end_at
            || appointment.ends_at
            || appointment.scheduled_end_at
            || appointment.end_datetime;

        return {
            ...appointment,
            start,
            end,
            normalizedStatus: String(appointment.status || '')
                .toLowerCase()
                .replace(/-/g, '_')
        };
    });

    const upcoming = normalizedAppointments
        .filter(appointment => {
            if (!appointment.start) {
                return false;
            }

            const startDate = new Date(appointment.start);

            return (
                !Number.isNaN(startDate.getTime()) &&
                startDate >= now &&
                ['pending_payment', 'confirmed'].includes(
                    appointment.normalizedStatus
                )
            );
        })
        .sort((a, b) => new Date(a.start) - new Date(b.start));

    const total = normalizedAppointments.length;

    const completed = normalizedAppointments.filter(
        appointment => appointment.normalizedStatus === 'completed'
    ).length;

    $('#totalConsultations').text(total);
    $('#upcomingConsultations').text(upcoming.length);
    $('#completedConsultations').text(completed);

    $table.empty();

    if (upcoming.length === 0) {
        $container.addClass('d-none');
        $empty.removeClass('d-none');
        return;
    }

    $empty.addClass('d-none');
    $container.removeClass('d-none');

    upcoming.slice(0, 5).forEach(appointment => {
        const doctorName =
            appointment.doctor_name ||
            appointment.doctor?.name ||
            appointment.doctor?.full_name ||
            appointment.doctor?.user?.name ||
            'Doctor';

        const consultationType =
            appointment.consultation_type ||
            appointment.consultation_mode ||
            appointment.mode ||
            '—';

        const appointmentId = appointment.id || appointment.appointment_id;

        const $row = $('<tr>');

        $row.append($('<td>').text(doctorName));
        $row.append($('<td>').text(formatAppointmentDate(appointment.start)));
        $row.append($('<td>').text(formatAppointmentTime(appointment.start)));
        $row.append($('<td>').text(consultationType));

        const $statusCell = $('<td>').append(
            getAppointmentStatusBadge(appointment.status)
        );

        $row.append($statusCell);

        const $actionCell = $('<td>');

        if (appointmentId) {
            const $link = $('<a>', {
                href: `/consultations/${encodeURIComponent(appointmentId)}`,
                class: 'btn btn-sm btn-outline-primary',
                text: 'View Details'
            });

            $actionCell.append($link);
        } else {
            $actionCell.text('—');
        }

        $row.append($actionCell);
        $table.append($row);
    });
}

function showPatientDashboardError(message) {
    $('#upcomingConsultationsLoading').addClass('d-none');
    $('#upcomingConsultationsEmpty').addClass('d-none');
    $('#upcomingConsultationsContainer').addClass('d-none');

    $('#upcomingConsultationsError')
        .removeClass('d-none')
        .text(message);
}

async function initializePatientDashboard() {
    if (!$('#patientName').length) {
        return;
    }

    try {
        const [profileResponse, appointmentsResponse] = await Promise.all([
            MediAssistAPI.request('/auth/me'),
            MediAssistAPI.request('/appointments/patient/me')
        ]);

        // Load patient information.
        const profileData = getApiData(profileResponse);
        const user = profileData?.user || profileData;

        const firstName = user?.first_name || '';
        const lastName = user?.last_name || '';

        const patientName =
            `${firstName} ${lastName}`.trim() ||
            user?.name ||
            user?.full_name ||
            'Patient';

        $('#patientName').text(patientName);

        // Load and display consultations.
        const appointments = getPatientAppointments(
            appointmentsResponse
        );

        renderPatientAppointments(appointments);

    } catch (error) {
        console.error('Patient dashboard loading failed:', error);

        if (error.status === 401) {
            window.location.replace('/login');
            return;
        }

        showPatientDashboardError(
            error.message || 'Unable to load dashboard information. Please try again.'
        );
    }
}


function parseAppointmentDate(value) {
    if (!value) {
        return null;
    }

    // Database datetime values are stored in UTC.
    // Add UTC designation when the API returns no timezone suffix.
    let normalized = String(value).trim();

    if (
        /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test(normalized)
    ) {
        normalized = normalized.replace(' ', 'T') + 'Z';
    }

    const date = new Date(normalized);

    return Number.isNaN(date.getTime()) ? null : date;
}

function formatConsultationDate(value, timezone = undefined) {
    const date = parseAppointmentDate(value);

    if (!date) {
        return '—';
    }

    return new Intl.DateTimeFormat('en-IN', {
        day: '2-digit',
        month: 'long',
        year: 'numeric',
        timeZone: timezone
    }).format(date);
}

function formatConsultationTime(value, timezone = undefined) {
    const date = parseAppointmentDate(value);

    if (!date) {
        return '—';
    }

    return new Intl.DateTimeFormat('en-IN', {
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
        timeZone: timezone
    }).format(date);
}

function initializeConsultationDetails() {
    if (!$('#consultationDetails').length) {
        return;
    }

    const appointmentId = window.location.pathname
        .match(/\/consultations\/(\d+)\/?$/)?.[1];

    if (!appointmentId) {
        $('#consultationLoading').addClass('d-none');
        $('#consultationError')
            .removeClass('d-none')
            .text('Invalid consultation reference.');

        return;
    }

    MediAssistAPI.request(`/appointments/${appointmentId}`)
        .then(response => {
            const appointment = response.data?.appointment
                || response.data;

            if (!appointment || typeof appointment !== 'object') {
                throw new Error('Consultation details were not found.');
            }

            const timezone = appointment.timezone || undefined;

            $('#appointmentNumber').text(
                appointment.appointment_number || '—'
            );

            $('#consultationMode').text(
                appointment.consultation_mode || '—'
            );

            $('#appointmentDate').text(
                formatConsultationDate(
                    appointment.scheduled_start_at,
                    timezone
                )
            );

            $('#appointmentTime').text(
                formatConsultationTime(
                    appointment.scheduled_start_at,
                    timezone
                )
            );

            $('#consultationFee').text(
                appointment.consultation_fee !== null &&
                appointment.consultation_fee !== undefined
                    ? new Intl.NumberFormat('en-IN', {
                        style: 'currency',
                        currency: 'INR'
                    }).format(Number(appointment.consultation_fee))
                    : '—'
            );

            $('#bookingDate').text(
                formatConsultationDate(appointment.created_at)
            );

            $('#doctorName').text(
                appointment.doctor_name || 'Doctor'
            );

            $('#doctorQualification').text(
                appointment.doctor_qualification || '—'
            );

            $('#reasonForVisit').text(
                appointment.reason_for_visit || 'Not provided'
            );

            $('#consultationStatus').empty().append(
                getAppointmentStatusBadge(appointment.status)
            );

            if (appointment.cancellation_reason) {
                $('#cancellationReason').text(
                    appointment.cancellation_reason
                );

                $('#cancellationSection').removeClass('d-none');
            }

            $('#consultationLoading').addClass('d-none');
            $('#consultationDetails').removeClass('d-none');
        })
        .catch(error => {
            $('#consultationLoading').addClass('d-none');

            if (error.status === 401) {
                window.location.replace('/login');
                return;
            }

            const message = error.status === 403 || error.status === 404
                ? 'You are not authorized to view this consultation, or it does not exist.'
                : error.message || 'Unable to load consultation details.';

            $('#consultationError')
                .removeClass('d-none')
                .text(message);
        });
}


function initializeActiveNavigation() {

    const currentPath = window.location.pathname.replace(/\/$/, '') || '/';

    $('.app-sidebar .nav-link').each(function () {

        const linkPath = new URL(this.href).pathname.replace(/\/$/, '') || '/';

        if (linkPath === currentPath) {
            $(this).addClass('active');
            $(this).attr('aria-current', 'page');
        }

    });

}


function showRegisterAlert(message, type = 'danger') {
    const alertBox = $('#registerAlert');

    alertBox
        .removeClass('d-none alert-success alert-danger alert-warning')
        .addClass(`alert-${type}`)
        .text(message);
}

function validateRegistrationForm(form) {
    const errors = [];

    const firstName = form.find('[name="first_name"]').val().trim();
    const lastName = form.find('[name="last_name"]').val().trim();
    const email = form.find('[name="email"]').val().trim();
    const dob = form.find('[name="date_of_birth"]').val();
    const gender = form.find('[name="gender"]').val();
    const address = form.find('[name="address"]').val().trim();
    const password = form.find('[name="password"]').val();
    const confirmPassword = form.find('[name="confirm_password"]').val();
    const picture = form.find('[name="profile_picture"]')[0]?.files[0];

    if (!firstName || firstName.length > 100) {
        errors.push('Enter a first name (maximum 100 characters).');
    }

    if (!lastName || lastName.length > 100) {
        errors.push('Enter a last name (maximum 100 characters).');
    }

    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
        errors.push('Enter a valid email address.');
    }

    if (!dob) {
        errors.push('Date of birth is required.');
    } else {
        const birthDate = new Date(`${dob}T00:00:00`);
        const today = new Date();
        let age = today.getFullYear() - birthDate.getFullYear();

        const birthdayNotReached =
            today.getMonth() < birthDate.getMonth() ||
            (
                today.getMonth() === birthDate.getMonth() &&
                today.getDate() < birthDate.getDate()
            );

        if (birthdayNotReached) {
            age--;
        }

        if (Number.isNaN(birthDate.getTime()) || age < 18 || birthDate > today) {
            errors.push('You must be at least 18 years old to register.');
        }
    }

    if (!['male', 'female', 'other'].includes(gender)) {
        errors.push('Select a valid gender.');
    }

    if (!address) {
        errors.push('Address is required.');
    }

    if (password.length < 12 || password.length > 72) {
        errors.push('Password must contain between 12 and 72 characters.');
    }

    if (password !== confirmPassword) {
        errors.push('Password and confirm password do not match.');
    }

    if (picture) {
        const allowedTypes = [
            'image/jpeg',
            'image/png',
            'image/webp'
        ];

        if (!allowedTypes.includes(picture.type)) {
            errors.push('Profile picture must be JPG, PNG or WEBP.');
        }

        if (picture.size > 2 * 1024 * 1024) {
            errors.push('Profile picture must not exceed 2 MB.');
        }
    }

    return errors;
}

function initializeRegistration() {
    const form = $('#registerForm');

    if (!form.length) {
        return;
    }

    form.on('submit', async function (event) {
        event.preventDefault();

        const formElement = this;
        const $form = $(formElement);
        const button = $('#registerButton');

        $('#registerAlert')
            .addClass('d-none')
            .removeClass('alert-success alert-danger');

        const errors = validateRegistrationForm($form);

        if (errors.length) {
            showRegisterAlert(errors.join(' '));
            return;
        }

        const formData = new FormData(formElement);

        button.prop('disabled', true).text('Creating Account...');

        try {
            const result = await MediAssistAPI.request('/auth/register', {
                method: 'POST',
                body: formData
            });

            if (!result.success) {
                throw new Error(result.message || 'Registration failed.');
            }

            $form[0].reset();

            showRegisterAlert(
                'Your patient account has been created successfully. You can now sign in.',
                'success'
            );

            // Add a sign-in link after successful registration.
            $('#registerAlert').append(' ');

            $('<a>', {
                href: '/login',
                text: 'Sign In',
                class: 'alert-link'
            }).appendTo('#registerAlert');

        } catch (error) {
            const serverErrors = error.data?.errors;

            if (serverErrors && typeof serverErrors === 'object') {
                const messages = Object.values(serverErrors);
                showRegisterAlert(messages.join(' '));
            } else {
                showRegisterAlert(
                    error.message || 'Unable to complete registration. Please try again.'
                );
            }
        } finally {
            button.prop('disabled', false).text('Create Account');
        }
    });

    // Clear registration alert when the user starts correcting the form.
    form.on('input change', 'input, select, textarea', function () {
        $('#registerAlert').addClass('d-none');
    });
}

    /**
     * Application initialization.
     */
    $(document).ready(function () {

        initializeLogin();
        initializeRegistration();
        initializeForgotPassword();
        initializeAuthenticatedNavigation();
        initializeLogout();

        initializePatientDashboard();
        initializeConsultationDetails();
        initializeActiveNavigation();

    });

})(jQuery);