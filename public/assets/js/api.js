const MediAssistAPI = {

    baseURL: '/api/v1',

    async request(endpoint, options = {}) {

        const response = await fetch(this.baseURL + endpoint, {
            ...options,
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                ...(options.headers || {})
            }
        });

        const result = await response.json();

        if (!response.ok) {
            throw new Error(
                result.message || 'Something went wrong.'
            );
        }

        return result;
    }

};