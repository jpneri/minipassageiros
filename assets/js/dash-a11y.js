/**
 * Aplica preferências de acessibilidade (GET /auth/me + cache localStorage mp_a11y_v1).
 * Expõe window.MiniPassageirosA11y.applyAccessibility(acc, opts) para uso após PATCH em Configurações.
 */
(function () {
    'use strict';

    /**
     * Chave base do cache localStorage. Quando o utilizador tem um perfil-criança
     * ativo (modelo "Tutor + perfis-criança"), a chave passa a ser
     * `mp_a11y_v1:p<perfil_ativo_id>`, garantindo que cada criança tem o seu
     * próprio tema/fonte mesmo quando ainda não há resposta de `/auth/me`.
     * Tutores sem perfil ativo (e professores/admin/aluno legados) continuam
     * a usar a chave global `mp_a11y_v1` — sem alteração de comportamento.
     */
    var LS_BASE = 'mp_a11y_v1';
    var PENDING_MAX_MS = 60 * 60 * 1000;
    /** Não sobrescrever cache local com GET /auth/me logo após o utilizador alterar tema/texto (corrige voltar + servidor ainda desatualizado). */
    var RECENT_LOCAL_WIN_MS = 5 * 60 * 1000;
    var lastAccessibility = {
        modoVisualizacao: 'Claro',
        tamanhoTexto: 'Médio'
    };

    function getToken() {
        try {
            var body = document.body;
            if (body && body.dataset && body.dataset.sessionApiToken) {
                var fromBody = String(body.dataset.sessionApiToken || '').trim();
                if (fromBody) return fromBody;
            }
            return (
                sessionStorage.getItem('mini_passageiros_api_key') ||
                localStorage.getItem('mini_passageiros_api_key') ||
                localStorage.getItem('token') ||
                sessionStorage.getItem('token') ||
                ''
            );
        } catch (e) {
            return '';
        }
    }

    /**
     * Descodifica o payload do JWT em base64url, sem validar assinatura
     * (a validação é feita pelo back-end em cada request). Usado só para
     * extrair `perfil_ativo_id` e namespacing da chave de cache local.
     */
    function decodeJwtPayload(token) {
        if (!token || typeof token !== 'string') return null;
        var parts = token.split('.');
        if (parts.length < 2) return null;
        try {
            var b64 = parts[1].replace(/-/g, '+').replace(/_/g, '/');
            var pad = b64.length % 4;
            if (pad === 2) b64 += '==';
            else if (pad === 3) b64 += '=';
            else if (pad !== 0) return null;
            var json = decodeURIComponent(
                atob(b64).split('').map(function (c) {
                    return '%' + ('00' + c.charCodeAt(0).toString(16)).slice(-2);
                }).join('')
            );
            var obj = JSON.parse(json);
            return (obj && typeof obj === 'object') ? obj : null;
        } catch (e) {
            return null;
        }
    }

    function activePerfilId() {
        var payload = decodeJwtPayload(getToken());
        if (!payload) return null;
        if (payload.data && payload.data.perfil_ativo_id != null) return payload.data.perfil_ativo_id;
        if (payload.perfil_ativo_id != null) return payload.perfil_ativo_id;
        return null;
    }

    function lsKey() {
        var pid = activePerfilId();
        return pid ? (LS_BASE + ':p' + pid) : LS_BASE;
    }

    function apiBase() {
        return String(window.location.origin || '').replace(/\/$/, '');
    }

    function fontFromTamanho(t) {
        if (t === 'Pequeno') {
            return 'sm';
        }
        if (t === 'Grande') {
            return 'lg';
        }
        return 'md';
    }

    function effectiveThemeFromModo(modo) {
        if (modo === 'Escuro') {
            return 'dark';
        }
        if (modo === 'Auto') {
            try {
                return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
            } catch (e) {
                return 'light';
            }
        }
        return 'light';
    }

    /**
     * Lê o objecto cache da chave activa (perfil-criança quando há
     * `perfil_ativo_id`; caso contrário a chave base). Não faz fallback
     * entre chaves — isto seria perigoso para `pendingServerSync` /
     * `updatedAt`, que pertencem ao estado do perfil corrente. O fallback
     * só é feito no boot (em `loadCacheSync` e `mp-a11y-boot.js`) para
     * evitar o primeiro paint sem dados quando o perfil estreia.
     */
    function readLsObject() {
        try {
            var raw = localStorage.getItem(lsKey());
            if (!raw) {
                return {};
            }
            var o = JSON.parse(raw);
            return o && typeof o === 'object' ? o : {};
        } catch (e) {
            return {};
        }
    }

    function syncThemeColorMeta(eff) {
        var content = eff === 'dark' ? '#0f172a' : '#ffffff';
        var m = document.querySelector('meta[name="theme-color"]');
        if (!m) {
            try {
                m = document.createElement('meta');
                m.setAttribute('name', 'theme-color');
                var head = document.head || document.getElementsByTagName('head')[0];
                if (!head) {
                    return;
                }
                head.appendChild(m);
            } catch (e) {
                return;
            }
        }
        try {
            m.setAttribute('content', content);
        } catch (e) {}
    }

    /**
     * @param {object} acc — preferencias.acessibilidade
     * @param {{ clearPending?: boolean, setPending?: boolean }} [opts]
     */
    function applyAccessibility(acc, opts) {
        opts = opts || {};
        if (!acc || typeof acc !== 'object') {
            acc = {};
        }
        var modo = acc.modoVisualizacao || 'Claro';
        var tam = acc.tamanhoTexto || 'Médio';
        lastAccessibility = { modoVisualizacao: modo, tamanhoTexto: tam };

        var eff = effectiveThemeFromModo(modo);
        var el = document.documentElement;
        el.setAttribute('data-mp-font', fontFromTamanho(tam));
        el.setAttribute('data-mp-theme', eff);
        el.setAttribute('data-mp-mode', modo);
        syncThemeColorMeta(eff);

        var prev = readLsObject();
        var nextPending = false;
        var nextPendingSince = 0;
        if (opts.clearPending) {
            nextPending = false;
        } else if (opts.setPending) {
            nextPending = true;
            nextPendingSince = Date.now();
        } else {
            nextPending = !!prev.pendingServerSync;
            nextPendingSince = typeof prev.pendingSince === 'number' ? prev.pendingSince : 0;
        }

        var payload = {
            modoVisualizacao: modo,
            tamanhoTexto: tam,
            effectiveTheme: eff,
            updatedAt: Date.now()
        };
        if (nextPending) {
            payload.pendingServerSync = true;
            payload.pendingSince = nextPendingSince || Date.now();
        }

        try {
            localStorage.setItem(lsKey(), JSON.stringify(payload));
        } catch (e) {}
    }

    function clearPreferencePending() {
        try {
            var o = readLsObject();
            if (!Object.keys(o).length) {
                return;
            }
            delete o.pendingServerSync;
            delete o.pendingSince;
            localStorage.setItem(lsKey(), JSON.stringify(o));
        } catch (e) {}
    }

    function applyFromCacheObject(c) {
        if (!c || typeof c !== 'object') {
            return;
        }
        applyAccessibility({
            modoVisualizacao: c.modoVisualizacao || 'Claro',
            tamanhoTexto: c.tamanhoTexto || 'Médio'
        });
    }

    function loadCacheSync() {
        try {
            var key = lsKey();
            var raw = localStorage.getItem(key);
            // Fallback: se ainda não há cache para o perfil ativo, herda da chave
            // base (do tutor). Evita um primeiro paint sem dados quando o utilizador
            // estreia o perfil — ao mesmo tempo, o `fetchAndApply()` que corre logo
            // a seguir vai pôr a chave do perfil em sincronia com o servidor.
            if (!raw && key !== LS_BASE) {
                raw = localStorage.getItem(LS_BASE);
            }
            if (!raw) {
                applyAccessibility({});
                return;
            }
            applyFromCacheObject(JSON.parse(raw));
        } catch (e) {
            applyAccessibility({});
        }
    }

    function shouldSkipNetworkA11y() {
        try {
            var c = readLsObject();
            if (!c.pendingServerSync) {
                return false;
            }
            if (Date.now() - (c.pendingSince || 0) > PENDING_MAX_MS) {
                return false;
            }
            return true;
        } catch (e) {
            return false;
        }
    }

    function shouldPreferLocalOverNetwork(serverAcc) {
        try {
            if (!serverAcc || typeof serverAcc !== 'object') {
                return false;
            }
            var local = readLsObject();
            var lu = typeof local.updatedAt === 'number' ? local.updatedAt : 0;
            if (!lu || Date.now() - lu > RECENT_LOCAL_WIN_MS) {
                return false;
            }
            var lm = local.modoVisualizacao;
            var sm = serverAcc.modoVisualizacao || 'Claro';
            var lt = local.tamanhoTexto;
            var st = serverAcc.tamanhoTexto || 'Médio';
            if (lm && lm !== sm) {
                return true;
            }
            if (lt && lt !== st) {
                return true;
            }
        } catch (e) {}
        return false;
    }

    function fetchAndApply() {
        var token = getToken();
        var base = apiBase();
        if (!token || !base) {
            return;
        }
        fetch(base + '/api/v1/auth/me', {
            method: 'GET',
            headers: {
                Accept: 'application/json',
                Authorization: 'Bearer ' + token
            }
        })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { res: res, data: data };
                });
            })
            .then(function (pair) {
                var data = pair.data;
                if (
                    !pair.res.ok ||
                    !data ||
                    !data.success ||
                    !data.data ||
                    !data.data.preferencias ||
                    !data.data.preferencias.acessibilidade
                ) {
                    return;
                }
                if (shouldSkipNetworkA11y()) {
                    return;
                }
                if (shouldPreferLocalOverNetwork(data.data.preferencias.acessibilidade)) {
                    return;
                }
                applyAccessibility(data.data.preferencias.acessibilidade, { clearPending: true });
            })
            .catch(function () {});
    }

    var mql;
    try {
        mql = window.matchMedia('(prefers-color-scheme: dark)');
    } catch (e) {
        mql = null;
    }

    function onSchemeChange() {
        if (lastAccessibility.modoVisualizacao === 'Auto') {
            applyAccessibility(lastAccessibility);
        }
    }

    if (mql && typeof mql.addEventListener === 'function') {
        mql.addEventListener('change', onSchemeChange);
    } else if (mql && typeof mql.addListener === 'function') {
        mql.addListener(onSchemeChange);
    }

    try {
        if (typeof document !== 'undefined' && document.documentElement) {
            loadCacheSync();
        }
    } catch (e) {}

    document.addEventListener('DOMContentLoaded', function () {
        loadCacheSync();
        fetchAndApply();
    });

    window.addEventListener('pageshow', function (ev) {
        try {
            loadCacheSync();
        } catch (e) {}
        if (ev.persisted) {
            fetchAndApply();
        }
    });

    window.MiniPassageirosA11y = {
        applyAccessibility: applyAccessibility,
        clearPreferencePending: clearPreferencePending,
        refreshFromNetwork: fetchAndApply
    };
})();
