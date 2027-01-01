(function () {
    'use strict';

    const pageSizeOptions = new Set([20, 50, 100]);
    const knownErrorCategories = {
        missing_bearer_token: 'Missing bearer token',
        invalid_or_revoked_token: 'Invalid or revoked token',
        expired_token: 'Expired token',
        introspection_unavailable: 'Introspection unavailable',
        introspection_error: 'Introspection error'
    };
    const sensitiveFieldPattern =
        /password|passphrase|secret|token|credential|authorization|cookie|api[_-]?key|email|phone|mobile|address|date[_-]?of[_-]?birth|dob|patient|(?:first|last|full|given|family|user)[_-]?name|name|diagnos|medical|health|ssn|national[_-]?id/i;
    const sensitiveTextFieldPattern =
        /("?(?:password|passphrase|secret|access[_ -]?token|refresh[_ -]?token|token|credential|authorization|cookie|api[_ -]?key|e-?mail|phone|mobile|address|date[_ -]?of[_ -]?birth|dob|patient(?:[_ -]?(?:name|id|record|details|information|data))?|(?:first|last|full|given|family|user)[_ -]?name|name|diagnos\w*|medical(?:[_ -]?(?:record|history|condition))?|health|ssn|national[_ -]?id|mrn)"?\s*[:=]\s*)(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|[^,;\r\n]+)/gi;
    const emailAddressPattern =
        /[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi;
    const logTables = {
        tool: {
            type: 'tool',
            endpoint: '/mcp-audit/tool-logs',
            form: document.getElementById('toolLogsFilters'),
            alert: document.getElementById('toolLogsAlert'),
            alertText: document.getElementById('toolLogsError'),
            retry: document.getElementById('toolLogsRetry'),
            loading: document.getElementById('toolLogsLoading'),
            empty: document.getElementById('toolLogsEmpty'),
            container: document.getElementById('toolLogsTableContainer'),
            table: document.getElementById('toolLogsTable'),
            recordInfo: document.getElementById('toolLogsRecordInfo'),
            pageInfo: document.getElementById('toolLogsPageInfo'),
            pagination: document.getElementById('toolLogsPagination'),
            previous: document.getElementById('toolLogsPrevious'),
            next: document.getElementById('toolLogsNext'),
            pageLabel: document.getElementById('toolLogsPageLabel'),
            perPage: document.getElementById('toolLogsPerPage'),
            apply: document.getElementById('toolLogsApply'),
            state: createState()
        },
        auth: {
            type: 'auth',
            endpoint: '/mcp-audit/auth-logs',
            form: document.getElementById('authLogsFilters'),
            alert: document.getElementById('authLogsAlert'),
            alertText: document.getElementById('authLogsError'),
            retry: document.getElementById('authLogsRetry'),
            loading: document.getElementById('authLogsLoading'),
            empty: document.getElementById('authLogsEmpty'),
            container: document.getElementById('authLogsTableContainer'),
            table: document.getElementById('authLogsTable'),
            recordInfo: document.getElementById('authLogsRecordInfo'),
            pageInfo: document.getElementById('authLogsPageInfo'),
            pagination: document.getElementById('authLogsPagination'),
            previous: document.getElementById('authLogsPrevious'),
            next: document.getElementById('authLogsNext'),
            pageLabel: document.getElementById('authLogsPageLabel'),
            perPage: document.getElementById('authLogsPerPage'),
            apply: document.getElementById('authLogsApply'),
            state: createState()
        }
    };

    function createState() {
        return {
            page: 1,
            perPage: 20,
            total: 0,
            totalPages: 0,
            loading: false,
            loaded: false,
            requestId: 0,
            controller: null,
            records: new Map()
        };
    }

    function element(tagName, text, className) {
        const node = document.createElement(tagName);
        if (text !== undefined && text !== null) {
            node.textContent = String(text);
        }
        if (className) {
            node.className = className;
        }
        return node;
    }

    function appendCell(row, value, className = '') {
        const cell = element('td', value ?? '—', className);
        row.append(cell);
        return cell;
    }

    function formatStatus(status) {
        const normalized = String(status || 'unknown').toLowerCase();
        const variant = normalized === 'success'
            ? 'success'
            : normalized === 'failure'
                ? 'danger'
                : 'secondary';
        const label = normalized === 'success'
            ? 'Success'
            : normalized === 'failure'
                ? 'Failure'
                : humanize(normalized);
        const badge = element('span', label, `badge text-bg-${variant}`);
        badge.setAttribute('aria-label', `Status: ${label}`);
        return badge;
    }

    function humanize(value) {
        const normalized = String(value ?? '').trim();
        if (!normalized) {
            return '—';
        }

        if (Object.hasOwn(knownErrorCategories, normalized)) {
            return knownErrorCategories[normalized];
        }

        return normalized
            .replace(/[_-]+/g, ' ')
            .replace(/\b\w/g, character => character.toUpperCase());
    }

    function formatTimestamp(value) {
        if (typeof value !== 'string' || value.trim() === '') {
            return '—';
        }

        const timestamp = new Date(value);
        if (Number.isNaN(timestamp.getTime())) {
            return 'Invalid timestamp';
        }

        return new Intl.DateTimeFormat('en-IN', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            timeZone: 'UTC',
            timeZoneName: 'short'
        }).format(timestamp);
    }

    function displayValue(value) {
        if (value === null || value === undefined || value === '') {
            return '—';
        }
        if (typeof value === 'object') {
            return '[Structured value]';
        }
        return String(value);
    }

    function getFilters(table) {
        const values = {};
        table.form.querySelectorAll('[name]').forEach(input => {
            values[input.name] = input.value.trim();
        });
        return values;
    }

    function validateFilters(table, filters) {
        const from = filters.date_from || '';
        const to = filters.date_to || '';
        if (from && to && from > to) {
            throw new Error('Start date must be on or before the end date.');
        }

        if (
            table.type === 'tool'
            && filters.user_id
            && (!/^[1-9]\d*$/.test(filters.user_id)
                || !Number.isSafeInteger(Number(filters.user_id)))
        ) {
            throw new Error('Enter a valid positive user ID.');
        }
    }

    function getQuery(table) {
        const query = new URLSearchParams({
            page: String(table.state.page),
            per_page: String(table.state.perPage)
        });

        Object.entries(getFilters(table)).forEach(([key, value]) => {
            if (value) {
                query.set(key, value);
            }
        });

        return query;
    }

    function setLoading(table, isLoading) {
        const state = table.state;
        state.loading = isLoading;
        table.loading.classList.toggle('d-none', !isLoading);
        table.apply.disabled = isLoading;
        table.perPage.disabled = isLoading;
        table.previous.disabled = isLoading || state.page <= 1;
        table.next.disabled =
            isLoading || state.page >= Math.max(1, state.totalPages);
        table.retry.disabled = isLoading;

        if (isLoading) {
            table.empty.classList.add('d-none');
            table.alert.classList.add('d-none');
            table.container.classList.add('d-none');
            table.pagination.classList.add('d-none');
            table.recordInfo.textContent = 'Loading audit records…';
            table.pageInfo.textContent = '';
        }
    }

    function showError(table, message) {
        table.alertText.textContent = message;
        table.alert.classList.remove('d-none');
        table.container.classList.add('d-none');
        table.empty.classList.add('d-none');
        table.pagination.classList.add('d-none');
        table.recordInfo.textContent = '';
        table.pageInfo.textContent = '';
    }

    function errorMessage(error) {
        switch (error.status) {
            case 401:
                window.location.replace('/login');
                return null;
            case 403:
                return 'You do not have permission to view MCP audit records.';
            case 422:
                return 'Some filter values are invalid. Review them and try again.';
            case 429:
                return 'Too many requests. Wait a moment before retrying.';
            case 502:
                return 'The audit reporting service could not be reached.';
            case 503:
                return 'The audit reporting service is unavailable.';
            case 500:
                return 'A server error prevented the audit records from loading.';
            default:
                return 'Unable to load audit records. Please try again.';
        }
    }

    function normalizePagination(value) {
        if (!value || typeof value !== 'object') {
            throw new Error('The audit service returned invalid pagination data.');
        }

        const page = Number(value.page);
        const perPage = Number(value.per_page);
        const total = Number(value.total);
        const totalPages = Number(value.total_pages);
        if (
            !Number.isInteger(page) || page < 1
            || !Number.isInteger(perPage) || !pageSizeOptions.has(perPage)
            || !Number.isInteger(total) || total < 0
            || !Number.isInteger(totalPages) || totalPages < 0
        ) {
            throw new Error('The audit service returned invalid pagination data.');
        }

        return { page, perPage, total, totalPages };
    }

    function updateSummary(type, records) {
        if (type === 'tool') {
            const durations = records
                .map(record => Number(record.execution_time_ms))
                .filter(duration => Number.isFinite(duration) && duration >= 0);
            const successCount = records.filter(
                record => String(record.status).toLowerCase() === 'success'
            ).length;
            const failureCount = records.filter(
                record => String(record.status).toLowerCase() === 'failure'
            ).length;

            document.getElementById('auditSummaryTotal').textContent =
                String(records.length);
            document.getElementById('auditSummarySuccess').textContent =
                String(successCount);
            document.getElementById('auditSummaryFailure').textContent =
                String(failureCount);
            document.getElementById('auditSummaryDuration').textContent =
                durations.length
                    ? `${Math.round(
                        durations.reduce((total, duration) => total + duration, 0)
                        / durations.length
                    )} ms`
                    : '—';
        } else {
            document.getElementById('auditSummaryAuthFailure').textContent =
                String(records.filter(
                    record => String(record.status).toLowerCase() === 'failure'
                ).length);
        }
    }

    function clearSummary(type) {
        const ids = type === 'tool'
            ? [
                'auditSummaryTotal',
                'auditSummarySuccess',
                'auditSummaryFailure',
                'auditSummaryDuration'
            ]
            : ['auditSummaryAuthFailure'];
        ids.forEach(id => {
            document.getElementById(id).textContent = '—';
        });
    }

    function renderToolRow(record, table) {
        const row = document.createElement('tr');
        appendCell(row, displayValue(record.id));
        appendCell(row, displayValue(record.user_id));
        appendCell(row, displayValue(record.tool_name));

        const statusCell = document.createElement('td');
        statusCell.append(formatStatus(record.status));
        row.append(statusCell);

        appendCell(
            row,
            record.error_category
                ? humanize(record.error_category)
                : '—'
        );
        appendCell(
            row,
            record.execution_time_ms === null
                || record.execution_time_ms === undefined
                || record.execution_time_ms === ''
                ? '—'
                : `${displayValue(record.execution_time_ms)} ms`
        );
        appendCell(row, formatTimestamp(record.created_at));

        const actionCell = document.createElement('td');
        const button = element('button', 'View details', 'btn btn-sm btn-outline-primary');
        button.type = 'button';
        button.dataset.auditId = String(record.id ?? '');
        button.setAttribute('aria-label', `View details for audit record ${displayValue(record.id)}`);
        actionCell.append(button);
        row.append(actionCell);

        if (record.id !== null && record.id !== undefined) {
            table.state.records.set(String(record.id), record);
        }

        return row;
    }

    function renderAuthRow(record) {
        const row = document.createElement('tr');
        appendCell(row, displayValue(record.id));

        const statusCell = document.createElement('td');
        statusCell.append(formatStatus(record.status));
        row.append(statusCell);

        appendCell(
            row,
            record.error_category
                ? humanize(record.error_category)
                : '—'
        );
        appendCell(row, formatTimestamp(record.created_at));
        return row;
    }

    function renderResults(table, records, pagination) {
        const state = table.state;
        state.page = pagination.page;
        state.perPage = pagination.perPage;
        state.total = pagination.total;
        state.totalPages = pagination.totalPages;
        table.perPage.value = String(state.perPage);
        state.records.clear();
        table.table.replaceChildren();

        if (records.length === 0) {
            table.container.classList.add('d-none');
            table.pagination.classList.add('d-none');
            table.empty.classList.remove('d-none');
            table.recordInfo.textContent = `Showing 0 of ${state.total} records`;
            table.pageInfo.textContent = 'Page 0 of 0';
            return;
        }

        const fragment = document.createDocumentFragment();
        records.forEach(record => {
            fragment.append(
                table.type === 'tool'
                    ? renderToolRow(record, table)
                    : renderAuthRow(record)
            );
        });
        table.table.append(fragment);
        table.empty.classList.add('d-none');
        table.container.classList.remove('d-none');

        const first = ((state.page - 1) * state.perPage) + 1;
        const last = Math.min(first + records.length - 1, state.total);
        table.recordInfo.textContent =
            `Showing ${first}–${last} of ${state.total} records`;
        table.pageInfo.textContent =
            `Page ${state.page} of ${state.totalPages}`;
        table.pageLabel.textContent =
            `Page ${state.page} of ${state.totalPages}`;
        table.previous.disabled = state.page <= 1;
        table.next.disabled = state.page >= state.totalPages;
        table.pagination.classList.toggle('d-none', state.totalPages <= 1);
    }

    async function loadLogs(table) {
        if (table.state.loading) {
            table.state.controller?.abort();
        }

        const requestId = ++table.state.requestId;
        const controller = new AbortController();
        table.state.controller = controller;
        clearSummary(table.type);
        setLoading(table, true);

        try {
            const response = await MediAssistAPI.request(
                `${table.endpoint}?${getQuery(table).toString()}`,
                { signal: controller.signal }
            );
            if (requestId !== table.state.requestId) {
                return;
            }
            if (
                response.success !== true
                || !Array.isArray(response.data)
            ) {
                throw new Error('The audit service returned an invalid response.');
            }

            const pagination = normalizePagination(response.pagination);
            renderResults(table, response.data, pagination);
            table.state.loaded = true;
            updateSummary(table.type, response.data);
        } catch (error) {
            if (
                requestId !== table.state.requestId
                || error.name === 'AbortError'
            ) {
                return;
            }

            const message = error.status
                ? errorMessage(error)
                : 'Unable to load audit records. Please try again.';
            if (message !== null) {
                showError(table, message);
            }
        } finally {
            if (requestId === table.state.requestId) {
                table.state.controller = null;
                setLoading(table, false);
            }
        }
    }

    function collectSensitiveSafeValue(value) {
        if (Array.isArray(value)) {
            return value.map(collectSensitiveSafeValue);
        }
        if (value && typeof value === 'object') {
            return Object.fromEntries(
                Object.entries(value).map(([key, item]) => [
                    key,
                    sensitiveFieldPattern.test(key)
                        ? '[REDACTED]'
                        : collectSensitiveSafeValue(item)
                ])
            );
        }
        if (typeof value === 'string') {
            return value
                .replace(/Bearer\s+[A-Za-z0-9._~+/=-]+/gi, 'Bearer [REDACTED]')
                .replace(sensitiveTextFieldPattern, '$1[REDACTED]')
                .replace(emailAddressPattern, '[REDACTED]');
        }
        return value;
    }

    function formatDetailsValue(value, unavailableLabel = 'Not available') {
        if (value === null || value === undefined || value === '') {
            return unavailableLabel;
        }

        let normalized = value;
        if (typeof value === 'string') {
            try {
                normalized = JSON.parse(value);
            } catch {
                return String(collectSensitiveSafeValue(value));
            }
        }

        try {
            return JSON.stringify(collectSensitiveSafeValue(normalized), null, 2);
        } catch {
            return 'Unable to display this value.';
        }
    }

    function formatArguments(value) {
        let normalized = value;
        if (typeof value === 'string') {
            try {
                normalized = JSON.parse(value);
            } catch {
                return formatDetailsValue(value);
            }
        }

        if (
            normalized
            && typeof normalized === 'object'
            && !Array.isArray(normalized)
            && Object.keys(normalized).length === 0
        ) {
            return 'No arguments recorded';
        }

        return formatDetailsValue(value);
    }

    function addDetail(fields, label, value) {
        fields.append(element('dt', label, 'col-sm-4 text-muted'));
        fields.append(element('dd', value, 'col-sm-8 text-break'));
    }

    function showToolDetails(record) {
        const fields = document.getElementById('toolAuditDetailsFields');
        fields.replaceChildren();
        addDetail(fields, 'Audit ID', displayValue(record.id));
        addDetail(fields, 'User ID', displayValue(record.user_id));
        addDetail(fields, 'Tool name', displayValue(record.tool_name));
        addDetail(fields, 'Execution status', humanize(record.status));
        addDetail(
            fields,
            'Error category',
            record.error_category
                ? humanize(record.error_category)
                : 'Not available'
        );
        addDetail(
            fields,
            'Execution time',
            record.execution_time_ms === null
                || record.execution_time_ms === undefined
                || record.execution_time_ms === ''
                ? 'Not available'
                : `${displayValue(record.execution_time_ms)} ms`
        );
        addDetail(fields, 'Timestamp (UTC)', formatTimestamp(record.created_at));
        document.getElementById('toolAuditArguments').textContent =
            formatArguments(record.arguments_json);
        document.getElementById('toolAuditResult').textContent =
            formatDetailsValue(record.result_summary, 'Not recorded');

        bootstrap.Modal
            .getOrCreateInstance(
                document.getElementById('toolAuditDetailsModal')
            )
            .show();
    }

    function applyFilters(table) {
        const filters = getFilters(table);
        try {
            validateFilters(table, filters);
        } catch (error) {
            showError(table, error.message);
            return;
        }

        table.state.page = 1;
        void loadLogs(table);
    }

    function initializeTable(table) {
        table.form.addEventListener('submit', event => {
            event.preventDefault();
            applyFilters(table);
        });
        table.form.addEventListener('reset', () => {
            window.setTimeout(() => {
                table.state.page = 1;
                void loadLogs(table);
            }, 0);
        });
        table.perPage.addEventListener('change', () => {
            const perPage = Number(table.perPage.value);
            if (!pageSizeOptions.has(perPage)) {
                table.perPage.value = String(table.state.perPage);
                return;
            }
            table.state.perPage = perPage;
            table.state.page = 1;
            void loadLogs(table);
        });
        table.retry.addEventListener('click', () => {
            void loadLogs(table);
        });
        table.previous.addEventListener('click', () => {
            if (!table.state.loading && table.state.page > 1) {
                table.state.page -= 1;
                void loadLogs(table);
            }
        });
        table.next.addEventListener('click', () => {
            if (
                !table.state.loading
                && table.state.page < table.state.totalPages
            ) {
                table.state.page += 1;
                void loadLogs(table);
            }
        });
    }

    function initializeDetails() {
        logTables.tool.table.addEventListener('click', event => {
            const button = event.target.closest('[data-audit-id]');
            if (!button || !logTables.tool.table.contains(button)) {
                return;
            }
            const record = logTables.tool.state.records.get(
                button.dataset.auditId
            );
            if (record) {
                showToolDetails(record);
            }
        });
    }

    function initialize() {
        Object.values(logTables).forEach(initializeTable);
        initializeDetails();

        document.getElementById('mcpAuditTabs').addEventListener(
            'shown.bs.tab',
            event => {
                if (
                    event.target.id === 'authLogsTab'
                    && !logTables.auth.state.loaded
                    && !logTables.auth.state.loading
                ) {
                    void loadLogs(logTables.auth);
                }
            }
        );

        void loadLogs(logTables.tool);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize, {
            once: true
        });
    } else {
        initialize();
    }
})();
