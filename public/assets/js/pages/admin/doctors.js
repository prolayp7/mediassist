(function ($) {
    'use strict';

    const state = {
        page: 1,
        perPage: 10,
        search: '',
        status: 'active',
        verification: 'all',
        sort: 'created_at',
        order: 'desc',
        totalPages: 0,
        requestId: 0
    };

    const canManageDoctors =
        window.MEDIASSIST_CAN_MANAGE_DOCTORS === true;
    const tableColumnCount = canManageDoctors ? 10 : 9;
    let searchTimer = null;
    let lastNonDeletedStatus = 'active';

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, character => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        })[character]);
    }

    function showAlert(message, type = 'danger') {
        $('#doctorsAlert')
            .removeClass('d-none alert-danger alert-success alert-warning')
            .addClass(`alert-${type}`)
            .text(message)
            .show();
    }

    function hideAlert() {
        $('#doctorsAlert').addClass('d-none').text('');
    }

    function setDoctorExportAvailability(hasRows) {
        $('#exportDoctorsExcel, #exportDoctorsPdf')
            .prop('disabled', !hasRows);
    }

    function formatDate(value) {
        if (!value) {
            return '—';
        }
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) {
            return escapeHtml(value);
        }
        return date.toLocaleDateString('en-IN', {
            day: '2-digit',
            month: 'short',
            year: 'numeric'
        });
    }

    function renderAccountStatus(doctor) {
        if (doctor.deleted_at) {
            return '<span class="badge text-bg-danger">Deleted</span>';
        }
        const status = String(doctor.status || 'unknown').toLowerCase();
        const badgeClass = {
            active: 'success',
            inactive: 'secondary'
        }[status] || 'warning';
        const label = status.charAt(0).toUpperCase() + status.slice(1);
        return `<span class="badge text-bg-${badgeClass}">${escapeHtml(label)}</span>`;
    }

    function renderVerificationStatus(doctor) {
        const status = String(doctor.verification_status || 'unknown').toLowerCase();
        const badgeClass = {
            verified: 'success',
            pending: 'warning',
            rejected: 'danger'
        }[status] || 'secondary';
        const label = status.charAt(0).toUpperCase() + status.slice(1);
        return `<span class="badge text-bg-${badgeClass}">${escapeHtml(label)}</span>`;
    }

    function renderDoctorAvatar(doctor) {
        const name = String(doctor.name || 'Doctor');
        const initials = name.trim().split(/\s+/).slice(0, 2)
            .map(part => part.charAt(0).toUpperCase()).join('') || 'D';
        const hasPicture = Number(doctor.has_profile_picture) === 1;

        return `
            <span class="rounded-circle bg-light border d-inline-flex
                         align-items-center justify-content-center me-2
                         position-relative overflow-hidden"
                  style="width:40px;height:40px;flex:0 0 40px;">
                <span data-doctor-avatar-fallback
                      class="small fw-semibold">${escapeHtml(initials)}</span>
                ${hasPicture ? `
                    <img data-doctor-picture
                         data-profile-id="${escapeHtml(doctor.doctor_profile_id)}"
                         class="position-absolute top-0 start-0 rounded-circle"
                         style="width:40px;height:40px;object-fit:cover;opacity:0;"
                         alt=""
                         aria-hidden="true"
                         loading="lazy"
                         >
                ` : ''}
            </span>
        `;
    }

    function loadDoctorPictures() {
        const cacheKey = Date.now();

        document.querySelectorAll(
            '#doctorsTableBody img[data-doctor-picture]'
        ).forEach(image => {
            image.addEventListener('load', () => {
                image.style.opacity = '1';
                const fallback =
                    image.parentElement.querySelector(
                        '[data-doctor-avatar-fallback]'
                    );
                if (fallback) {
                    fallback.hidden = true;
                }
            }, { once: true });
            image.addEventListener('error', () => {
                image.remove();
            }, { once: true });

            image.src = `${MediAssistAPI.baseURL}/doctors/${
                encodeURIComponent(image.dataset.profileId)
            }/picture?v=${cacheKey}`;
        });
    }

    function formatFee(value) {
        const fee = Number(value);
        if (!Number.isFinite(fee)) {
            return '—';
        }
        return `₹${fee.toLocaleString('en-IN', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        })}`;
    }

    function renderActions(doctor) {
        const isDeleted = Boolean(doctor.deleted_at);
        const roles = String(doctor.roles || '')
            .split(',')
            .map(role => role.trim().toLowerCase())
            .filter(Boolean);
        const hasOtherRoles = roles.some(role => role !== 'doctor');
        const action = isDeleted ? 'restore' : 'delete';
        const label = isDeleted ? 'Restore' : 'Delete';
        const buttonClass = isDeleted ? 'btn-outline-success' : 'btn-outline-danger';
        const title = hasOtherRoles
            ? 'Accounts with other roles cannot be managed from this list.'
            : label;

        return `
            <button type="button" class="btn btn-sm ${buttonClass}"
                    data-doctor-action="${action}"
                    data-user-id="${escapeHtml(doctor.user_id)}"
                    data-doctor-name="${escapeHtml(doctor.name || 'this doctor')}"
                    title="${escapeHtml(title)}"
                    ${hasOtherRoles ? 'disabled' : ''}>
                ${label}
            </button>
        `;
    }

    function renderDoctorRow(doctor) {
        const specializations = doctor.specializations
            ? escapeHtml(doctor.specializations)
            : '—';
        const experience = doctor.experience_years === null
            || doctor.experience_years === undefined
            ? '—'
            : `${escapeHtml(doctor.experience_years)} years`;

        return `
            <tr>
                <td>
                    <div class="d-flex align-items-center">
                        ${renderDoctorAvatar(doctor)}
                        <div>
                            <div class="fw-semibold">${escapeHtml(doctor.name || '—')}</div>
                            <div class="small text-muted">ID: ${escapeHtml(doctor.user_id)}</div>
                            <div class="small text-muted">
                                Reg: ${escapeHtml(doctor.registration_number || '—')}
                            </div>
                        </div>
                    </div>
                </td>
                <td>
                    <div>${escapeHtml(doctor.email || '—')}</div>
                    <div class="small text-muted">${escapeHtml(doctor.phone || '—')}</div>
                </td>
                <td>${specializations}</td>
                <td>${escapeHtml(doctor.qualification || '—')}</td>
                <td>${experience}</td>
                <td>${formatFee(doctor.consultation_fee)}</td>
                <td>${renderVerificationStatus(doctor)}</td>
                <td>${renderAccountStatus(doctor)}</td>
                <td>${formatDate(doctor.created_at)}</td>
                ${canManageDoctors ? `<td>${renderActions(doctor)}</td>` : ''}
            </tr>
        `;
    }

    function renderLoading() {
        $('#doctorsTableBody').html(`
            <tr><td colspan="${tableColumnCount}"
                    class="text-center py-4 text-muted">Loading doctors...</td></tr>
        `);
    }

    function renderEmpty() {
        const message = state.status === 'deleted'
            ? 'No deleted doctors found.'
            : 'No doctors found.';
        $('#doctorsTableBody').html(`
            <tr><td colspan="${tableColumnCount}"
                    class="text-center py-4 text-muted">${message}</td></tr>
        `);
        $('#doctorPagination').empty();
        $('#doctorRecordInfo').text('Showing 0 records');
        $('#doctorPageInfo').text('Page 0 of 0');
    }

    function renderPagination(meta) {
        const pagination = meta.pagination || {};
        const currentPage = Number(pagination.current_page || 1);
        const totalPages = Number(pagination.total_pages || 0);
        state.totalPages = totalPages;
        $('#doctorPageInfo').text(
            totalPages > 0 ? `Page ${currentPage} of ${totalPages}` : 'Page 0 of 0'
        );

        const $pagination = $('#doctorPagination').empty();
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

    async function loadDoctors() {
        const requestId = ++state.requestId;
        hideAlert();
        setDoctorExportAvailability(false);
        renderLoading();

        const params = new URLSearchParams({
            page: state.page,
            perPage: state.perPage,
            search: state.search,
            status: state.status,
            verification: state.verification,
            sort: state.sort,
            order: state.order
        });

        try {
            const result = await MediAssistAPI.request(`/doctors?${params.toString()}`);
            if (requestId !== state.requestId) {
                return;
            }
            const doctors = Array.isArray(result.data) ? result.data : [];
            const meta = result.meta || {};
            const total = Number(meta.recordsFiltered || 0);
            const totalRecords = Number(meta.recordsTotal || 0);
            setDoctorExportAvailability(total > 0);

            if (doctors.length === 0) {
                renderEmpty();
                return;
            }

            $('#doctorsTableBody').html(doctors.map(renderDoctorRow).join(''));
            loadDoctorPictures();
            const start = ((state.page - 1) * state.perPage) + 1;
            const end = Math.min(start + doctors.length - 1, total);
            $('#doctorRecordInfo').text(
                `Showing ${start} to ${end} of ${total} filtered records (${totalRecords} total)`
            );
            renderPagination(meta);
        } catch (error) {
            if (requestId !== state.requestId) {
                return;
            }
            $('#doctorsTableBody').html(`
                <tr><td colspan="${tableColumnCount}"
                        class="text-center py-4 text-danger">Unable to load doctors.</td></tr>
            `);
            $('#doctorPagination').empty();
            $('#doctorRecordInfo').text('');
            if (error.status === 401) {
                showAlert('Your session has expired. Please sign in again.');
            } else if (error.status === 403) {
                showAlert('You do not have permission to view doctor records.');
            } else {
                showAlert(error.message || 'Unable to load doctors.');
            }
        }
    }

    function exportDoctors(format) {
        const params = new URLSearchParams({
            search: $('#doctorSearch').val().trim(),
            status: $('#doctorStatusFilter').val(),
            verification: $('#doctorVerificationFilter').val(),
            sort: $('#doctorSort').val(),
            order: $('#doctorOrder').val()
        });
        window.location.assign(
            `${MediAssistAPI.baseURL}/doctors/export/${format}?${params.toString()}`
        );
    }

    function updateDeletedToggle() {
        $('#toggleDeletedDoctors').text(
            state.status === 'deleted' ? 'View active doctors' : 'View deleted doctors'
        );
    }

    function initializePage() {
        if (canManageDoctors) {
            updateDeletedToggle();
            $('#toggleDeletedDoctors').on('click', function () {
                if (state.status === 'deleted') {
                    state.status = lastNonDeletedStatus;
                } else {
                    lastNonDeletedStatus = state.status;
                    state.status = 'deleted';
                }
                $('#doctorStatusFilter').val(state.status);
                state.page = 1;
                updateDeletedToggle();
                loadDoctors();
            });

            $('#doctorsTableBody').on('click', '[data-doctor-action]', async function () {
                const $button = $(this);
                const action = $button.attr('data-doctor-action');
                const userId = $button.attr('data-user-id');
                const doctorName = $button.attr('data-doctor-name');
                const isRestore = action === 'restore';

                if (
                    !isRestore
                    && !window.confirm(
                        `Soft-delete ${doctorName}? You can restore this doctor later.`
                    )
                ) {
                    return;
                }

                $button.prop('disabled', true);
                try {
                    const endpoint = `/doctors/${encodeURIComponent(userId)}`
                        + (isRestore ? '/restore' : '');
                    await MediAssistAPI.request(endpoint, {
                        method: isRestore ? 'PATCH' : 'DELETE'
                    });
                    state.page = 1;
                    await loadDoctors();
                } catch (error) {
                    $button.prop('disabled', false);
                    showAlert(
                        error.message || `Unable to ${isRestore ? 'restore' : 'delete'} doctor.`
                    );
                }
            });
        }

        $('#exportDoctorsExcel').on('click', () => exportDoctors('excel'));
        $('#exportDoctorsPdf').on('click', () => exportDoctors('pdf'));

        $('#doctorSearch').on('input', function () {
            clearTimeout(searchTimer);
            setDoctorExportAvailability(false);
            const searchValue = $(this).val().trim();
            searchTimer = setTimeout(() => {
                state.search = searchValue;
                state.page = 1;
                loadDoctors();
            }, 400);
        });

        $('#doctorStatusFilter').on('change', function () {
            state.status = $(this).val();
            if (state.status !== 'deleted') {
                lastNonDeletedStatus = state.status;
            }
            state.page = 1;
            updateDeletedToggle();
            loadDoctors();
        });

        $('#doctorVerificationFilter').on('change', function () {
            state.verification = $(this).val();
            state.page = 1;
            loadDoctors();
        });

        $('#doctorSort, #doctorOrder').on('change', function () {
            state.sort = $('#doctorSort').val();
            state.order = $('#doctorOrder').val();
            state.page = 1;
            loadDoctors();
        });

        $('#doctorPerPage').on('change', function () {
            state.perPage = Number($(this).val());
            state.page = 1;
            loadDoctors();
        });

        $('#doctorPagination').on('click', '[data-page]', function () {
            const page = Number($(this).attr('data-page'));
            if (page < 1 || page > state.totalPages || page === state.page) {
                return;
            }
            state.page = page;
            loadDoctors();
        });

        loadDoctors();
    }

    $(document).ready(initializePage);
})(jQuery);
