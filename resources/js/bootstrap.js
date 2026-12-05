import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

const csrfMeta = document.querySelector('meta[name="csrf-token"]');
if (csrfMeta && csrfMeta.content) {
    window.axios.defaults.headers.common['X-CSRF-TOKEN'] = csrfMeta.content;
}

window.axios.interceptors.request.use((config) => {
    const liveToken = window.LaleenCsrf?.getToken?.()
        || document.querySelector('meta[name="csrf-token"]')?.content
        || null;
    if (liveToken) {
        config.headers = config.headers || {};
        config.headers['X-CSRF-TOKEN'] = liveToken;
    }
    return config;
});

window.axios.interceptors.response.use(
    (response) => response,
    async (error) => {
        const status = error?.response?.status;
        const originalConfig = error?.config;

        if (status === 419 && originalConfig && !originalConfig.__laleenCsrfRetried) {
            originalConfig.__laleenCsrfRetried = true;
            if (window.LaleenCsrf && typeof window.LaleenCsrf.refresh === 'function') {
                const refreshed = await window.LaleenCsrf.refresh(true);
                if (refreshed?.ok && refreshed.token) {
                    originalConfig.headers = originalConfig.headers || {};
                    originalConfig.headers['X-CSRF-TOKEN'] = refreshed.token;
                    return window.axios(originalConfig);
                }
                window.LaleenCsrf.showSessionExpiredBanner?.();
                error.response.data = {
                    success: false,
                    session_expired: true,
                    message: window.LaleenCsrf.SESSION_EXPIRED_MESSAGE,
                };
            }
        } else if (status === 401 && window.LaleenCsrf?.showSessionExpiredBanner) {
            window.LaleenCsrf.showSessionExpiredBanner();
        }

        return Promise.reject(error);
    }
);
