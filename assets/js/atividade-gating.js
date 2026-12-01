/*
 * atividade-gating.js — Módulo partilhado para o estado dos botões Aprender/Praticar.
 *
 * Aprender e Praticar são modos independentes — não há regra "tens de concluir
 * o Aprender para abrir o Praticar". Os botões só ficam desabilitados quando:
 *   - O professor desligou o modo na atividade (`modo_aprender`/`modo_praticar`).
 *   - O modo não tem exercícios cadastrados.
 *
 * Mantém-se o selo verde "Concluído" no Aprender (informativo, não bloqueia).
 *
 * Este módulo centraliza:
 *   - Estado combinado: permitido/temExercicios/concluido.
 *   - Motivos user-friendly para tooltip / banner.
 *   - Aplicação visual ao botão (.is-disabled, check verde).
 *   - Anti-bypass (click / Ctrl+Click / botão do meio / Enter / Space).
 *   - Fetches utilitários: detalhes da atividade (progresso) e exercícios por modo.
 *
 * Expõe `window.MpAtividadeGating`. Sem dependências externas além de `fetch`.
 */
(function () {
    'use strict';

    /** Estado neutro. Cada chave é true (ok), false (bloqueia) ou null (a verificar). */
    function criarEstado() {
        return {
            aprender: { permitido: null, temExercicios: null, concluido: false },
            praticar: { permitido: null, temExercicios: null }
        };
    }

    /**
     * Define os campos `permitido` (modos liberados pelo professor) e
     * `concluido` (Aprender já terminado pelo aluno — informativo) a partir
     * do objecto atividade devolvido pela API.
     */
    function atualizarPermissoes(estado, atividade) {
        if (!estado || !atividade) return;
        var modoAprender = Number(atividade.modo_aprender != null ? atividade.modo_aprender : 1) === 1;
        var modoPraticar = Number(atividade.modo_praticar != null ? atividade.modo_praticar : 1) === 1;
        var prog = atividade.progresso || {};
        estado.aprender.permitido = modoAprender;
        estado.aprender.concluido = !!prog.aprender_concluido;
        estado.praticar.permitido = modoPraticar;
    }

    /** Mantido por compatibilidade com chamadores antigos; já não calcula nada. */
    function recalcular(_estado) { /* no-op: Aprender e Praticar são independentes. */ }

    /** Marca a disponibilidade de exercícios para um modo. */
    function definirExercicios(estado, modo, temExercicios) {
        if (!estado || !estado[modo]) return;
        estado[modo].temExercicios = temExercicios;
    }

    /** Mensagem amigável para tooltip/banner consoante o motivo do bloqueio. */
    function motivoBloqueio(estado, modo) {
        var s = estado && estado[modo];
        if (!s) return '';
        if (s.permitido === false) {
            return modo === 'praticar'
                ? 'O professor não disponibilizou o modo Praticar nesta atividade.'
                : 'O professor não disponibilizou o modo Aprender nesta atividade.';
        }
        if (s.temExercicios === false) {
            return modo === 'praticar'
                ? 'O professor ainda não adicionou perguntas para o modo Praticar nesta atividade.'
                : 'O professor ainda não adicionou exercícios para o modo Aprender nesta atividade.';
        }
        return '';
    }

    /** Devolve true quando o botão deve estar clicável para o modo dado. */
    function botaoHabilitado(estado, modo) {
        var s = estado && estado[modo];
        if (!s) return true;
        var permitido = s.permitido !== false;
        var temConteudo = s.temExercicios !== false;
        return permitido && temConteudo;
    }

    /**
     * Aplica visualmente o estado ao botão: `.is-disabled` para bloqueio e
     * `.is-aprender-concluido` no Aprender finalizado (informativo). Quando
     * bloqueado, o `href` é movido para `data-href` (fechamos o vector
     * Ctrl+Click/botão-do-meio em browsers que não disparam `preventDefault`
     * nesses gestos).
     */
    function aplicarBotao(botao, modo, estado) {
        if (!botao) return;
        var habilitado = botaoHabilitado(estado, modo);
        var s = (estado && estado[modo]) || {};

        if (habilitado) {
            botao.classList.remove('is-disabled');
            botao.setAttribute('aria-disabled', 'false');
            botao.removeAttribute('tabindex');
            botao.removeAttribute('title');
            var hrefSalvo = botao.getAttribute('data-href');
            if (hrefSalvo && !botao.getAttribute('href') && botao.tagName === 'A') {
                botao.setAttribute('href', hrefSalvo);
            }
        } else {
            botao.classList.add('is-disabled');
            botao.setAttribute('aria-disabled', 'true');
            botao.setAttribute('tabindex', '-1');
            var motivo = motivoBloqueio(estado, modo);
            if (motivo) {
                botao.setAttribute('title', motivo);
            } else {
                botao.removeAttribute('title');
            }
            var hrefAtual = botao.getAttribute('href');
            if (hrefAtual && hrefAtual !== '' && botao.tagName === 'A') {
                botao.setAttribute('data-href', hrefAtual);
                botao.removeAttribute('href');
            }
        }

        if (modo === 'praticar') {
            // Limpa qualquer cadeado residual de versões antigas em que o Praticar
            // ficava bloqueado até o Aprender estar concluído.
            botao.classList.remove('is-locked-by-aprender');
        }
        if (modo === 'aprender') {
            botao.classList.toggle('is-aprender-concluido', !!s.concluido);
        }
    }

    /**
     * Liga listeners anti-bypass ao botão. Idempotente (usa dataset.gatingBound).
     * Cancela navegação por click, Ctrl+Click, botão do meio (auxclick) e
     * Enter/Space — desde que `.is-disabled` esteja presente no momento do
     * evento. Quando o botão está activo, deixa passar normalmente.
     */
    function bindAntiBypass(botao, onBloqueado) {
        if (!botao || botao.dataset.gatingBound === '1') return;
        botao.dataset.gatingBound = '1';

        function bloquearSeDesabilitado(e) {
            if (!botao.classList.contains('is-disabled')) return false;
            if (typeof e.preventDefault === 'function') e.preventDefault();
            if (typeof e.stopPropagation === 'function') e.stopPropagation();
            if (typeof onBloqueado === 'function') {
                try { onBloqueado(e, botao); } catch (err) { /* não propaga */ }
            }
            return true;
        }

        botao.addEventListener('click', bloquearSeDesabilitado);
        botao.addEventListener('auxclick', bloquearSeDesabilitado);
        botao.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' && e.key !== ' ' && e.key !== 'Spacebar') return;
            bloquearSeDesabilitado(e);
        });
    }

    /**
     * GET /api/v1/atividades/{disciplina}/{atividade}/detalhes
     * Devolve `progresso.aprender_concluido` (entre outros) ou null em erro.
     * Ignora silenciosamente 401/403 (sem sessão): devolve null para que o
     * gating seja tratado como "vamos assumir que tem".
     */
    function obterProgresso(opts) {
        opts = opts || {};
        var token = opts.token || '';
        var disciplinaId = Number(opts.disciplinaId || 0);
        var atividadeId = Number(opts.atividadeId || 0);
        if (!disciplinaId || !atividadeId) {
            return Promise.resolve(null);
        }
        var headers = { 'Accept': 'application/json' };
        if (token) headers['Authorization'] = 'Bearer ' + token;
        var url = '/api/v1/atividades/' + disciplinaId + '/' + atividadeId + '/detalhes';
        return fetch(url, { headers: headers })
            .then(function (res) {
                if (res.status === 401 || res.status === 403) return null;
                if (!res.ok) return null;
                return res.json().catch(function () { return null; });
            })
            .then(function (data) {
                if (!data) return null;
                var atividade = (data.data && data.data.atividade) || data.data || data.atividade || data;
                return atividade || null;
            })
            .catch(function () { return null; });
    }

    /**
     * POST /api/v1/exercicios/por-ordem com fallback GET /api/v1/atividades/.../exercicios.
     * Devolve um boolean (true/false) ou null se não foi possível decidir
     * (sem sessão / erro de rede). O fallback existe porque o endpoint
     * legado ainda é usado nalguns fluxos.
     */
    function verificarExerciciosModo(opts) {
        opts = opts || {};
        var token = opts.token || '';
        var disciplinaId = Number(opts.disciplinaId || 0);
        var atividadeId = Number(opts.atividadeId || 0);
        var modo = String(opts.modo || 'aprender');
        if (!disciplinaId || !atividadeId) {
            return Promise.resolve(false);
        }
        var authHeaders = token ? { 'Authorization': 'Bearer ' + token } : {};

        function extrairLista(data) {
            var arr = (data && data.data && data.data.exercicios) || (data && data.exercicios) || [];
            return Array.isArray(arr) ? arr : [];
        }

        var headersPost = Object.assign({ 'Content-Type': 'application/json' }, authHeaders);
        return fetch('/api/v1/exercicios/por-ordem', {
            method: 'POST',
            headers: headersPost,
            body: JSON.stringify({
                disciplina_id: disciplinaId,
                atividade_id: atividadeId,
                modo_exercicio: modo
            })
        })
            .then(function (res) {
                if (res.status === 401 || res.status === 403) return { status: 'auth', lista: [] };
                return res.json()
                    .catch(function () { return {}; })
                    .then(function (data) {
                        if (res.ok && data && data.success) return { status: 'ok', lista: extrairLista(data) };
                        return { status: 'falha', lista: [] };
                    });
            })
            .then(function (out) {
                if (out.status === 'auth') return null;
                if (out.lista.length > 0) return true;
                // Fallback ao endpoint GET legado
                return fetch('/api/v1/atividades/' + disciplinaId + '/' + atividadeId + '/exercicios?modo_exercicio=' + encodeURIComponent(modo), {
                    headers: authHeaders
                })
                    .then(function (res) {
                        if (res.status === 401 || res.status === 403) return null;
                        return res.json()
                            .catch(function () { return {}; })
                            .then(function (data) {
                                if (data === null) return null;
                                if (!res.ok) return false;
                                if (!(data.success === true || data.data)) return false;
                                return extrairLista(data).length > 0;
                            });
                    });
            })
            .catch(function () { return null; });
    }

    window.MpAtividadeGating = {
        criarEstado: criarEstado,
        atualizarPermissoes: atualizarPermissoes,
        recalcular: recalcular,
        definirExercicios: definirExercicios,
        motivoBloqueio: motivoBloqueio,
        botaoHabilitado: botaoHabilitado,
        aplicarBotao: aplicarBotao,
        bindAntiBypass: bindAntiBypass,
        obterProgresso: obterProgresso,
        verificarExerciciosModo: verificarExerciciosModo
    };
})();
