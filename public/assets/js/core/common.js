(function () {
    'use strict';

    function updateNavigation(user) {
        document.getElementById('loginNavLink')?.classList.add('d-none');
        document.getElementById('logoutButton')?.classList.remove('d-none');

        const userLabel = document.getElementById('navbarUser');
        if (!userLabel) {
            return;
        }

        const firstName = user?.first_name || user?.name || 'Account';
        userLabel.textContent = `Welcome, ${firstName}`;
        userLabel.classList.remove('d-none');
    }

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

    function initializeLogout() {
        const button = document.getElementById('logoutButton');
        if (!button) {
            return;
        }

        button.addEventListener('click', async () => {
            button.disabled = true;
            button.textContent = 'Logging out...';
            window.dispatchEvent(
                new CustomEvent('mediassist:logout')
            );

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

                console.error('Logout request failed.', error);
                window.alert(
                    error.message || 'Unable to log out. Please try again.'
                );
                button.disabled = false;
                button.textContent = 'Logout';
            }
        });
    }

    function initializeActiveNavigation() {
        const currentPath =
            window.location.pathname.replace(/\/$/, '') || '/';

        document.querySelectorAll('.app-sidebar .nav-link').forEach(link => {
            const linkPath = new URL(link.href, window.location.origin)
                .pathname
                .replace(/\/$/, '') || '/';

            if (linkPath === currentPath) {
                link.classList.add('active');
                link.setAttribute('aria-current', 'page');
            }
        });
    }

    function initializeCommonPage() {
        initializeLogout();
        initializeAuthenticatedNavigation();
        initializeActiveNavigation();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeCommonPage, {
            once: true
        });
    } else {
        initializeCommonPage();
    }
})();
