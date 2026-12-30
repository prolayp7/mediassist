(function ($) {
    'use strict';

    const API_BASE = '/api/v1';

    let csrfToken = null;

    /**
     * Escape text before inserting it into HTML.
     */
    function escapeHtml(value) {
        return $('<div>').text(value ?? '').html();
    }

    /**
     * Display an alert on the login page.
     */
    function showLoginAlert(message, type = 'danger') {
        $('#loginAlert').html(`
            <div class="alert alert-${type} alert-dismissible fade show"
                 role="alert">
                ${escapeHtml(message)}
                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="alert">
                </button>
            </div>
        `);
    }

    /**
     * Obtain the custom CSRF token.
     */
    function initializeCsrfToken() {
        return $.ajax({
            url: `${API_BASE}/auth/csrf`,
            method: 'POST',
            dataType: 'json',
            headers: {
                'Accept': 'application/json'
            }
        }).then(function (response) {

            if (!response.success || !response.csrf_token) {
                return $.Deferred()
                    .reject('Unable to initialize CSRF token.')
                    .promise();
            }

            csrfToken = response.csrf_token;

            return csrfToken;
        });
    }

    /**
     * Get the authenticated user's information.
     */
    function getCurrentUser() {
        return $.ajax({
            url: `${API_BASE}/auth/me`,
            method: 'GET',
            dataType: 'json',
            headers: {
                'Accept': 'application/json'
            }
        });
    }

    /**
     * Update navigation based on authentication status.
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
     * Handle login form submission.
     */
    function initializeLogin() {

        if (!$('#loginForm').length) {
            return;
        }

        // If already authenticated, go to dashboard.
        getCurrentUser()
            .done(function () {
                window.location.replace('/');
            });

        initializeCsrfToken()
            .fail(function () {
                showLoginAlert(
                    'Unable to initialize secure login. Please refresh the page.'
                );

                $('#loginButton').prop('disabled', true);
            });

        $('#loginForm').on('submit', function (event) {

            event.preventDefault();

            const email = $('#email').val().trim();
            const password = $('#password').val();

            $('#loginAlert').empty();
            $('#email, #password').removeClass('is-invalid');

            if (!email || !password) {
                showLoginAlert('Please enter your email and password.');
                return;
            }

            if (!csrfToken) {
                showLoginAlert(
                    'Security token is unavailable. Please refresh the page.'
                );
                return;
            }

            const $button = $('#loginButton');

            $button.prop('disabled', true).text('Signing in...');

            $.ajax({
                url: `${API_BASE}/auth/login`,
                method: 'POST',
                contentType: 'application/json',
                dataType: 'json',

                headers: {
                    'X-CSRF-Token': csrfToken,
                    'X-Auth-Mode': 'cookie'
                },

                data: JSON.stringify({
                    email: email,
                    password: password
                }),

                success: function (response) {

                    if (!response.success) {
                        showLoginAlert(
                            response.message || 'Login failed.'
                        );
                        return;
                    }

                    window.location.replace('/');
                },

                error: function (xhr) {

                    const response = xhr.responseJSON || {};

                    if (xhr.status === 401) {
                        showLoginAlert('Invalid email or password.');
                    } else if (xhr.status === 403) {
                        showLoginAlert(
                            response.message || 'Security validation failed.'
                        );
                    } else if (xhr.status === 422) {
                        showLoginAlert(
                            response.message || 'Please check your input.'
                        );
                    } else if (xhr.status === 429) {
                        showLoginAlert(
                            response.message || 'Too many attempts. Please try again later.'
                        );
                    } else {
                        showLoginAlert(
                            response.message || 'Unable to sign in. Please try again.'
                        );
                    }
                },

                complete: function () {
                    $button.prop('disabled', false).text('Sign In');
                }
            });
        });
    }

    /**
     * Initialize authenticated dashboard navigation.
     */
    function initializeAuthenticatedNavigation() {

        if ($('#loginForm').length) {
            return;
        }

        getCurrentUser()
            .done(function (response) {

                const user = response.data?.user || response.data || {};

                updateNavigation(user);
            })
            .fail(function (xhr) {

                if (xhr.status === 401) {
                    window.location.replace('/login');
                }
            });
    }

    /**
     * Handle browser logout.
     */
    function initializeLogout() {

        $('#logoutButton').on('click', function () {

            const $button = $(this);

            if (!csrfToken) {
                initializeCsrfToken()
                    .done(function () {
                        performLogout($button);
                    })
                    .fail(function () {
                        alert('Unable to initialize secure logout.');
                    });

                return;
            }

            performLogout($button);
        });
    }

    /**
     * Send logout request.
     */
    function performLogout($button) {

        $button.prop('disabled', true).text('Logging out...');

        $.ajax({
            url: `${API_BASE}/auth/logout`,
            method: 'POST',
            dataType: 'json',
            headers: {
                'X-CSRF-Token': csrfToken
            },

            success: function () {
                window.location.replace('/login');
            },

            error: function (xhr) {

                if (xhr.status === 401) {
                    window.location.replace('/login');
                    return;
                }

                alert(
                    xhr.responseJSON?.message ||
                    'Unable to log out. Please try again.'
                );

                $button.prop('disabled', false).text('Logout');
            }
        });
    }

    /**
     * Application initialization.
     */
    $(document).ready(function () {

        initializeLogin();
        initializeAuthenticatedNavigation();
        initializeLogout();

    });

})(jQuery);