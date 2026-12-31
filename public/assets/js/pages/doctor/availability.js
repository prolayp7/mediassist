(function () {
    'use strict';

    const page = document.getElementById('doctorAvailabilityContent');
    if (!page) {
        return;
    }

    const dayNames = [
        'Sunday',
        'Monday',
        'Tuesday',
        'Wednesday',
        'Thursday',
        'Friday',
        'Saturday'
    ];
    const loading = document.getElementById('doctorAvailabilityLoading');
    const pageError = document.getElementById('doctorAvailabilityError');
    const settingsForm = document.getElementById(
        'doctorAvailabilitySettingsForm'
    );
    const weeklyForm = document.getElementById(
        'doctorWeeklyAvailabilityForm'
    );
    const exceptionsForm = document.getElementById(
        'doctorAvailabilityExceptionsForm'
    );
    const weeklyPeriods = document.getElementById(
        'weeklyAvailabilityPeriods'
    );
    const exceptionsList = document.getElementById(
        'availabilityExceptions'
    );
    const exceptionDateInput = document.getElementById(
        'availabilityExceptionDate'
    );
    const state = {
        weekly: [],
        exceptions: []
    };
    let exceptionRequestId = 0;
    let exceptionsLoading = false;
    let exceptionsReady = false;

    function showFeedback(element, message, isError = false) {
        element.textContent = message;
        element.className = `availability-feedback small mt-3 ${
            isError ? 'text-danger' : 'text-success'
        }`;
    }

    function showPageError(message) {
        pageError.textContent = message;
        pageError.classList.remove('d-none');
    }

    function clearPageError() {
        pageError.textContent = '';
        pageError.classList.add('d-none');
    }

    function localDateValue(date = new Date()) {
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    }

    function makeField(labelText, input, className = 'col-md-3') {
        const wrapper = document.createElement('div');
        wrapper.className = className;

        const label = document.createElement('label');
        label.className = 'form-label';
        label.textContent = labelText;
        label.htmlFor = input.id;
        wrapper.append(label, input);
        return wrapper;
    }

    function createInput(type, value, id, attributes = {}) {
        const input = document.createElement('input');
        input.type = type;
        input.id = id;
        input.className = 'form-control';
        if (value !== null && value !== undefined) {
            const normalized = String(value);
            input.value = type === 'time'
                ? normalized.slice(0, 5)
                : type === 'date'
                    ? normalized.slice(0, 10)
                    : normalized;
        }
        Object.entries(attributes).forEach(([name, attributeValue]) => {
            input.setAttribute(name, String(attributeValue));
        });
        return input;
    }

    function createWeeklyPeriod(period = {}) {
        const row = document.createElement('div');
        row.className = 'availability-period row g-3 align-items-end';

        const id = `period-${Math.random().toString(36).slice(2)}`;
        const daySelect = document.createElement('select');
        daySelect.id = `${id}-day`;
        daySelect.className = 'form-select';
        daySelect.required = true;
        dayNames.forEach((name, day) => {
            const option = document.createElement('option');
            option.value = String(day);
            option.textContent = name;
            daySelect.appendChild(option);
        });
        daySelect.value = String(period.day_of_week ?? 1);

        const startTime = createInput(
            'time',
            period.start_time || '09:00',
            `${id}-start`,
            { required: 'required' }
        );
        const endTime = createInput(
            'time',
            period.end_time || '17:00',
            `${id}-end`,
            { required: 'required' }
        );
        const effectiveFrom = createInput(
            'date',
            period.effective_from || '',
            `${id}-from`
        );
        const effectiveUntil = createInput(
            'date',
            period.effective_until || '',
            `${id}-until`
        );

        row.append(
            makeField('Day', daySelect, 'col-md-2'),
            makeField('Start time', startTime, 'col-md-2'),
            makeField('End time', endTime, 'col-md-2'),
            makeField('Effective from (optional)', effectiveFrom, 'col-md-2'),
            makeField('Effective until (optional)', effectiveUntil, 'col-md-2')
        );

        const removeColumn = document.createElement('div');
        removeColumn.className = 'col-md-2';
        const removeButton = document.createElement('button');
        removeButton.type = 'button';
        removeButton.className = 'btn btn-outline-danger w-100';
        removeButton.textContent = 'Remove';
        removeButton.addEventListener('click', () => {
            row.remove();
            updateEmptyMessages();
        });
        removeColumn.appendChild(removeButton);
        row.appendChild(removeColumn);
        return row;
    }

    function renderWeekly(periods) {
        weeklyPeriods.replaceChildren();
        periods.forEach(period => {
            weeklyPeriods.appendChild(createWeeklyPeriod(period));
        });
        updateEmptyMessages();
    }

    function createExceptionRow(exception = {}) {
        const row = document.createElement('div');
        row.className = 'availability-period row g-3 align-items-end';

        const id = `exception-${Math.random().toString(36).slice(2)}`;
        const type = document.createElement('select');
        type.id = `${id}-type`;
        type.className = 'form-select';
        type.required = true;
        [
            ['closed', 'Closed'],
            ['open', 'Additional opening']
        ].forEach(([value, label]) => {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = label;
            type.appendChild(option);
        });
        type.value = exception.exception_type || 'closed';

        const startTime = createInput(
            'time',
            exception.start_time || '',
            `${id}-start`
        );
        const endTime = createInput(
            'time',
            exception.end_time || '',
            `${id}-end`
        );
        const reason = createInput(
            'text',
            exception.reason || '',
            `${id}-reason`,
            { maxlength: '255', placeholder: 'Optional' }
        );
        reason.classList.add('form-control');

        row.append(
            makeField('Change', type, 'col-md-2'),
            makeField('Start (blank for full-day closure)', startTime, 'col-md-3'),
            makeField('End time', endTime, 'col-md-3'),
            makeField('Reason', reason, 'col-md-2')
        );

        const removeColumn = document.createElement('div');
        removeColumn.className = 'col-md-2';
        const removeButton = document.createElement('button');
        removeButton.type = 'button';
        removeButton.className = 'btn btn-outline-danger w-100';
        removeButton.textContent = 'Remove';
        removeButton.addEventListener('click', () => {
            row.remove();
            updateEmptyMessages();
        });
        removeColumn.appendChild(removeButton);
        row.appendChild(removeColumn);
        return row;
    }

    function renderExceptions(exceptions) {
        exceptionsList.replaceChildren();
        exceptions.forEach(exception => {
            exceptionsList.appendChild(createExceptionRow(exception));
        });
        updateEmptyMessages();
    }

    function updateEmptyMessages() {
        document.getElementById('weeklyAvailabilityEmpty')
            .classList.toggle('d-none', weeklyPeriods.children.length > 0);
        document.getElementById('availabilityExceptionsEmpty')
            .classList.toggle('d-none', exceptionsList.children.length > 0);
    }

    function fillSettings(settings) {
        document.getElementById('availabilityTimezone').value =
            settings?.timezone || 'UTC';
        document.getElementById('availabilityDuration').value =
            settings?.appointment_duration_minutes ?? 30;
        document.getElementById('availabilityBuffer').value =
            settings?.buffer_minutes ?? 0;
        document.getElementById('availabilityActive').checked =
            settings ? Number(settings.is_active) === 1 : true;
    }

    async function loadExceptions() {
        const requestId = ++exceptionRequestId;
        const feedback = document.getElementById(
            'availabilityExceptionsFeedback'
        );
        const addButton = document.getElementById(
            'addAvailabilityException'
        );
        const saveButton = document.getElementById(
            'saveAvailabilityExceptions'
        );
        const reloadButton = document.getElementById(
            'reloadAvailabilityExceptions'
        );
        const requestedDate = exceptionDateInput.value;
        exceptionsLoading = true;
        exceptionsReady = false;
        addButton.disabled = true;
        saveButton.disabled = true;
        reloadButton.disabled = true;
        feedback.textContent = '';
        exceptionsList.setAttribute('aria-busy', 'true');

        try {
            const date = encodeURIComponent(requestedDate);
            const response = await MediAssistAPI.request(
                `/doctors/availability/exceptions?date=${date}`
            );
            if (!response.success || !Array.isArray(response.data)) {
                throw new Error(
                    response.message || 'Unable to load date changes.'
                );
            }
            if (requestId !== exceptionRequestId) {
                return;
            }
            exceptionsReady = true;
            state.exceptions = response.data;
            renderExceptions(state.exceptions);
        } catch (error) {
            if (requestId === exceptionRequestId) {
                showFeedback(
                    feedback,
                    error.message || 'Unable to load date changes.',
                    true
                );
            }
        } finally {
            if (requestId === exceptionRequestId) {
                exceptionsLoading = false;
                addButton.disabled = !exceptionsReady;
                saveButton.disabled = !exceptionsReady;
                reloadButton.disabled = false;
                exceptionsList.removeAttribute('aria-busy');
            }
        }
    }

    async function loadAvailability() {
        clearPageError();
        try {
            const [settingsResponse, weeklyResponse] = await Promise.all([
                MediAssistAPI.request('/doctors/availability/settings'),
                MediAssistAPI.request('/doctors/availability/weekly')
            ]);
            if (!settingsResponse.success || !weeklyResponse.success) {
                throw new Error(
                    settingsResponse.message
                    || weeklyResponse.message
                    || 'Unable to load availability.'
                );
            }
            fillSettings(settingsResponse.data);
            state.weekly = Array.isArray(weeklyResponse.data)
                ? weeklyResponse.data
                : [];
            renderWeekly(state.weekly);
            await loadExceptions();
            loading.classList.add('d-none');
            page.classList.remove('d-none');
        } catch (error) {
            loading.classList.add('d-none');
            showPageError(
                error.message || 'Unable to load your availability.'
            );
        }
    }

    async function saveSettings(event) {
        event.preventDefault();
        if (!settingsForm.reportValidity()) {
            return;
        }

        const button = document.getElementById('saveAvailabilitySettings');
        const feedback = document.getElementById(
            'availabilitySettingsFeedback'
        );
        button.disabled = true;
        feedback.textContent = '';

        try {
            const response = await MediAssistAPI.request(
                '/doctors/availability/settings',
                {
                    method: 'PUT',
                    body: JSON.stringify({
                        timezone: document.getElementById(
                            'availabilityTimezone'
                        ).value.trim(),
                        appointment_duration_minutes: Number(
                            document.getElementById(
                                'availabilityDuration'
                            ).value
                        ),
                        buffer_minutes: Number(
                            document.getElementById(
                                'availabilityBuffer'
                            ).value
                        ),
                        is_active: document.getElementById(
                            'availabilityActive'
                        ).checked
                    })
                }
            );
            if (!response.success) {
                throw new Error(response.message || 'Unable to save settings.');
            }
            showFeedback(
                feedback,
                response.message || 'Appointment settings saved.'
            );
        } catch (error) {
            showFeedback(
                feedback,
                error.message || 'Unable to save appointment settings.',
                true
            );
        } finally {
            button.disabled = false;
        }
    }

    function collectWeeklyPeriods() {
        const rows = Array.from(weeklyPeriods.children);
        const periods = [];

        for (const row of rows) {
            const fields = row.querySelectorAll('select, input');
            const [day, start, end, effectiveFrom, effectiveUntil] = fields;
            if (!start.value || !end.value || start.value >= end.value) {
                start.focus();
                throw new Error(
                    'Each weekly period needs a valid start and end time.'
                );
            }
            if (
                effectiveFrom.value
                && effectiveUntil.value
                && effectiveFrom.value > effectiveUntil.value
            ) {
                effectiveFrom.focus();
                throw new Error(
                    'Effective from cannot be later than effective until.'
                );
            }
            periods.push({
                day_of_week: Number(day.value),
                start_time: start.value,
                end_time: end.value,
                effective_from: effectiveFrom.value || null,
                effective_until: effectiveUntil.value || null
            });
        }
        return periods;
    }

    async function saveWeeklyAvailability(event) {
        event.preventDefault();
        const button = document.getElementById('saveWeeklyAvailability');
        const feedback = document.getElementById(
            'weeklyAvailabilityFeedback'
        );
        let periods;

        try {
            periods = collectWeeklyPeriods();
        } catch (error) {
            showFeedback(feedback, error.message, true);
            return;
        }

        button.disabled = true;
        feedback.textContent = '';
        try {
            const response = await MediAssistAPI.request(
                '/doctors/availability/weekly',
                {
                    method: 'PUT',
                    body: JSON.stringify({ periods })
                }
            );
            if (!response.success || !Array.isArray(response.data)) {
                throw new Error(
                    response.message || 'Unable to save weekly hours.'
                );
            }
            state.weekly = response.data;
            renderWeekly(state.weekly);
            showFeedback(
                feedback,
                response.message || 'Weekly availability saved.'
            );
        } catch (error) {
            showFeedback(
                feedback,
                error.message || 'Unable to save weekly availability.',
                true
            );
        } finally {
            button.disabled = false;
        }
    }

    function collectExceptions() {
        const date = exceptionDateInput.value;
        if (!date) {
            exceptionDateInput.focus();
            throw new Error('Choose a date for these changes.');
        }

        return Array.from(exceptionsList.children).map(row => {
            const [type, start, end, reason] =
                row.querySelectorAll('select, input');
            if (type.value === 'open' && (!start.value || !end.value)) {
                start.focus();
                throw new Error(
                    'Additional opening hours need both a start and end time.'
                );
            }
            if (Boolean(start.value) !== Boolean(end.value)) {
                start.focus();
                throw new Error(
                    'Enter both times for a partial date change, or leave both blank for a full-day closure.'
                );
            }
            if (start.value && start.value >= end.value) {
                start.focus();
                throw new Error('Start time must be earlier than end time.');
            }

            return {
                exception_date: date,
                exception_type: type.value,
                start_time: start.value || null,
                end_time: end.value || null,
                reason: reason.value.trim() || null
            };
        });
    }

    async function saveExceptions(event) {
        event.preventDefault();
        if (exceptionsLoading) {
            return;
        }
        const button = document.getElementById(
            'saveAvailabilityExceptions'
        );
        const addButton = document.getElementById(
            'addAvailabilityException'
        );
        const reloadButton = document.getElementById(
            'reloadAvailabilityExceptions'
        );
        const feedback = document.getElementById(
            'availabilityExceptionsFeedback'
        );
        if (!exceptionsReady) {
            return;
        }
        let exceptions;

        try {
            exceptions = collectExceptions();
        } catch (error) {
            showFeedback(feedback, error.message, true);
            return;
        }

        button.disabled = true;
        addButton.disabled = true;
        reloadButton.disabled = true;
        exceptionDateInput.disabled = true;
        feedback.textContent = '';
        try {
            const date = encodeURIComponent(exceptionDateInput.value);
            const response = await MediAssistAPI.request(
                `/doctors/availability/exceptions?date=${date}`,
                {
                    method: 'PUT',
                    body: JSON.stringify({ exceptions })
                }
            );
            if (!response.success || !Array.isArray(response.data)) {
                throw new Error(
                    response.message || 'Unable to save date changes.'
                );
            }
            state.exceptions = response.data;
            renderExceptions(state.exceptions);
            showFeedback(
                feedback,
                response.message || 'Date-specific changes saved.'
            );
        } catch (error) {
            showFeedback(
                feedback,
                error.message || 'Unable to save date-specific changes.',
                true
            );
        } finally {
            button.disabled = false;
            addButton.disabled = false;
            reloadButton.disabled = false;
            exceptionDateInput.disabled = false;
        }
    }

    exceptionDateInput.value = localDateValue();
    document.getElementById('addAvailabilityPeriod')
        .addEventListener('click', () => {
            weeklyPeriods.appendChild(createWeeklyPeriod());
            updateEmptyMessages();
        });
    document.getElementById('addAvailabilityException')
        .addEventListener('click', () => {
            exceptionsList.appendChild(createExceptionRow());
            updateEmptyMessages();
        });
    exceptionDateInput.addEventListener('change', loadExceptions);
    document.getElementById('reloadAvailabilityExceptions')
        .addEventListener('click', loadExceptions);
    settingsForm.addEventListener('submit', saveSettings);
    weeklyForm.addEventListener('submit', saveWeeklyAvailability);
    exceptionsForm.addEventListener('submit', saveExceptions);

    loadAvailability();
})();
