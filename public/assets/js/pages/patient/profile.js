(function ($) {
    'use strict';

    const form = document.getElementById('patientProfileForm');
    if (!form) {
        return;
    }

    const fields = document.getElementById('profileFields');
    const saveButton = document.getElementById('saveProfileButton');
    const cancelButton = document.getElementById('cancelProfileButton');
    const feedback = document.getElementById('profileFeedback');
    const dateOfBirth = document.getElementById('dateOfBirth');
    const passwordForm = document.getElementById('patientPasswordForm');
    const passwordFeedback = document.getElementById('passwordFeedback');
    const changePasswordButton =
        document.getElementById('changePasswordButton');
    const profilePictureInput =
        document.getElementById('profilePictureInput');
    const uploadProfilePictureButton =
        document.getElementById('uploadProfilePictureButton');
    const profilePictureFeedback =
        document.getElementById('profilePictureFeedback');
    let savedProfile = null;

    dateOfBirth.max = new Date().toISOString().slice(0, 10);

    function showFeedback(message, type) {
        feedback.textContent = message;
        feedback.className = `alert alert-${type}`;
        feedback.setAttribute('role', type === 'danger' ? 'alert' : 'status');
    }

    function showPasswordFeedback(message, type) {
        passwordFeedback.textContent = message;
        passwordFeedback.className = `alert alert-${type}`;
        passwordFeedback.setAttribute(
            'role',
            type === 'danger' ? 'alert' : 'status'
        );
    }

    function formatDate(value) {
        if (!value) {
            return '—';
        }

        const date = new Date(`${value.slice(0, 10)}T00:00:00`);
        return Number.isNaN(date.getTime())
            ? '—'
            : new Intl.DateTimeFormat(undefined, {
                year: 'numeric',
                month: 'long',
                day: 'numeric'
            }).format(date);
    }

    function initials(name) {
        const parts = String(name || '')
            .trim()
            .split(/\s+/)
            .filter(Boolean);

        return parts.slice(0, 2).map(part => part[0]).join('').toUpperCase()
            || 'P';
    }

    function displayProfilePicture(hasPicture) {
        const avatar = document.getElementById('profileAvatar');
        const image = document.getElementById('profileAvatarImage');
        avatar.hidden = false;
        image.hidden = true;

        if (!hasPicture) {
            return;
        }

        image.onload = () => {
            image.hidden = false;
            avatar.hidden = true;
        };
        image.onerror = () => {
            image.hidden = true;
            avatar.hidden = false;
        };
        image.src =
            `${MediAssistAPI.baseURL}/patients/me/picture?v=${Date.now()}`;
    }

    function showPictureFeedback(message, type) {
        profilePictureFeedback.textContent = message;
        profilePictureFeedback.className = `small mt-2 text-${type}`;
    }

    function populateProfile(profile) {
        document.getElementById('profileName').textContent =
            profile.name || 'Patient';
        document.getElementById('profileAvatar').textContent =
            initials(profile.name);
        displayProfilePicture(profile.has_profile_picture === true);
        uploadProfilePictureButton.textContent =
            profile.has_profile_picture ? 'Change photo' : 'Upload photo';
        document.getElementById('profileEmail').textContent =
            profile.email || 'No email address';
        document.getElementById('profilePhone').textContent =
            profile.phone || 'Not provided';
        document.getElementById('profileCreatedAt').textContent =
            formatDate(profile.created_at);

        dateOfBirth.value = profile.date_of_birth
            ? profile.date_of_birth.slice(0, 10)
            : '';
        document.getElementById('gender').value = profile.gender || '';
        document.getElementById('emergencyContactName').value =
            profile.emergency_contact_name || '';
        document.getElementById('emergencyContactPhone').value =
            profile.emergency_contact_phone || '';
    }

    async function loadProfile() {
        try {
            const response = await MediAssistAPI.request('/patients/me');
            if (!response.success || !response.data) {
                throw new Error(
                    response.message || 'Unable to load your profile.'
                );
            }

            savedProfile = response.data;
            populateProfile(savedProfile);
            fields.disabled = false;
            saveButton.disabled = false;
            cancelButton.disabled = false;
            uploadProfilePictureButton.disabled = false;
        } catch (error) {
            showFeedback(
                error.message || 'Unable to load your profile. Please try again.',
                'danger'
            );
        }
    }

    async function uploadProfilePicture(file) {
        const allowedTypes = [
            'image/jpeg',
            'image/png',
            'image/webp'
        ];

        if (file.type && !allowedTypes.includes(file.type)) {
            showPictureFeedback(
                'Choose a JPG, PNG or WEBP image.',
                'danger'
            );
            profilePictureInput.value = '';
            return;
        }

        if (file.size > 2 * 1024 * 1024) {
            showPictureFeedback(
                'Profile picture must not exceed 2 MB.',
                'danger'
            );
            profilePictureInput.value = '';
            return;
        }

        const formData = new FormData();
        formData.append('profile_picture', file);
        uploadProfilePictureButton.disabled = true;
        uploadProfilePictureButton.textContent = 'Uploading...';
        showPictureFeedback('', 'muted');

        try {
            const response = await MediAssistAPI.request(
                '/patients/me/picture',
                {
                    method: 'POST',
                    body: formData
                }
            );

            if (!response.success) {
                throw new Error(
                    response.message || 'Unable to upload your photo.'
                );
            }

            if (savedProfile) {
                savedProfile.has_profile_picture = true;
            }
            displayProfilePicture(true);
            showPictureFeedback(
                'Your profile picture has been updated.',
                'success'
            );
        } catch (error) {
            showPictureFeedback(
                error.message || 'Unable to upload your photo. Please try again.',
                'danger'
            );
        } finally {
            uploadProfilePictureButton.disabled = false;
            uploadProfilePictureButton.textContent =
                savedProfile && savedProfile.has_profile_picture
                    ? 'Change photo'
                    : 'Upload photo';
            profilePictureInput.value = '';
        }
    }

    async function saveProfile() {
        saveButton.disabled = true;
        cancelButton.disabled = true;
        saveButton.textContent = 'Saving...';
        feedback.classList.add('d-none');

        const payload = {
            date_of_birth: dateOfBirth.value || null,
            gender: document.getElementById('gender').value || null,
            emergency_contact_name:
                document.getElementById('emergencyContactName').value.trim()
                || null,
            emergency_contact_phone:
                document.getElementById('emergencyContactPhone').value.trim()
                || null
        };

        try {
            const response = await MediAssistAPI.request('/patients/me', {
                method: 'PUT',
                body: JSON.stringify(payload)
            });

            if (!response.success || !response.data) {
                throw new Error(
                    response.message || 'Unable to save your profile.'
                );
            }

            savedProfile = response.data;
            populateProfile(savedProfile);
            showFeedback('Your profile has been updated.', 'success');
        } catch (error) {
            showFeedback(
                error.message || 'Unable to save your profile. Please try again.',
                'danger'
            );
        } finally {
            saveButton.disabled = false;
            cancelButton.disabled = false;
            saveButton.textContent = 'Save changes';
        }
    }

    $.validator.addMethod(
        'validEmergencyPhone',
        function (value, element) {
            if (this.optional(element)) {
                return true;
            }

            const digits = value.replace(/\D/g, '');

            return /^[0-9+\-\s()]+$/.test(value) &&
                digits.length >= 7 &&
                digits.length <= 15;
        },
        'Enter a valid phone number with 7 to 15 digits.'
    );

    const validationOptions = {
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
        }
    };

    $(form).validate({
        ...validationOptions,
        rules: {
            date_of_birth: {
                dateISO: true
            },
            emergency_contact_name: {
                maxlength: 150
            },
            emergency_contact_phone: {
                maxlength: 20,
                validEmergencyPhone: true
            }
        },
        messages: {
            date_of_birth: {
                dateISO: 'Enter a valid date.'
            },
            emergency_contact_name: {
                maxlength: 'Name cannot exceed 150 characters.'
            },
            emergency_contact_phone: {
                maxlength: 'Phone number cannot exceed 20 characters.'
            }
        },
        submitHandler: function (validatedForm, event) {
            event.preventDefault();
            saveProfile();
            return false;
        }
    });

    cancelButton.addEventListener('click', () => {
        if (savedProfile) {
            populateProfile(savedProfile);
        }

        feedback.classList.add('d-none');
    });

    uploadProfilePictureButton.addEventListener('click', () => {
        profilePictureInput.click();
    });

    profilePictureInput.addEventListener('change', () => {
        const [file] = profilePictureInput.files || [];
        if (file) {
            uploadProfilePicture(file);
        }
    });

    async function updatePassword() {
        const currentPassword =
            document.getElementById('currentPassword').value;
        const newPassword = document.getElementById('newPassword').value;
        const passwordConfirmation =
            document.getElementById('confirmNewPassword').value;

        if (newPassword !== passwordConfirmation) {
            showPasswordFeedback(
                'The new password and confirmation do not match.',
                'danger'
            );
            return;
        }

        changePasswordButton.disabled = true;
        changePasswordButton.textContent = 'Updating password...';
        passwordFeedback.classList.add('d-none');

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

            passwordForm.reset();
            showPasswordFeedback(
                response.message || 'Password changed. Please sign in again.',
                'success'
            );
            window.setTimeout(() => {
                window.location.replace('/login');
            }, 1500);
        } catch (error) {
            showPasswordFeedback(
                error.message
                    || 'Unable to update your password. Please try again.',
                'danger'
            );

            if (error.status === 401) {
                window.setTimeout(() => {
                    window.location.replace('/login');
                }, 1000);
            }
        } finally {
            changePasswordButton.disabled = false;
            changePasswordButton.textContent = 'Update password';
        }
    }

    $.validator.addMethod(
        'differentFromCurrentPassword',
        function (value, element) {
            return this.optional(element) ||
                value !== document.getElementById('currentPassword').value;
        },
        'New password must be different from your current password.'
    );

    $(passwordForm).validate({
        ...validationOptions,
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
                equalTo: '#newPassword'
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

    loadProfile();
})(jQuery);