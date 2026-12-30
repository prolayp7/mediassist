(function ($) {
    'use strict';

    function showRegisterAlert(message, type = 'danger') {
        const $alert = $('#registerAlert');

        $alert
            .removeClass('d-none alert-danger alert-success alert-warning')
            .addClass(`alert-${type}`)
            .text(message)
            .show();
    }

    function validateRegistrationForm() {
        const $form = $('#registerForm');

        // Read fields using their name attributes.
        const getValue = (name) =>
            String($form.find(`[name="${name}"]`).val() ?? '').trim();

        const firstName = getValue('first_name');
        const lastName = getValue('last_name');
        const email = getValue('email');
        const dob = getValue('date_of_birth');
        const gender = getValue('gender');
        const address = getValue('address');
        const password = String(
            $form.find('[name="password"]').val() ?? ''
        );
        const confirmPassword = String(
            $form.find('[name="confirm_password"]').val() ?? ''
        );

        const picture = $form.find('[name="profile_picture"]')[0]?.files[0];

        if (!firstName || !lastName || !email || !dob ||
            !gender || !address || !password || !confirmPassword) {
            return 'Please complete all required fields.';
        }

        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            return 'Please enter a valid email address.';
        }

        const birthDate = new Date(`${dob}T00:00:00`);
        const today = new Date();
        today.setHours(0, 0, 0, 0);

        if (Number.isNaN(birthDate.getTime()) || birthDate >= today) {
            return 'Please enter a valid date of birth.';
        }

        let age = today.getFullYear() - birthDate.getFullYear();

        if (
            today.getMonth() < birthDate.getMonth() ||
            (today.getMonth() === birthDate.getMonth() &&
                today.getDate() < birthDate.getDate())
        ) {
            age--;
        }

        if (age < 18) {
            return 'You must be at least 18 years old to register.';
        }

        if (password.length < 12 || password.length > 72) {
            return 'Password must contain between 12 and 72 characters.';
        }

        if (password !== confirmPassword) {
            return 'Password and confirm password do not match.';
        }

        if (picture) {
            const allowedTypes = [
                'image/jpeg',
                'image/png',
                'image/webp'
            ];

            if (!allowedTypes.includes(picture.type)) {
                return 'Profile picture must be JPG, PNG, or WEBP.';
            }

            if (picture.size > 2 * 1024 * 1024) {
                return 'Profile picture must not exceed 2 MB.';
            }
        }

        return null;
    }

    function initializeRegistration() {
        const $form = $('#registerForm');

        if (!$form.length) {
            return;
        }

        $form.on('submit', async function (event) {
            event.preventDefault();

            $('#registerAlert').empty();

            // Validate before making any API request.
            const validationError = validateRegistrationForm();

            if (validationError) {
                showRegisterAlert(validationError, 'danger');
                return;
            }

            const $button = $('#registerButton');

            $button.prop('disabled', true).text('Creating account...');

            try {
                const formData = new FormData(this);

                const response = await MediAssistAPI.request(
                    '/auth/register',
                    {
                        method: 'POST',
                        body: formData
                    }
                );

                showRegisterAlert(
                    response.message || 'Registration successful. You can now sign in.',
                    'success'
                );

                $form[0].reset();

                setTimeout(function () {
                    window.location.replace('/login');
                }, 2000);

            } catch (error) {
                if (error.status === 422 && error.data?.errors) {
                    const messages = Object.values(error.data.errors);

                    showRegisterAlert(
                        messages.join('\n'),
                        'danger'
                    );
                } else {
                    showRegisterAlert(
                        error.message || 'Unable to complete registration.',
                        'danger'
                    );
                }
            } finally {
                $button.prop('disabled', false).text('Create Account');
            }
        });
    }

    $(document).ready(function () {
        initializeRegistration();
    });

})(jQuery);