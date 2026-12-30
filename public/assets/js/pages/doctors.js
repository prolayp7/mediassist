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
        requestId: 0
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

        loadDoctors();
    }

    $(document).ready(initializePage);
})(jQuery);
