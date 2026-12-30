const MediAssistAPI = {

    baseURL: '/api/v1',

    csrfToken: null,

    setCsrfToken(token) {
        this.csrfToken = token;
    },

    async initializeCsrf() {

        const response = await fetch(
            `${this.baseURL}/auth/csrf`,
            {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json'
                }
            }
        );

        const result = await response.json();

        if (!response.ok || !result.success) {
            throw new Error(
                result.message || 'Unable to initialize CSRF protection.'
            );
        }

        this.setCsrfToken(result.csrf_token);

        return result.csrf_token;
    },

    async request(endpoint, options = {}) {

        const method = (options.method || 'GET').toUpperCase();

        const headers = {
            'Accept': 'application/json',
            ...(options.headers || {})
        };

        const isFormData = options.body instanceof FormData;

        if (options.body !== undefined && !isFormData) {
            headers['Content-Type'] = 'application/json';
        }

        const csrfRequired = !['GET', 'HEAD', 'OPTIONS'].includes(method);

        if (csrfRequired) {

            if (!this.csrfToken) {
                await this.initializeCsrf();
            }

            headers['X-CSRF-Token'] = this.csrfToken;
        }

        const response = await fetch(
            `${this.baseURL}${endpoint}`,
            {
                ...options,
                method,
                credentials: 'same-origin',
                headers
            }
        );

        let result = {};

        try {
            result = await response.json();
        } catch (error) {
            throw new Error('Invalid server response.');
        }

        if (!response.ok) {

            const apiError = new Error(
                result.message || 'Something went wrong.'
            );

            apiError.status = response.status;
            apiError.data = result;

            throw apiError;
        }

        return result;
    }

};