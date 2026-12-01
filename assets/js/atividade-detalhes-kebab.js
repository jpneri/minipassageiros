/**
 * Menu kebab (⋮) ao lado de "+ Atribuir Atividade" — página de detalhes.
 * Implementação Jun 2026.
 *
 * Responsabilidades:
 *   - Copiar link: copia URL canónica para o clipboard, com fallback execCommand.
 *   - Exportar perguntas: descarrega CSV via GET /api/v1/atividades/{id}/perguntas/export.
 *   - Toggle status (Publicado/Rascunho): PUT /api/v1/atividades/{id}/status.
 *
 * Estado activo é controlado por `aria-pressed="true"` no item da lista —
 * o CSS aplica a cor dourada (#E69C12) automaticamente.
 *
 * Toast: elemento #atividade-detalhes-toast já existe no DOM; este script
 * só alterna a classe `--show` e o texto.
 */
(function () {
    'use strict';

    var menu = document.querySelector('.atividade-detalhes-kebab__menu');
    if (!menu) return;

    var atividadeId = Number(menu.dataset.atividadeId || 0);
    var disciplinaId = Number(menu.dataset.disciplinaId || 0);
    if (!atividadeId) return;

    var toastEl = document.getElementById('atividade-detalhes-toast');
    var toastTimer = null;

    function getToken() {
        try {
            return localStorage.getItem('mini_passageiros_api_key')
                || localStorage.getItem('token')
                || sessionStorage.getItem('mini_passageiros_api_key')
                || sessionStorage.getItem('token')
                || '';
        } catch (e) {
            return '';
        }
    }

    function showToast(message, kind) {
        if (!toastEl) return;
        var msg = String(message || '');
        toastEl.textContent = msg;
        toastEl.classList.remove('atividade-detalhes-toast--error');
        if (kind === 'error') {
            toastEl.classList.add('atividade-detalhes-toast--error');
        }
        toastEl.classList.add('atividade-detalhes-toast--show');
        if (toastTimer) clearTimeout(toastTimer);
        // Toast mais longo permanece visivel mais tempo (leitura confortavel).
        // Base 2400ms + 25ms por caracter, clamp 2400-6000ms. Mensagens curtas
        // mantem o comportamento antigo; mensagens ricas (com contadores) ficam
        // ate 6s antes de auto-dismiss.
        var duracao = Math.min(6000, Math.max(2400, 2400 + msg.length * 25));
        toastTimer = setTimeout(function () {
            toastEl.classList.remove('atividade-detalhes-toast--show');
        }, duracao);
    }

    function hideToastImmediately() {
        if (!toastEl) return;
        if (toastTimer) {
            clearTimeout(toastTimer);
            toastTimer = null;
        }
        toastEl.classList.remove('atividade-detalhes-toast--show');
    }

    /** Copia para o clipboard; fallback usa textarea + execCommand (browsers antigos / contextos não-https). */
    function copyToClipboard(text) {
        if (navigator && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            try {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'absolute';
                ta.style.left = '-9999px';
                document.body.appendChild(ta);
                ta.select();
                var ok = document.execCommand('copy');
                document.body.removeChild(ta);
                if (ok) resolve(); else reject(new Error('execCommand failed'));
            } catch (e) {
                reject(e);
            }
        });
    }

    function buildAtividadeUrl() {
        var path = '/dash/atividades/detalhes/' + (disciplinaId || 0) + '/' + atividadeId;
        return window.location.origin + path;
    }

    async function handleCopyLink() {
        var url = buildAtividadeUrl();
        try {
            await copyToClipboard(url);
            showToast('Link copiado para a área de transferência');
        } catch (e) {
            showToast('Não foi possível copiar o link', 'error');
        }
    }

    async function handleExportPerguntas() {
        var token = getToken();
        if (!token) {
            showToast('Sessão expirada — faça login novamente', 'error');
            return;
        }
        try {
            var res = await fetch('/api/v1/atividades/' + atividadeId + '/perguntas/export?format=csv', {
                headers: { 'Authorization': 'Bearer ' + token }
            });
            if (!res.ok) {
                showToast('Falha ao exportar perguntas (' + res.status + ')', 'error');
                return;
            }
            var blob = await res.blob();
            var filename = 'perguntas-atividade-' + atividadeId + '.csv';
            // Tenta extrair filename do Content-Disposition
            var cd = res.headers.get('Content-Disposition') || '';
            var m = cd.match(/filename="?([^";]+)"?/i);
            if (m && m[1]) filename = m[1];

            var url = URL.createObjectURL(blob);
            var a = document.createElement('a');
            a.href = url;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
            showToast('Exportação concluída');
        } catch (e) {
            showToast('Erro ao exportar: ' + (e && e.message ? e.message : 'desconhecido'), 'error');
        }
    }

    /** Sincroniza visual (banner + chip + botao Atribuir + aria-pressed do menu)
     *  com o novo estado, sem refrescar a pagina. Convencao: banner/chip sao
     *  removidos do DOM quando passam a publicado (mais barato que toggling
     *  display); se voltarem a rascunho via kebab, so aparecem ao recarregar
     *  — limitacao aceitavel para a Fase 1. */
    function aplicarEstadoStatus(novoStatus) {
        var ehRascunho = novoStatus === 'rascunho';

        var items = menu.querySelectorAll('[data-action="set-status"]');
        items.forEach(function (b) {
            b.setAttribute('aria-pressed', b.dataset.status === novoStatus ? 'true' : 'false');
        });
        menu.dataset.ehRascunho = ehRascunho ? '1' : '0';

        var banner = document.querySelector('.atividade-rascunho-banner');
        var chip = document.querySelector('.atividade-rascunho-chip');
        var btnAtribuir = document.getElementById('btn-atribuir-atividade-detalhes');

        if (!ehRascunho) {
            if (banner && banner.parentNode) banner.parentNode.removeChild(banner);
            if (chip && chip.parentNode) chip.parentNode.removeChild(chip);
            if (btnAtribuir) {
                btnAtribuir.disabled = false;
                btnAtribuir.removeAttribute('aria-disabled');
                btnAtribuir.removeAttribute('title');
                btnAtribuir.classList.remove('atividade-detalhes-btn-atribuir--disabled');
                btnAtribuir.setAttribute('data-bs-toggle', 'modal');
                btnAtribuir.setAttribute('data-bs-target', '#modalAtribuirAtividadeDetalhes');
            }
        } else if (btnAtribuir) {
            btnAtribuir.disabled = true;
            btnAtribuir.setAttribute('aria-disabled', 'true');
            btnAtribuir.setAttribute('title', 'Publique a atividade antes de a atribuir');
            btnAtribuir.classList.add('atividade-detalhes-btn-atribuir--disabled');
            btnAtribuir.removeAttribute('data-bs-toggle');
            btnAtribuir.removeAttribute('data-bs-target');
        }
    }

    /** Constroi mensagem rica para o toast do toggle de status, usando os contadores
     *  devolvidos pelo backend (Fase C.1 — Jun 2026). Sem 409, sem bloqueio: o professor
     *  recebe apenas feedback informativo do impacto da accao.
     *
     *  Exemplos de saida:
     *    "Atividade marcada como rascunho. Está oculta para 3 alunos e 2 percursos."
     *    "Atividade marcada como rascunho. Está oculta para 1 aluno."
     *    "Atividade marcada como rascunho."  (sem atribuicoes/percursos)
     *    "Atividade publicada. Volta a ficar visível para 3 alunos."
     */
    function construirMensagemStatus(novoStatus, info) {
        var base = novoStatus === 'rascunho' ? 'Atividade marcada como rascunho' : 'Atividade publicada';
        if (!info || typeof info !== 'object') return base + '.';
        var atrib = parseInt(String(info.atribuicoes_activas || 0), 10) || 0;
        var cursos = parseInt(String(info.cursos_afectados || 0), 10) || 0;
        if (atrib === 0 && cursos === 0) return base + '.';

        var partes = [];
        if (atrib > 0) partes.push(atrib === 1 ? '1 aluno' : (atrib + ' alunos'));
        if (cursos > 0) partes.push(cursos === 1 ? '1 percurso' : (cursos + ' percursos'));

        var lista = partes.length === 2 ? (partes[0] + ' e ' + partes[1]) : partes[0];
        var verbo = novoStatus === 'rascunho' ? 'Está oculta para' : 'Volta a ficar visível para';
        return base + '. ' + verbo + ' ' + lista + '.';
    }

    async function handleSetStatus(novoStatus) {
        var estadoActual = menu.dataset.ehRascunho === '1' ? 'rascunho' : 'publicado';
        if (estadoActual === novoStatus) {
            return; // já está nesse estado — no-op silencioso
        }
        var token = getToken();
        if (!token) {
            showToast('Sessão expirada — faça login novamente', 'error');
            return;
        }
        try {
            var res = await fetch('/api/v1/atividades/' + atividadeId + '/status', {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'Authorization': 'Bearer ' + token
                },
                body: JSON.stringify({ status: novoStatus })
            });
            if (!res.ok) {
                showToast('Não foi possível alterar o status (' + res.status + ')', 'error');
                return;
            }
            // Le contadores do payload para construir toast rico (sem reload da pagina).
            var body = null;
            try { body = await res.json(); } catch (eJson) { body = null; }
            var info = (body && body.data && body.data.info) ? body.data.info : null;

            aplicarEstadoStatus(novoStatus);
            showToast(construirMensagemStatus(novoStatus, info));
        } catch (e) {
            showToast('Erro ao alterar status: ' + (e && e.message ? e.message : 'desconhecido'), 'error');
        }
    }

    menu.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-action]');
        if (!btn) return;
        // Respeitar disabled — `<button disabled>` já bloqueia o click nativamente,
        // mas cobrimos também `[aria-disabled="true"]` (caso o disable seja só via JS).
        if (btn.disabled || btn.getAttribute('aria-disabled') === 'true') return;
        var action = btn.dataset.action;
        if (action === 'copy-link') {
            handleCopyLink();
        } else if (action === 'export-perguntas') {
            handleExportPerguntas();
        } else if (action === 'set-status') {
            handleSetStatus(btn.dataset.status);
        }
    });

    /* Botao "Publicar agora" do banner amarelo (Fase 1.1) — atalho que reusa
       o mesmo PUT do menu kebab. Banner e chip sao removidos via
       `aplicarEstadoStatus`, alem do botao "+ Atribuir" voltar ao estado activo. */
    var btnPublicarBanner = document.getElementById('btn-atividade-rascunho-publicar');
    if (btnPublicarBanner) {
        btnPublicarBanner.addEventListener('click', function () {
            btnPublicarBanner.disabled = true;
            handleSetStatus('publicado').finally(function () {
                btnPublicarBanner.disabled = false;
            });
        });
    }

    /* Toast some imediatamente quando o utilizador reabre/fecha o dropdown
       (caso contrário ficaria a sobrepor o item "Copiar link" do menu). O
       evento `show.bs.dropdown` é disparado pelo Bootstrap antes da abertura;
       `hide.bs.dropdown` também — escutamos ambos para cobrir click no kebab,
       click fora, ou Esc. */
    var kebabBtn = document.getElementById('btn-atividade-detalhes-kebab');
    if (kebabBtn) {
        kebabBtn.addEventListener('show.bs.dropdown', hideToastImmediately);
        kebabBtn.addEventListener('hide.bs.dropdown', hideToastImmediately);
    }
})();
