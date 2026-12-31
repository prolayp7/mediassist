(function ($) {
    'use strict';

    const form = document.getElementById('adminPasswordForm');
    if (!form) {
        return;
    }

    const feedback = document.getElementById('adminPasswordFeedback');
    const submitButton =
        document.getElementById('adminChangePasswordButton');

    function showFeedback(message, type) {
        feedback.textContent = message;
        feedback.className = `alert alert-${type}`;
        feedback.setAttribute('role', type === 'danger' ? 'alert' : 'status');
    }

    async function updatePassword() {
        const currentPassword =
            document.getElementById('adminCurrentPassword').value;
        const newPassword =
            document.getElementById('adminNewPassword').value;
        const passwordConfirmation =
            document.getElementById('adminConfirmNewPassword').value;

        submitButton.disabled = true;
        submitButton.textContent = 'Updating password...';
        feedback.classList.add('d-none');

        try {
            const response = await MediAssistAPI.request(
                '/auth/change-password',
                {
                    method: 'POST',
                    body: JSON.stringify({
                        current_password: currentPassword,
                        new_password: newPassword,
                        new_password_confirmation: passwordConfirmation
                    })
                }
            );

            if (!response.success) {
                throw new Error(
                    response.message || 'Unable to update your password.'
                );
            }

            form.reset();
            showFeedback(
                response.message || 'Password changed. Please sign in again.',
                'success'
            );
            window.setTimeout(() => {
                window.location.replace('/login');
            }, 1500);
        } catch (error) {
            showFeedback(
                error.message || 'Unable to update your password. Please try again.',
                'danger'
            );

            if (error.status === 401) {
                window.setTimeout(() => {
                    window.location.replace('/login');
                }, 1000);
            }
        } finally {
            submitButton.disabled = false;
            submitButton.textContent = 'Update password';
        }
    }

    $.validator.addMethod(
        'differentFromCurrentPassword',
        function (value, element) {
            return this.optional(element) ||
                value !== document.getElementById(
                    'adminCurrentPassword'
                ).value;
        },
        'New password must be different from your current password.'
    );

    $(form).validate({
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
        rules: {
            current_password: {
                required: true
            },
            new_password: {
                required: true,
                minlength: 12,
                differentFromCurrentPassword: true
            },
            new_password_confirmation: {
                required: true,
                minlength: 12,
                equalTo: '#adminNewPassword'
            }
        },
        messages: {
            current_password: {
                required: 'Enter your current password.'
            },
            new_password: {
                required: 'Enter a new password.',
                minlength: 'Use at least 12 characters.'
            },
            new_password_confirmation: {
                required: 'Confirm your new password.',
                minlength: 'Use at least 12 characters.',
                equalTo: 'Passwords do not match.'
            }
        },
        submitHandler: function (validatedForm, event) {
            event.preventDefault();
            updatePassword();
            return false;
        }
    });
})(jQuery);
