/**
 * Interceptor global: quando um fetch retorna 401 (token expirado/ausente),
 * limpa tokens e redireciona para /logout (que leva ao login).
 *
 * Importante: 403 (proibido) pode ser um caso legítimo de permissões,
 * não necessariamente sessão expirada — não deve forçar logout.
 */
(function () {
    'use strict';
    var originalFetch = window.fetch;
    if (!originalFetch) return;

    function clearAuthStorage() {
        try {
            localStorage.removeItem('mini_passageiros_api_key');
            localStorage.removeItem('token');
            sessionStorage.removeItem('mini_passageiros_api_key');
            sessionStorage.removeItem('token');
        } catch (e) {}
    }

    function fetchInputUrl(input) {
        try {
            if (typeof input === 'string') {
                return input;
            }
            if (input && typeof Request !== 'undefined' && input instanceof Request) {
                return input.url;
            }
            if (input && typeof input.url === 'string') {
                return input.url;
            }
        } catch (e) {}
        return '';
    }

    /** 401 no POST /login é credencial inválida, não sessão expirada. */
    function isLoginRequest(input) {
        var url = fetchInputUrl(input);
        if (!url) {
            return false;
        }
        try {
            var pathname = new URL(url, window.location.origin).pathname;
            return pathname === '/login' || pathname.endsWith('/login');
        } catch (e2) {
            return false;
        }
    }

    function redirectToLogout() {
        var ret = window.location.pathname + window.location.search;
        // Fallback client-side: server-side $_SESSION['redirect_after_login'] é o
        // transporte primário, mas se o cookie de sessão se perder entre /logout
        // e /login (proxy, SameSite estrito, etc.) usamos isto como rede de segurança.
        // TTL curto (5 min) é validado em login.js para evitar voltar a páginas antigas.
        try {
            sessionStorage.setItem(
                'mp_post_login_return',
                JSON.stringify({ url: ret, ts: Date.now() })
            );
        } catch (e) {}
        clearAuthStorage();
        window.location.href = '/logout?return=' + encodeURIComponent(ret);
    }

    window.fetch = function (input, init) {
        return originalFetch.apply(this, arguments).then(function (response) {
            if (response.status === 401 && !isLoginRequest(input)) {
                redirectToLogout();
                return response;
            }
            return response;
        });
    };
})();

