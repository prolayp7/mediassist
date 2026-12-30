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

    function initializeRegistration() {
        const $form = $('#registerForm');

        if (!$form.length) {
            return;
        }

        $.validator.addMethod(
            'nonBlank',
            function (value, element) {
                return this.optional(element) ||
                    String(value ?? '').trim().length > 0;
            },
            'This field is required.'
        );

        $.validator.addMethod(
            'adultDateOfBirth',
            function (value, element) {
                if (this.optional(element)) {
                    return true;
                }

                const parts = value.split('-').map(Number);
                const birthDate = new Date(parts[0], parts[1] - 1, parts[2]);
                const today = new Date();
                today.setHours(0, 0, 0, 0);

                if (
                    parts.length !== 3 ||
                    birthDate.getFullYear() !== parts[0] ||
                    birthDate.getMonth() !== parts[1] - 1 ||
                    birthDate.getDate() !== parts[2] ||
                    birthDate >= today
                ) {
                    return false;
                }

                let age = today.getFullYear() - birthDate.getFullYear();

                if (
                    today.getMonth() < birthDate.getMonth() ||
                    (today.getMonth() === birthDate.getMonth() &&
                        today.getDate() < birthDate.getDate())
                ) {
                    age--;
                }

                return age >= 18;
            },
            'You must be at least 18 years old to register.'
        );

        $.validator.addMethod(
            'validProfilePicture',
            function (value, element) {
                const picture = element.files[0];

                return this.optional(element) ||
                    !picture ||
                    (
                        [
                            'image/jpeg',
                            'image/png',
                            'image/webp'
                        ].includes(picture.type) &&
                        picture.size <= 2 * 1024 * 1024
                    );
            },
            'Profile picture must be JPG, PNG, or WEBP and no larger than 2 MB.'
        );

        $.validator.addMethod(
            'strongPassword',
            function (value, element) {
                return this.optional(element) || (
                    /[a-z]/.test(value) &&
                    /[A-Z]/.test(value) &&
                    /\d/.test(value) &&
                    /[^A-Za-z0-9\s]/.test(value)
                );
            },
            'Password must include an uppercase letter, a lowercase letter, a number, and a symbol.'
        );

        $.validator.addMethod(
            'passwordByteLength',
            function (value, element) {
                if (this.optional(element)) {
                    return true;
                }

                const byteLength = new TextEncoder().encode(value).length;

                return byteLength >= 12 && byteLength <= 72;
            },
            'Password must contain between 12'
        );

        let isSubmitting = false;

        $form.validate({
            rules: {
                first_name: {
                    required: true,
                    nonBlank: true,
                    maxlength: 100
                },
                last_name: {
                    required: true,
                    nonBlank: true,
                    maxlength: 100
                },
                email: {
                    required: true,
                    email: true,
                    remote: {
                        url: `${MediAssistAPI.baseURL}/auth/email-availability`,
                        type: 'get',
                        data: {
                            email: function () {
                                return $('#email').val();
                            }
                        }
                    }
                },
                date_of_birth: {
                    required: true,
                    adultDateOfBirth: true
                },
                gender: {
                    required: true
                },
                address: {
                    required: true,
                    nonBlank: true
                },
                password: {
                    required: true,
                    passwordByteLength: true,
                    strongPassword: true
                },
                confirm_password: {
                    required: true,
                    equalTo: '#password'
                },
                profile_picture: {
                    validProfilePicture: true
                }
            },
            messages: {
                first_name: {
                    required: 'First name is required.',
                    maxlength: 'First name must not exceed 100 characters.'
                },
                last_name: {
                    required: 'Last name is required.',
                    maxlength: 'Last name must not exceed 100 characters.'
                },
                email: {
                    required: 'Email address is required.',
                    email: 'Please enter a valid email address.',
                    remote: 'This email address is already registered or could not be verified.'
                },
                date_of_birth: {
                    required: 'Date of birth is required.'
                },
                gender: {
                    required: 'Please select your gender.'
                },
                address: {
                    required: 'Address is required.'
                },
                password: {
                    required: 'Password is required.',
                    passwordByteLength: 'Password must contain between 12 and 72 bytes.',
                    strongPassword: 'Password must include an uppercase letter, a lowercase letter, a number, and a symbol.'
                },
                confirm_password: {
                    required: 'Please confirm your password.',
                    equalTo: 'Passwords do not match.'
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
                element.siblings('.invalid-feedback').filter(function () {
                    return !this.id;
                }).remove();
                error.insertAfter(element);
            },
            submitHandler: function (form, event) {
                event.preventDefault();

                if (isSubmitting) {
                    return false;
                }

                const $button = $('#registerButton');
                const formData = new FormData(form);

                $('#registerAlert')
                    .addClass('d-none')
                    .removeClass('alert-success alert-danger alert-warning')
                    .empty();

                isSubmitting = true;
                $button.prop('disabled', true).text('Creating account...');

                (async function () {
                    try {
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

                        form.reset();

                        setTimeout(function () {
                            window.location.replace('/login');
                        }, 2000);

                    } catch (error) {
                        if (error.status === 422 && error.data?.errors) {
                            const messages = Object.values(error.data.errors);

                            showRegisterAlert(messages.join('\n'), 'danger');
                        } else {
                            showRegisterAlert(
                                error.message || 'Unable to complete registration.',
                                'danger'
                            );
                        }
                    } finally {
                        isSubmitting = false;
                        $button.prop('disabled', false).text('Create Account');
                    }
                })();

                return false;
            }
        });
    }

    $(document).ready(function () {
        initializeRegistration();
    });

})(jQuery);