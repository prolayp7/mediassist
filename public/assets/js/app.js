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

        if ($('#loginForm').length) {
            return;
        }

        MediAssistAPI.request('/auth/me')
            .then(function (response) {

                const user = response.data?.user || response.data || {};

                updateNavigation(user);

            })
            .catch(function (error) {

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

    /**
     * Application initialization.
     */
    $(document).ready(function () {

        initializeLogin();

        initializeAuthenticatedNavigation();

        initializeLogout();

    });

})(jQuery);