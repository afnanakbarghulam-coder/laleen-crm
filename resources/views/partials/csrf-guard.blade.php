@auth
<script>
(function () {
    if (window.LaleenCsrf && window.LaleenCsrf.__initialized) {
        return;
    }

    const CSRF_ENDPOINT = @json(route('csrf.token'));
    const LOGIN_URL = @json(route('login'));
    const SESSION_EXPIRED_MESSAGE = "Your session expired — please sign in again in a new tab, then click Save so you don't lose this booking.";
    const STORAGE_KEY = 'laleen_csrf_token_sync';
    const VISIBILITY_STALE_MS = 15 * 60 * 1000;   // 15 minutes
    const HEARTBEAT_INTERVAL_MS = 25 * 60 * 1000; // 25 minutes
    const MUTATING_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);

    const nativeFetch = window.fetch ? window.fetch.bind(window) : null;
    let currentToken = (function readInitialToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.content) return meta.content;
        const input = document.querySelector('input[name="_token"]');
        return input && input.value ? input.value : @json(csrf_token());
    })();
    let lastRefreshAt = Date.now();
    let inflightRefresh = null;
    let sessionExpiredFlag = false;

    function getToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.content) {
            currentToken = meta.content;
        }
        return currentToken;
    }

    function syncToken(newToken, broadcast = true) {
        if (!newToken || typeof newToken !== 'string') return;
        currentToken = newToken;
        sessionExpiredFlag = false;

        let meta = document.querySelector('meta[name="csrf-token"]');
        if (!meta && document.head) {
            meta = document.createElement('meta');
            meta.setAttribute('name', 'csrf-token');
            document.head.appendChild(meta);
        }
        if (meta) {
            meta.setAttribute('content', newToken);
        }

        if (window.axios && window.axios.defaults && window.axios.defaults.headers && window.axios.defaults.headers.common) {
            window.axios.defaults.headers.common['X-CSRF-TOKEN'] = newToken;
        }

        if (window.jQuery && typeof window.jQuery.ajaxSetup === 'function') {
            window.jQuery.ajaxSetup({
                headers: { 'X-CSRF-TOKEN': newToken }
            });
        }

        document.querySelectorAll('input[name="_token"]').forEach(function (el) {
            el.value = newToken;
        });

        hideSessionExpiredBanner();

        if (broadcast) {
            try {
                localStorage.setItem(STORAGE_KEY, JSON.stringify({ token: newToken, ts: Date.now() }));
            } catch (e) {}
        }
    }

    function hideSessionExpiredBanner() {
        const existing = document.getElementById('laleenSessionExpiredBanner');
        if (existing) {
            existing.remove();
        }
    }

    function showSessionExpiredBanner() {
        sessionExpiredFlag = true;
        if (!document.body) return;

        let banner = document.getElementById('laleenSessionExpiredBanner');
        if (banner) {
            banner.style.display = 'flex';
            return;
        }

        banner = document.createElement('div');
        banner.id = 'laleenSessionExpiredBanner';
        banner.setAttribute('role', 'alert');
        banner.style.cssText = [
            'position:fixed',
            'top:16px',
            'right:16px',
            'z-index:10950',
            'max-width:440px',
            'display:flex',
            'align-items:flex-start',
            'gap:12px',
            'padding:14px 16px',
            'border-radius:14px',
            'background:#1a1114',
            'border:1px solid rgba(229,184,168,0.38)',
            'box-shadow:0 14px 36px rgba(0,0,0,0.55)',
            'color:#f8efe6',
            'font-family:Poppins,system-ui,sans-serif',
            'font-size:12.5px',
            'line-height:1.5'
        ].join(';');

        banner.innerHTML = ''
            + '<div style="flex:1;min-width:0;">'
            + '  <div style="font-weight:600;color:#e5b8a8;margin-bottom:4px;">Session Expired</div>'
            + '  <div style="color:#f4eae6;margin-bottom:10px;">' + SESSION_EXPIRED_MESSAGE + '</div>'
            + '  <a href="' + LOGIN_URL + '" target="_blank" rel="noopener noreferrer" '
            + '     style="display:inline-flex;align-items:center;gap:5px;padding:5px 12px;border-radius:999px;background:rgba(229,184,168,0.16);border:1px solid rgba(229,184,168,0.42);color:#f8efe6;font-size:11.5px;font-weight:600;text-decoration:none;">'
            + '     Sign In in New Tab &#8599;'
            + '  </a>'
            + '</div>'
            + '<button type="button" aria-label="Dismiss" '
            + '   style="background:none;border:none;color:#bfa59d;font-size:18px;line-height:1;cursor:pointer;padding:0 2px;">&times;</button>';

        const closeBtn = banner.querySelector('button');
        if (closeBtn) {
            closeBtn.addEventListener('click', hideSessionExpiredBanner);
        }

        document.body.appendChild(banner);
    }

    async function refresh(force = false) {
        if (!nativeFetch) {
            return { ok: false, expired: false, token: currentToken };
        }
        if (inflightRefresh && !force) {
            return inflightRefresh;
        }

        const run = (async function () {
            try {
                const res = await nativeFetch(CSRF_ENDPOINT, {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });

                const redirectedToLogin = res.redirected && /\/login(\b|\?|#|$)/i.test(res.url || '');
                if (redirectedToLogin || res.status === 401 || res.status === 403) {
                    return { ok: false, expired: true, status: res.status };
                }

                if (!res.ok) {
                    return { ok: false, expired: false, status: res.status };
                }

                const contentType = (res.headers.get('content-type') || '').toLowerCase();
                if (!contentType.includes('application/json')) {
                    return { ok: false, expired: true, status: res.status };
                }

                const data = await res.json().catch(function () { return null; });
                if (data && typeof data.token === 'string' && data.token.length > 0) {
                    lastRefreshAt = Date.now();
                    syncToken(data.token, true);
                    return { ok: true, expired: false, token: data.token };
                }

                return { ok: false, expired: true, status: res.status };
            } catch (e) {
                return { ok: false, expired: false, networkError: true };
            } finally {
                if (inflightRefresh === run) {
                    inflightRefresh = null;
                }
            }
        })();

        inflightRefresh = run;
        return run;
    }

    function resolveUrl(input) {
        try {
            const raw = typeof input === 'string'
                ? input
                : (input && typeof input.url === 'string' ? input.url : String(input));
            return new URL(raw, window.location.origin);
        } catch (e) {
            return null;
        }
    }

    function applyTokenToBody(body, token) {
        if (!body || !token) return body;
        if (typeof FormData !== 'undefined' && body instanceof FormData) {
            if (body.has('_token')) {
                body.set('_token', token);
            }
            return body;
        }
        if (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) {
            if (body.has('_token')) {
                body.set('_token', token);
            }
            return body;
        }
        return body;
    }

    function buildExpiredJsonResponse() {
        return new Response(JSON.stringify({
            success: false,
            session_expired: true,
            message: SESSION_EXPIRED_MESSAGE
        }), {
            status: 401,
            statusText: 'Session Expired',
            headers: { 'Content-Type': 'application/json' }
        });
    }

    if (nativeFetch) {
        window.fetch = async function (input, init) {
            const parsedUrl = resolveUrl(input);
            const isSameOrigin = Boolean(parsedUrl && parsedUrl.origin === window.location.origin);
            const isCsrfEndpoint = Boolean(parsedUrl && parsedUrl.pathname === '/csrf-token');
            const method = String(
                (init && init.method)
                || (input && typeof input === 'object' && input.method)
                || 'GET'
            ).toUpperCase();

            if (!isSameOrigin || isCsrfEndpoint || !MUTATING_METHODS.has(method)) {
                return nativeFetch(input, init);
            }

            const prepareInit = function (token) {
                const nextInit = Object.assign({}, init || {});
                const headers = new Headers(
                    (init && init.headers)
                    || (input && typeof input === 'object' && input.headers ? input.headers : undefined)
                );
                headers.set('X-CSRF-TOKEN', token);
                nextInit.headers = headers;
                if (!nextInit.credentials) {
                    nextInit.credentials = 'same-origin';
                }
                if (nextInit.body) {
                    nextInit.body = applyTokenToBody(nextInit.body, token);
                }
                return nextInit;
            };

            const firstInit = prepareInit(getToken());
            const wantsJson = (firstInit.headers.get('Accept') || '').toLowerCase().includes('application/json')
                || (firstInit.headers.get('X-Requested-With') || '').toLowerCase() === 'xmlhttprequest';

            let response = await nativeFetch(input, firstInit);

            if (response.status === 419) {
                const refreshed = await refresh(true);
                if (refreshed && refreshed.ok && refreshed.token) {
                    const retryInit = prepareInit(refreshed.token);
                    response = await nativeFetch(input, retryInit);
                } else {
                    showSessionExpiredBanner();
                    if (wantsJson) {
                        return buildExpiredJsonResponse();
                    }
                    return response;
                }
            }

            const redirectedToLogin = response.redirected && /\/login(\b|\?|#|$)/i.test(response.url || '');
            if (response.status === 401 || (wantsJson && redirectedToLogin)) {
                showSessionExpiredBanner();
                if (wantsJson) {
                    return buildExpiredJsonResponse();
                }
            }

            return response;
        };
    }

    // Sync jQuery AJAX requests seamlessly whenever jQuery is loaded (either before or after this script)
    function bindJQueryCsrf() {
        if (!window.jQuery || window.jQuery.__laleenCsrfBound) return;
        window.jQuery.__laleenCsrfBound = true;
        if (typeof window.jQuery.ajaxSetup === 'function') {
            window.jQuery.ajaxSetup({
                headers: { 'X-CSRF-TOKEN': getToken() }
            });
        }
        if (typeof window.jQuery.ajaxPrefilter === 'function') {
            window.jQuery.ajaxPrefilter(function (options, originalOptions, jqXHR) {
                const method = String(options.type || options.method || 'GET').toUpperCase();
                if (!MUTATING_METHODS.has(method)) return;
                const parsedUrl = resolveUrl(options.url || '');
                if (!parsedUrl || parsedUrl.origin !== window.location.origin) return;
                jqXHR.setRequestHeader('X-CSRF-TOKEN', getToken());
            });
        }
        window.jQuery(document).ajaxError(function (_evt, jqXHR) {
            if (!jqXHR) return;
            if (jqXHR.status === 419) {
                refresh(true).then(function (r) {
                    if (!r || !r.ok) showSessionExpiredBanner();
                });
            } else if (jqXHR.status === 401) {
                showSessionExpiredBanner();
            }
        });
    }
    bindJQueryCsrf();
    document.addEventListener('DOMContentLoaded', function () {
        bindJQueryCsrf();
        syncToken(getToken(), false);
    });

    // Ensure every standard HTML form carries the freshest CSRF token right on submit
    document.addEventListener('submit', function (event) {
        const form = event.target;
        if (!form || form.tagName !== 'FORM') return;
        const method = String(form.getAttribute('method') || 'GET').toUpperCase();
        if (method === 'GET') return;
        const tokenInput = form.querySelector('input[name="_token"]');
        if (tokenInput) {
            tokenInput.value = getToken();
        }
    }, true);

    // Tab-focus refresh after > 15 min idle (or immediately if session had expired and user signed in in another tab)
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState !== 'visible') return;
        if (sessionExpiredFlag || (Date.now() - lastRefreshAt) >= VISIBILITY_STALE_MS) {
            refresh(true);
        }
    });

    // Cross-tab token sync when user refreshes or signs back in from another tab
    window.addEventListener('storage', function (event) {
        if (event.key !== STORAGE_KEY || !event.newValue) return;
        try {
            const parsed = JSON.parse(event.newValue);
            if (parsed && typeof parsed.token === 'string' && parsed.token.length > 0 && parsed.token !== currentToken) {
                lastRefreshAt = Date.now();
                syncToken(parsed.token, false);
            }
        } catch (e) {}
    });

    // Gentle periodic keep-alive heartbeat (every 25 minutes while tab is active)
    setInterval(function () {
        if (document.visibilityState === 'visible' && !sessionExpiredFlag) {
            refresh(false);
        }
    }, HEARTBEAT_INTERVAL_MS);

    // Sync initial token cleanly across meta/axios/jQuery
    syncToken(currentToken, false);

    window.LaleenCsrf = {
        __initialized: true,
        SESSION_EXPIRED_MESSAGE: SESSION_EXPIRED_MESSAGE,
        getToken: getToken,
        syncToken: syncToken,
        refresh: refresh,
        showSessionExpiredBanner: showSessionExpiredBanner,
        hideSessionExpiredBanner: hideSessionExpiredBanner
    };
})();
</script>
@endauth
