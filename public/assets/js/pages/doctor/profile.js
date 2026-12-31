(function ($) {
    'use strict';

    const form = document.getElementById('doctorProfileForm');
    if (!form) {
        return;
    }

    const fields = document.getElementById('doctorProfileFields');
    const saveButton = document.getElementById('saveDoctorProfileButton');
    const cancelButton = document.getElementById('cancelDoctorProfileButton');
    const feedback = document.getElementById('doctorProfileFeedback');
    const passwordForm = document.getElementById('doctorPasswordForm');
    const passwordFeedback =
        document.getElementById('doctorPasswordFeedback');
    const changePasswordButton =
        document.getElementById('doctorChangePasswordButton');
    const profilePictureInput =
        document.getElementById('doctorProfilePictureInput');
    const uploadProfilePictureButton =
        document.getElementById('uploadDoctorProfilePictureButton');
    const profilePictureFeedback =
        document.getElementById('doctorProfilePictureFeedback');
    let savedProfile = null;

    function showFeedback(element, message, type) {
        element.textContent = message;
        element.className = `alert alert-${type}`;
        element.setAttribute('role', type === 'danger' ? 'alert' : 'status');
    }

    function formatDate(value) {
        if (!value) {
            return '—';
        }

        const date = new Date(`${String(value).slice(0, 10)}T00:00:00`);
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
            || 'D';
    }

    function displayProfilePicture(hasPicture) {
        const avatar = document.getElementById('doctorProfileAvatar');
        const image = document.getElementById('doctorProfileAvatarImage');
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
            `${MediAssistAPI.baseURL}/doctors/me/picture?v=${Date.now()}`;
    }

    function showPictureFeedback(message, type) {
        profilePictureFeedback.textContent = message;
        profilePictureFeedback.className = `small mt-2 text-${type}`;
    }

    function renderSpecializations(specializations) {
        const container =
            document.getElementById('doctorProfileSpecializations');
        container.replaceChildren();

        if (!Array.isArray(specializations) || specializations.length === 0) {
            const emptyMessage = document.createElement('span');
            emptyMessage.className = 'text-muted';
            emptyMessage.textContent = 'No specializations listed';
            container.appendChild(emptyMessage);
            return;
        }

        specializations.forEach(specialization => {
            const badge = document.createElement('span');
            badge.className = 'badge';
            badge.textContent = specialization.name || 'Specialization';
            container.appendChild(badge);
        });
    }

    function renderVerificationStatus(status) {
        const element =
            document.getElementById('doctorVerificationStatus');
        const statuses = {
            verified: {
                label: 'Verified',
                className: 'text-bg-success'
            },
            pending: {
                label: 'Verification pending',
                className: 'text-bg-warning'
            },
            rejected: {
                label: 'Verification rejected',
                className: 'text-bg-danger'
            }
        };
        const normalizedStatus = String(status || '').toLowerCase();
        const statusInfo = statuses[normalizedStatus] || {
            label: 'Status unavailable',
            className: 'text-bg-secondary'
        };

        element.textContent = statusInfo.label;
        element.className = `badge ${statusInfo.className}`;
    }

    function populateProfile(profile) {
        const doctor = profile.doctor || {};
        const user = profile.user || {};

        document.getElementById('doctorProfileName').textContent =
            user.name || 'Doctor';
        document.getElementById('doctorProfileAvatar').textContent =
            initials(user.name);
        displayProfilePicture(doctor.has_profile_picture === true);
        uploadProfilePictureButton.textContent =
            doctor.has_profile_picture ? 'Change photo' : 'Upload photo';
        document.getElementById('doctorProfileEmail').textContent =
            user.email || 'No email address';
        document.getElementById('doctorProfilePhone').textContent =
            user.phone || 'Not provided';
        document.getElementById('doctorRegistrationNumber').textContent =
            doctor.registration_number || 'Not provided';
        document.getElementById('doctorProfileCreatedAt').textContent =
            formatDate(user.created_at || doctor.created_at);
        renderVerificationStatus(doctor.verification_status);
        renderSpecializations(profile.specializations);

        document.getElementById('doctorQualification').value =
            doctor.qualification || '';
        document.getElementById('doctorExperienceYears').value =
            doctor.experience_years ?? 0;
        document.getElementById('doctorConsultationFee').value =
            doctor.consultation_fee ?? 0;
        document.getElementById('doctorBio').value = doctor.bio || '';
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
                '/doctors/me/picture',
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
                savedProfile.doctor.has_profile_picture = true;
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
                savedProfile && savedProfile.doctor.has_profile_picture
                    ? 'Change photo'
                    : 'Upload photo';
            profilePictureInput.value = '';
        }
    }

    async function loadProfile() {
        try {
            const response = await MediAssistAPI.request('/doctors/me');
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
                feedback,
                error.message || 'Unable to load your profile. Please try again.',
                'danger'
            );
        }
    }

    async function saveProfile() {
        saveButton.disabled = true;
        cancelButton.disabled = true;
        saveButton.textContent = 'Saving...';
        feedback.classList.add('d-none');

        const payload = {
            qualification:
                document.getElementById('doctorQualification').value.trim(),
            experience_years: Number(
                document.getElementById('doctorExperienceYears').value
            ),
            consultation_fee: document.getElementById(
                'doctorConsultationFee'
            ).value,
            bio: document.getElementById('doctorBio').value.trim() || null
        };

        try {
            const response = await MediAssistAPI.request('/doctors/me', {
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
            showFeedback(feedback, 'Your profile has been updated.', 'success');
        } catch (error) {
            showFeedback(
                feedback,
                error.message || 'Unable to save your profile. Please try again.',
                'danger'
            );
        } finally {
            saveButton.disabled = false;
            cancelButton.disabled = false;
            saveButton.textContent = 'Save changes';
        }
    }

    async function updatePassword() {
        const currentPassword =
            document.getElementById('doctorCurrentPassword').value;
        const newPassword =
            document.getElementById('doctorNewPassword').value;
        const passwordConfirmation =
            document.getElementById('doctorConfirmNewPassword').value;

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
            showFeedback(
                passwordFeedback,
                response.message || 'Password changed. Please sign in again.',
                'success'
            );
            window.setTimeout(() => {
                window.location.replace('/login');
            }, 1500);
        } catch (error) {
            showFeedback(
                passwordFeedback,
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
            qualification: {
                required: true,
                maxlength: 255
            },
            experience_years: {
                required: true,
                digits: true,
                range: [0, 100]
            },
            consultation_fee: {
                required: true,
                number: true,
                min: 0,
                max: 99999999.99
            },
            bio: {
                maxlength: 10000
            }
        },
        messages: {
            qualification: {
                required: 'Enter your qualification.',
                maxlength: 'Qualification cannot exceed 255 characters.'
            },
            experience_years: {
                required: 'Enter your years of experience.',
                digits: 'Enter a whole number.',
                range: 'Enter a value from 0 to 100.'
            },
            consultation_fee: {
                required: 'Enter your consultation fee.',
                number: 'Enter a valid amount.',
                min: 'The consultation fee cannot be negative.',
                max: 'The consultation fee is too high.'
            },
            bio: {
                maxlength: 'Biography cannot exceed 10000 characters.'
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

    $.validator.addMethod(
        'differentFromCurrentPassword',
        function (value, element) {
            return this.optional(element) ||
                value !== document.getElementById(
                    'doctorCurrentPassword'
                ).value;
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
                equalTo: '#doctorNewPassword'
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
