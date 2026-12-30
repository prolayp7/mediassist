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

        let isSubmitting = false;

        $('#loginForm').validate({
            rules: {
                email: {
                    required: true,
                    email: true
                },
                password: {
                    required: true
                }
            },
            messages: {
                email: {
                    required: 'Please enter your email address.',
                    email: 'Please enter a valid email address.'
                },
                password: {
                    required: 'Please enter your password.'
                }
            },
            errorElement: 'div',
            errorClass: 'invalid-feedback',
            highlight: function (element) {
                $(element).addClass('is-invalid');
            },
            unhighlight: function (element) {
                $(element).removeClass('is-invalid');
            },
            errorPlacement: function (error, element) {
                error.insertAfter(element);
            },
            submitHandler: function (form, event) {
                event.preventDefault();

                if (isSubmitting) {
                    return false;
                }

                const email = $('#email').val().trim();
                const password = $('#password').val();

                $('#loginAlert').empty();

                if (!MediAssistAPI.csrfToken) {
                    showLoginAlert(
                        'Security token is unavailable. Please refresh the page.'
                    );
                    return false;
                }

                isSubmitting = true;
                $loginButton
                    .prop('disabled', true)
                    .text('Signing in...');

                (async function () {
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
                            showLoginAlert(response.message || 'Login failed.');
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
                        isSubmitting = false;
                        $loginButton
                            .prop('disabled', false)
                            .text('Sign In');
                    }
                })();

                return false;
            }
        });
    }

    $(document).ready(function () {
        initializeLogin();
    });

})(jQuery);