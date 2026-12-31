/**
 * public/js/csrf.js
 * 동일 출처 상태 변경 fetch 요청에 X-CSRF-Token 헤더를 자동 첨부한다.
 */
(function () {
    if (window.__ssgCsrfWrapped) return;
    window.__ssgCsrfWrapped = true;

    window.getCsrfToken = function () {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
    };

    var origFetch = window.fetch;
    if (typeof origFetch !== 'function') return;

    window.fetch = function (input, init) {
        var opts = init ? Object.assign({}, init) : {};
        var method = (opts.method || (input && input.method) || 'GET').toUpperCase();

        if (method === 'POST' || method === 'PUT' || method === 'DELETE' || method === 'PATCH') {
            var urlStr = typeof input === 'string' ? input : (input && input.url ? input.url : '');
            var isSameOrigin = false;
            try {
                var parsed = new URL(urlStr, window.location.origin);
                isSameOrigin = parsed.origin === window.location.origin;
            } catch (e) {
                isSameOrigin = urlStr.indexOf('/') === 0;
            }

            if (isSameOrigin) {
                var token = window.getCsrfToken();
                if (token) {
                    var headers = new Headers(opts.headers || (input && input.headers) || {});
                    if (!headers.has('X-CSRF-Token')) {
                        headers.set('X-CSRF-Token', token);
                    }
                    opts.headers = headers;
                }
            }
        }
        return origFetch.call(this, input, opts);
    };
})();
