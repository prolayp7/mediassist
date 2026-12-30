(function ($) {
    'use strict';

    const state = {
        page: 1,
        perPage: 12,
        search: '',
        specialization: '',
        sort: 'name',
        order: 'asc',
        totalPages: 0,
        requestId: 0,
        doctors: new Map()
    };

    const booking = {
        doctor: null,
        slots: [],
        selectedSlot: null,
        timezone: 'UTC',
        slotRequestId: 0,
        idempotencyKey: null,
        payment: null,
        stripe: null,
        cardElement: null,
        isSubmitting: false,
        submitted: false
    };

    let searchTimer = null;

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, character => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        })[character]);
    }

    function showAlert(message) {
        $('#doctorDirectoryAlert')
            .removeClass('d-none alert-success alert-warning')
            .addClass('alert-danger')
            .text(message)
            .show();
    }

    function hideAlert() {
        $('#doctorDirectoryAlert').addClass('d-none').text('');
    }

    function formatFee(value) {
        const fee = Number(value);
        if (!Number.isFinite(fee)) {
            return 'Fee unavailable';
        }

        return `₹${fee.toLocaleString('en-IN', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        })}`;
    }

    function renderDoctor(doctor) {
        const specializations = String(doctor.specializations || '')
            .split(',')
            .map(value => value.trim())
            .filter(Boolean);
        const specializationBadges = specializations.length
            ? specializations.map(name =>
                `<span class="badge rounded-pill text-bg-light border me-1 mb-1">${escapeHtml(name)}</span>`
            ).join('')
            : '<span class="text-muted small">Specialties not listed</span>';
        const experience = Number(doctor.experience_years);
        const experienceText = Number.isFinite(experience)
            ? `${escapeHtml(experience)} ${experience === 1 ? 'year' : 'years'} experience`
            : 'Experience not listed';
        const biography = String(doctor.bio || '').trim();
        const description = biography
            ? `<p class="card-text text-muted small mb-3">${escapeHtml(biography)}</p>`
            : '';

        return `
            <div class="col-md-6 col-xl-4">
                <article class="card h-100 border shadow-sm">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                            <div>
                                <h5 class="card-title mb-1">${escapeHtml(doctor.name || 'Doctor')}</h5>
                                <div class="small text-muted">
                                    ${escapeHtml(doctor.qualification || 'Qualification not listed')}
                                </div>
                            </div>
                            <span class="badge text-bg-success flex-shrink-0">Verified</span>
                        </div>
                        <div class="mb-3">${specializationBadges}</div>
                        ${description}
                        <div class="d-flex justify-content-between align-items-center mt-auto pt-3 border-top">
                            <span class="small text-muted">${experienceText}</span>
                            <strong>${formatFee(doctor.consultation_fee)}</strong>
                        </div>
                        <button type="button"
                                class="btn btn-outline-primary mt-3"
                                data-doctor-id="${escapeHtml(doctor.doctor_profile_id)}">
                            View details &amp; book
                        </button>
                    </div>
                </article>
            </div>
        `;
    }

    function renderLoading() {
        $('#doctorDirectoryCards').html(`
            <div class="col-12 text-center text-muted py-5">Loading doctors...</div>
        `);
    }

    function renderSpecializationOptions(specializations) {
        const $select = $('#doctorDirectorySpecialization');
        const selected = state.specialization;
        $select.empty().append(
            $('<option>', { value: '', text: 'All specialties' })
        );

        (Array.isArray(specializations) ? specializations : []).forEach(item => {
            $select.append(
                $('<option>', {
                    value: String(item.id),
                    text: item.name
                })
            );
        });

        const hasSelectedOption = Array.from($select[0].options)
            .some(option => option.value === selected);
        state.specialization = hasSelectedOption ? selected : '';
        $select.val(state.specialization);
    }

    function renderEmpty() {
        $('#doctorDirectoryCards').html(`
            <div class="col-12 text-center text-muted py-5">
                No verified doctors match your search.
            </div>
        `);
        $('#doctorDirectoryPagination').empty();
        $('#doctorDirectoryRecordInfo').text('Showing 0 doctors');
        $('#doctorDirectoryPageInfo').text('Page 0 of 0');
    }

    function renderPagination(meta) {
        const pagination = meta.pagination || {};
        const currentPage = Number(pagination.current_page || 1);
        const totalPages = Number(pagination.total_pages || 0);
        state.totalPages = totalPages;
        $('#doctorDirectoryPageInfo').text(
            totalPages > 0 ? `Page ${currentPage} of ${totalPages}` : 'Page 0 of 0'
        );

        const $pagination = $('#doctorDirectoryPagination').empty();
        if (totalPages <= 1) {
            return;
        }

        function addPage(label, page, disabled = false, active = false) {
            const $item = $('<li>', {
                class: `page-item${disabled ? ' disabled' : ''}${active ? ' active' : ''}`
            });
            const $button = $('<button>', {
                type: 'button',
                class: 'page-link',
                text: label
            });
            if (!disabled && !active) {
                $button.attr('data-page', page);
            }
            $item.append($button);
            $pagination.append($item);
        }

        addPage('Previous', currentPage - 1, currentPage <= 1);
        for (
            let page = Math.max(1, currentPage - 2);
            page <= Math.min(totalPages, currentPage + 2);
            page++
        ) {
            addPage(String(page), page, false, page === currentPage);
        }
        addPage('Next', currentPage + 1, currentPage >= totalPages);
    }

    function localDateString(date = new Date()) {
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    }

    function resetBookingModal() {
        booking.doctor = null;
        booking.slots = [];
        booking.selectedSlot = null;
        booking.timezone = 'UTC';
        booking.idempotencyKey = null;
        if (booking.cardElement) {
            booking.cardElement.unmount();
        }
        booking.payment = null;
        booking.stripe = null;
        booking.cardElement = null;
        booking.isSubmitting = false;
        booking.submitted = false;
        booking.slotRequestId++;
        $('#doctorBookingAlert').addClass('d-none').text('');
        $('#doctorBookingTimezone').text('');
        $('#doctorBookingSlots').html(`
            <div class="col-12 small text-muted">Loading available times...</div>
        `);
        $('#doctorSelectedSlotInfo').text('');
        $('#doctorBookingReason').val('');
        $('#doctorBookingMode').val('in_person');
        $('#doctorStripePaymentSection').addClass('d-none');
        $('#doctorStripeCardError').text('');
        $('#doctorBookingSubmit')
            .prop('disabled', true)
            .text('Continue to payment');
    }

    function renderDoctorDetails(doctor) {
        const experience = Number(doctor.experience_years);
        const specialties = String(doctor.specializations || '')
            .split(',')
            .map(value => value.trim())
            .filter(Boolean);

        $('#doctorDetailsBookingTitle').text(doctor.name || 'Doctor');
        $('#doctorDetailsBookingSubtitle').text(
            doctor.qualification || 'Qualification not listed'
        );
        $('#doctorBookingExperience').text(
            Number.isFinite(experience)
                ? `${experience} ${experience === 1 ? 'year' : 'years'}`
                : 'Not listed'
        );
        $('#doctorBookingFee').text(formatFee(doctor.consultation_fee));
        $('#doctorBookingBiography').text(
            String(doctor.bio || '').trim() || 'No biography provided.'
        );

        const $specializations = $('#doctorBookingSpecializations').empty();
        if (specialties.length === 0) {
            $specializations.text('Not listed');
        } else {
            specialties.forEach(name => {
                $('<span>', {
                    class: 'badge rounded-pill text-bg-light border me-1 mb-1',
                    text: name
                }).appendTo($specializations);
            });
        }

        const today = localDateString();
        $('#doctorBookingDate').attr('min', today).val(today);
        $('#doctorBookingDate').prop('disabled', false);
    }

    function showBookingAlert(message, variant = 'danger') {
        $('#doctorBookingAlert')
            .removeClass('d-none alert-danger alert-success alert-warning')
            .addClass(`alert-${variant}`)
            .text(message);
    }

    function formatSlotTime(value, timezone) {
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) {
            return 'Time unavailable';
        }

        return new Intl.DateTimeFormat('en-IN', {
            hour: 'numeric',
            minute: '2-digit',
            hour12: true,
            timeZone: timezone
        }).format(date);
    }

    function renderAvailableSlots() {
        const $container = $('#doctorBookingSlots').empty();
        if (booking.slots.length === 0) {
            $container.html(`
                <div class="col-12 small text-muted">
                    No available slots on this date. Try another date.
                </div>
            `);
            return;
        }

        booking.slots.forEach((slot, index) => {
            const start = formatSlotTime(slot.start_at_utc, booking.timezone);
            const end = formatSlotTime(slot.end_at_utc, booking.timezone);
            const selected = booking.selectedSlot === slot;
            const $button = $('<button>', {
                type: 'button',
                class: `btn ${selected ? 'btn-primary' : 'btn-outline-primary'} w-100 doctor-time-slot`,
                text: `${start} - ${end}`,
                'data-slot-index': index,
                'aria-pressed': selected ? 'true' : 'false'
            }).prop('disabled', booking.isSubmitting || booking.submitted);
            $('<div>', { class: 'col-6 col-md-4 col-lg-3' })
                .append($button)
                .appendTo($container);
        });
    }

    async function loadAvailableSlots() {
        if (!booking.doctor) {
            return;
        }

        const date = $('#doctorBookingDate').val();
        if (!date) {
            return;
        }

        const requestId = ++booking.slotRequestId;
        booking.slots = [];
        booking.selectedSlot = null;
        booking.idempotencyKey = null;
        if (booking.cardElement) {
            booking.cardElement.unmount();
        }
        booking.payment = null;
        booking.stripe = null;
        booking.cardElement = null;
        booking.submitted = false;
        $('#doctorStripePaymentSection').addClass('d-none');
        $('#doctorStripeCardError').text('');
        $('#doctorBookingAlert').addClass('d-none').text('');
        $('#doctorSelectedSlotInfo').text('');
        $('#doctorBookingSubmit').prop('disabled', true);
        $('#doctorBookingSlots').html(`
            <div class="col-12 small text-muted">Loading available times...</div>
        `);

        const doctorId = encodeURIComponent(booking.doctor.doctor_profile_id);
        const params = new URLSearchParams({ date });

        try {
            const result = await MediAssistAPI.request(
                `/doctors/${doctorId}/availability/slots?${params.toString()}`
            );
            if (requestId !== booking.slotRequestId) {
                return;
            }

            const availability = result.data || {};
            booking.timezone = availability.timezone || 'UTC';
            booking.slots = Array.isArray(availability.slots)
                ? availability.slots
                : [];
            $('#doctorBookingTimezone').text(
                `Times shown in ${booking.timezone}`
            );
            renderAvailableSlots();
        } catch (error) {
            if (requestId !== booking.slotRequestId) {
                return;
            }
            $('#doctorBookingSlots').empty();
            const message = error.status === 401
                ? 'Your session has expired. Please sign in again.'
                : error.message || 'Unable to load available appointment times.';
            showBookingAlert(
                message,
                error.status === 409 ? 'warning' : 'danger'
            );
        }
    }

    function newIdempotencyKey() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }

        return `${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
    }

    function mountStripeCard(payment) {
        if (typeof window.Stripe !== 'function') {
            throw new Error('Secure card payment could not be loaded. Please refresh and try again.');
        }

        booking.stripe = window.Stripe(payment.publishable_key);
        const elements = booking.stripe.elements();
        booking.cardElement = elements.create('card', {
            hidePostalCode: true
        });
        booking.cardElement.mount('#doctorStripeCard');
        booking.cardElement.on('change', event => {
            $('#doctorStripeCardError').text(event.error?.message || '');
        });
        $('#doctorStripePaymentSection').removeClass('d-none');
        $('#doctorBookingSubmit').text(
            `Pay ${formatFee(payment.amount_minor / 100)}`
        );
    }

    async function submitAppointment() {
        if (
            !booking.doctor
            || !booking.selectedSlot
            || booking.isSubmitting
            || booking.submitted
        ) {
            return;
        }

        booking.isSubmitting = true;
        booking.idempotencyKey ||= newIdempotencyKey();
        const $submit = $('#doctorBookingSubmit');
        $submit.prop('disabled', true).text(
            booking.payment ? 'Processing payment...' : 'Preparing payment...'
        );
        $('#doctorBookingAlert').addClass('d-none').text('');

        try {
            if (!booking.payment) {
                const response = await MediAssistAPI.request('/appointments/hold', {
                    method: 'POST',
                    body: JSON.stringify({
                        availability_slot_id: Number(
                            booking.selectedSlot.availability_slot_id
                        ),
                        consultation_mode: $('#doctorBookingMode').val(),
                        reason_for_visit: $('#doctorBookingReason').val().trim() || null,
                        idempotency_key: booking.idempotencyKey
                    })
                });

                const payment = response.data?.payment;
                if (
                    !payment
                    || !payment.client_secret
                    || !payment.publishable_key
                ) {
                    throw new Error('The server did not return the payment details.');
                }

                mountStripeCard(payment);
                booking.payment = payment;
                $('#doctorBookingDate').prop('disabled', true);
                $('#doctorBookingSlots .doctor-time-slot').prop('disabled', true);
                showBookingAlert(
                    'Your selected time is held for 10 minutes. Enter your card details, then select Pay.',
                    'warning'
                );
                return;
            }

            const { error, paymentIntent } =
                await booking.stripe.confirmCardPayment(
                    booking.payment.client_secret,
                    {
                        payment_method: {
                            card: booking.cardElement
                        }
                    }
                );

            if (error) {
                $('#doctorStripeCardError').text(
                    error.message || 'Card payment could not be completed.'
                );
                return;
            }

            if (paymentIntent?.status === 'succeeded') {
                booking.submitted = true;
                booking.selectedSlot = null;
                booking.cardElement.unmount();
                booking.cardElement = null;
                $('#doctorStripePaymentSection').addClass('d-none');
                renderAvailableSlots();
                $('#doctorSelectedSlotInfo').text('');
                $('#doctorBookingSubmit').prop('disabled', true);
                showBookingAlert(
                    'Payment was received. Your appointment will be confirmed after secure server verification.',
                    'success'
                );
            } else if (paymentIntent?.status === 'processing') {
                booking.submitted = true;
                $('#doctorBookingSubmit').prop('disabled', true);
                showBookingAlert(
                    'Your payment is processing. Do not submit it again; the appointment will be confirmed after server verification.',
                    'warning'
                );
            } else {
                showBookingAlert(
                    'Payment needs another step. Follow the instructions from your bank and try again.',
                    'warning'
                );
            }
        } catch (error) {
            const message = error.status === 401
                ? 'Your session has expired. Please sign in again.'
                : error.message || 'Unable to request this appointment.';
            showBookingAlert(
                message,
                error.status === 409 ? 'warning' : 'danger'
            );
        } finally {
            booking.isSubmitting = false;
            if (!booking.submitted) {
                $submit
                    .prop('disabled', !booking.selectedSlot)
                    .text(
                        booking.payment
                            ? `Pay ${formatFee(booking.payment.amount_minor / 100)}`
                            : 'Continue to payment'
                    );
            }
        }
    }

    async function loadDoctors() {
        const requestId = ++state.requestId;
        hideAlert();
        renderLoading();

        const params = new URLSearchParams({
            page: state.page,
            perPage: state.perPage,
            search: state.search,
            specialization: state.specialization,
            sort: state.sort,
            order: state.order
        });

        try {
            const result = await MediAssistAPI.request(
                `/doctors/directory?${params.toString()}`
            );
            if (requestId !== state.requestId) {
                return;
            }

            const doctors = Array.isArray(result.data) ? result.data : [];
            const meta = result.meta || {};
            state.doctors = new Map(
                doctors.map(doctor => [
                    String(doctor.doctor_profile_id),
                    doctor
                ])
            );
            renderSpecializationOptions(meta.specializations);
            const total = Number(meta.recordsFiltered || 0);
            const totalRecords = Number(meta.recordsTotal || 0);

            if (doctors.length === 0) {
                renderEmpty();
                return;
            }

            $('#doctorDirectoryCards').html(doctors.map(renderDoctor).join(''));
            const start = ((state.page - 1) * state.perPage) + 1;
            const end = Math.min(start + doctors.length - 1, total);
            $('#doctorDirectoryRecordInfo').text(
                `Showing ${start} to ${end} of ${total} matching doctors (${totalRecords} available)`
            );
            renderPagination(meta);
        } catch (error) {
            if (requestId !== state.requestId) {
                return;
            }
            $('#doctorDirectoryCards').html(`
                <div class="col-12 text-center text-danger py-5">
                    Unable to load doctors.
                </div>
            `);
            $('#doctorDirectoryPagination').empty();
            $('#doctorDirectoryRecordInfo').text('');
            $('#doctorDirectoryPageInfo').text('');
            if (error.status === 401) {
                showAlert('Your session has expired. Please sign in again.');
            } else {
                showAlert(error.message || 'Unable to load the doctor directory.');
            }
        }
    }

    function initializePage() {
        $('#doctorDirectorySearch').on('input', function () {
            clearTimeout(searchTimer);
            const search = $(this).val().trim();
            searchTimer = setTimeout(() => {
                state.search = search;
                state.page = 1;
                loadDoctors();
            }, 350);
        });

        $('#doctorDirectorySort, #doctorDirectoryOrder').on('change', function () {
            state.sort = $('#doctorDirectorySort').val();
            state.order = $('#doctorDirectoryOrder').val();
            state.page = 1;
            loadDoctors();
        });

        $('#doctorDirectorySpecialization').on('change', function () {
            state.specialization = $(this).val();
            state.page = 1;
            loadDoctors();
        });

        $('#doctorDirectoryPerPage').on('change', function () {
            state.perPage = Number($(this).val());
            state.page = 1;
            loadDoctors();
        });

        $('#doctorDirectoryPagination').on('click', '[data-page]', function () {
            const page = Number($(this).attr('data-page'));
            if (page < 1 || page > state.totalPages || page === state.page) {
                return;
            }
            state.page = page;
            loadDoctors();
        });

        $('#doctorDirectoryCards').on('click', '[data-doctor-id]', function () {
            const doctor = state.doctors.get(String($(this).attr('data-doctor-id')));
            if (!doctor) {
                showAlert('Unable to find the selected doctor. Refresh the list and try again.');
                return;
            }

            resetBookingModal();
            booking.doctor = doctor;
            renderDoctorDetails(doctor);
            bootstrap.Modal.getOrCreateInstance(
                document.getElementById('doctorDetailsBookingModal')
            ).show();
            loadAvailableSlots();
        });

        $('#doctorBookingDate').on('change', function () {
            if (booking.payment) {
                return;
            }
            loadAvailableSlots();
        });

        $('#doctorBookingSlots').on('click', '[data-slot-index]', function () {
            if (booking.payment) {
                return;
            }
            const slot = booking.slots[Number($(this).attr('data-slot-index'))];
            if (!slot || booking.isSubmitting || booking.submitted) {
                return;
            }

            booking.selectedSlot = slot;
            booking.idempotencyKey = null;
            if (booking.cardElement) {
                booking.cardElement.unmount();
            }
            booking.payment = null;
            booking.stripe = null;
            booking.cardElement = null;
            $('#doctorStripePaymentSection').addClass('d-none');
            $('#doctorStripeCardError').text('');
            $('#doctorBookingAlert').addClass('d-none').text('');
            renderAvailableSlots();
            $('#doctorSelectedSlotInfo').text(
                `Selected: ${formatSlotTime(slot.start_at_utc, booking.timezone)}`
            );
            $('#doctorBookingSubmit')
                .prop('disabled', false)
                .text('Continue to payment');
        });

        $('#doctorBookingSubmit').on('click', submitAppointment);
        $('#doctorDetailsBookingModal').on('hidden.bs.modal', resetBookingModal);

        loadDoctors();
    }

    $(document).ready(initializePage);
})(jQuery);
