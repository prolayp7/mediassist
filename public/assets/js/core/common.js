(function ($) {
    'use strict';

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
        const publicPages = [
            '/login',
            '/register',
            '/forgot-password',
            '/reset-password'
        ];

        const currentPath =
            window.location.pathname.replace(/\/$/, '') || '/';

        if (publicPages.includes(currentPath)) {
            return;
        }

        MediAssistAPI.request('/auth/session')
            .then(response => {
                if (!response.authenticated) {
                    window.location.replace('/login');
                    return;
                }

                const user = response.data?.user;
                if (!user || typeof user !== 'object') {
                    throw new Error(
                        'Authenticated session did not include user data.'
                    );
                }

                updateNavigation(user);
            })
            .catch(error => {
                if (error.status === 401) {
                    window.location.replace('/login');
                    return;
                }

                console.error(
                    'Unable to initialize authenticated navigation.',
                    error
                );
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

                alert(error.message || 'Unable to log out. Please try again.');

                $button
                    .prop('disabled', false)
                    .text('Logout');
            }
        });
    }

    /**
     * Initialize active sidebar navigation.
     */
    function initializeActiveNavigation() {
        const currentPath =
            window.location.pathname.replace(/\/$/, '') || '/';

        $('.app-sidebar .nav-link').each(function () {
            const linkPath =
                new URL(this.href).pathname.replace(/\/$/, '') || '/';

            if (linkPath === currentPath) {
                $(this).addClass('active');
                $(this).attr('aria-current', 'page');
            }
        });
    }

    $(document).ready(function () {
        initializeAuthenticatedNavigation();
        initializeLogout();
        initializeActiveNavigation();
    });

})(jQuery);
