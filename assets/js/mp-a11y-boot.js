/**
 * Aplica tema/fonte a partir de localStorage antes do paint (espelha dash-a11y.js).
 * Deve ser carregado no <head> imediatamente após dash-a11y.css.
 *
 * Modelo "Tutor + perfis-criança": a chave de cache é namespaced por
 * `perfil_ativo_id` (extraído do payload do JWT armazenado em
 * `mini_passageiros_api_key` / `token`). Assim, cada perfil-criança tem
 * o seu próprio tema/fonte mesmo no instante imediatamente anterior ao
 * primeiro paint, sem flash do tema do tutor / do perfil anterior.
 * Tutores sem perfil ativo (e professores/admin/aluno legados) continuam
 * a usar a chave global `mp_a11y_v1`.
 */
(function () {
    'use strict';
    var LS_BASE = 'mp_a11y_v1';

    function getToken() {
        try {
            return (
                localStorage.getItem('mini_passageiros_api_key') ||
                localStorage.getItem('token') ||
                sessionStorage.getItem('mini_passageiros_api_key') ||
                sessionStorage.getItem('token') ||
                ''
            );
        } catch (e) {
            return '';
        }
    }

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

    function activeLsKey() {
        var payload = decodeJwtPayload(getToken());
        // Suporta payloads com `data: { perfil_ativo_id }` (JWTService.generateToken)
        // OU `perfil_ativo_id` no topo (defensivo).
        var pid = null;
        if (payload) {
            if (payload.data && payload.data.perfil_ativo_id != null) pid = payload.data.perfil_ativo_id;
            else if (payload.perfil_ativo_id != null) pid = payload.perfil_ativo_id;
        }
        return pid ? (LS_BASE + ':p' + pid) : LS_BASE;
    }

    try {
        var key = activeLsKey();
        var raw = localStorage.getItem(key);
        // Fallback: se ainda não há cache para o perfil ativo, herda da chave
        // base (do tutor). Evita um primeiro paint sem dados quando o utilizador
        // estreia o perfil.
        if (!raw && key !== LS_BASE) {
            raw = localStorage.getItem(LS_BASE);
        }
        if (!raw) {
            return;
        }
        var c = JSON.parse(raw);
        if (!c || typeof c !== 'object') {
            return;
        }
        var modo = c.modoVisualizacao || 'Claro';
        var tam = c.tamanhoTexto || 'Médio';
        var font = tam === 'Pequeno' ? 'sm' : tam === 'Grande' ? 'lg' : 'md';
        var eff;
        if (modo === 'Escuro') {
            eff = 'dark';
        } else if (modo === 'Auto') {
            try {
                eff = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
            } catch (e) {
                eff = 'light';
            }
        } else {
            eff = 'light';
        }
        var el = document.documentElement;
        if (!el) {
            return;
        }
        el.setAttribute('data-mp-font', font);
        el.setAttribute('data-mp-theme', eff);
        el.setAttribute('data-mp-mode', modo);
        var content = eff === 'dark' ? '#0f172a' : '#ffffff';
        var m = document.querySelector('meta[name="theme-color"]');
        if (m) {
            m.setAttribute('content', content);
        }
    } catch (e) {}
})();
