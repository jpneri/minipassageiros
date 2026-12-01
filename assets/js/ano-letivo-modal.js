/*
 * Modal de progressão automática de ano letivo.
 *
 * Defesas anti-bug (alinhadas com o ProgressaoAnoService no backend):
 *   1) flag `bloqueado` no clique do botão Confirmar.
 *   2) btn.disabled + aria-busy imediatos.
 *   3) Idempotency-Key + request_id propagados ao servidor (UUID por modal).
 *   4) sessionStorage para não reabrir no F5 da mesma sessão.
 *   5) localStorage para adiamento de 24h ("Lembrar mais tarde").
 *   6) backdrop: 'static' + keyboard: false → força decisão consciente.
 *   7) location.reload() depois do sucesso → PesquisaController do portal
 *      re-hidrata $_SESSION['user']['ano_letivo'] via /api/v1/auth/me.
 *
 * Token: cascata canónica do projeto
 *   body[data-session-api-token] -> localStorage.mini_passageiros_api_key
 *                                 -> localStorage.token
 *                                 -> sessionStorage.*
 */

(function () {
    'use strict';

    if (typeof window === 'undefined' || typeof document === 'undefined') {
        return;
    }

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        } else {
            fn();
        }
    }

    function obterToken() {
        try {
            var body = document.body;
            if (body && body.dataset && body.dataset.sessionApiToken) {
                var t = String(body.dataset.sessionApiToken || '').trim();
                if (t) return t;
            }
        } catch (e) { /* noop */ }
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

    function gerarRequestId() {
        try {
            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                return window.crypto.randomUUID();
            }
        } catch (e) { /* noop */ }
        return 'req-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
    }

    ready(function () {
        var modalEl = document.getElementById('modalProgressaoAno');
        if (!modalEl) {
            return;
        }
        if (typeof bootstrap === 'undefined' || !bootstrap.Modal) {
            // Bootstrap ainda não carregou — modal não pode abrir; falha
            // silenciosa para não quebrar a home.
            console.warn('[ano-letivo-modal] Bootstrap.Modal indisponível.');
            return;
        }

        var ciclo = String(modalEl.dataset.ciclo || '').trim();
        if (!ciclo) {
            return; // sem ciclo, não há nada a confirmar
        }

        // `data-autoshow="0"` indica que a página pai (ex.: /dash/preview-progressao)
        // quer controlar manualmente quando o modal abre. Nesse modo:
        //   - NÃO abrimos automaticamente.
        //   - NÃO honramos os bloqueios de sessionStorage/localStorage (senão
        //     os listeners de Confirmar/Adiar nem chegavam a ser ligados).
        //   - Expomos `window.__abrirModalProgressao()` para a página chamar.
        var autoshow = String(modalEl.dataset.autoshow || '1') !== '0';

        var storageKeyOk = 'progressao_ok_' + ciclo;
        var storageKeyAdiar = 'progressao_adiar_ate_' + ciclo;

        if (autoshow) {
            // (4) já confirmado nesta sessão → não reabrir
            try {
                if (sessionStorage.getItem(storageKeyOk) === '1') {
                    return;
                }
            } catch (e) { /* noop */ }

            // (5) "Lembrar mais tarde" ainda válido (até 24h)
            try {
                var adiarAte = Number(localStorage.getItem(storageKeyAdiar) || 0);
                if (adiarAte && Date.now() < adiarAte) {
                    return;
                }
            } catch (e) { /* noop */ }
        }

        var requestId = gerarRequestId();
        var bloqueado = false;
        var anosLetivosCache = null;

        var modal = new bootstrap.Modal(modalEl, {
            backdrop: 'static',
            keyboard: false,
        });

        var btnConfirmar = modalEl.querySelector('#btn-progressao-confirmar');
        var btnAdiar = modalEl.querySelector('#btn-progressao-adiar');
        var feedbackEl = modalEl.querySelector('#progressao-feedback');
        var opcoesFs = modalEl.querySelector('#progressao-opcoes');
        var selectOutro = modalEl.querySelector('#progressao-select-outro');
        var chkAdaptado = modalEl.querySelector('#chk-curriculo-adaptado');
        var optOutro = modalEl.querySelector('input[name="progressao-opcao"][value=""]');
        var optOutroWrapper = modalEl.querySelector('.progressao-option__select-wrapper');

        function mostrarErro(msg) {
            if (!feedbackEl) return;
            feedbackEl.classList.remove('d-none', 'alert-success');
            feedbackEl.classList.add('alert', 'alert-danger');
            feedbackEl.textContent = String(msg || 'Erro inesperado.');
        }

        function limparErro() {
            if (!feedbackEl) return;
            feedbackEl.classList.add('d-none');
            feedbackEl.classList.remove('alert-danger', 'alert-success');
            feedbackEl.textContent = '';
        }

        // Realça visualmente a opção selecionada (fallback para browsers sem :has).
        function atualizarSelecionada() {
            var labels = modalEl.querySelectorAll('.progressao-option');
            labels.forEach(function (lab) {
                var input = lab.querySelector('input[type="radio"]');
                if (input && input.checked) {
                    lab.classList.add('is-selected');
                } else {
                    lab.classList.remove('is-selected');
                }
            });
        }

        // Lazy-load dos anos letivos via API (só quando o aluno escolhe "Estou noutro ano").
        async function carregarAnosLetivos() {
            if (anosLetivosCache) {
                return anosLetivosCache;
            }
            var token = obterToken();
            try {
                var res = await fetch('/api/v1/aluno/progressao/estado', {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                        'Authorization': token ? 'Bearer ' + token : '',
                    },
                });
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                var data = await res.json();
                var lista = (data && data.data && Array.isArray(data.data.anos_letivos))
                    ? data.data.anos_letivos
                    : [];
                anosLetivosCache = lista;
                return lista;
            } catch (e) {
                console.warn('[ano-letivo-modal] Falha ao listar anos:', e);
                return [];
            }
        }

        function popularSelectOutro(lista) {
            if (!selectOutro) return;
            // Limpa, mas mantém um placeholder "Escolhe..."
            selectOutro.innerHTML = '';
            var ph = document.createElement('option');
            ph.value = '';
            ph.textContent = 'Escolhe o teu ano...';
            ph.disabled = true;
            ph.selected = true;
            selectOutro.appendChild(ph);

            // IDs já apresentados como opções principais (não duplicar).
            var atualId = Number(modalEl.dataset.anoAtualId || 0);
            var sugestaoId = Number(modalEl.dataset.sugestaoId || 0);

            lista.forEach(function (a) {
                var id = Number(a && a.id);
                if (!id || id === atualId || id === sugestaoId) {
                    return;
                }
                var opt = document.createElement('option');
                opt.value = String(id);
                opt.textContent = String(a.nome || ('Ano ' + id));
                selectOutro.appendChild(opt);
            });
        }

        // Mostra/oculta o <select> aninhado quando muda a escolha.
        opcoesFs.addEventListener('change', async function () {
            atualizarSelecionada();
            limparErro();

            if (optOutro && optOutro.checked && optOutroWrapper) {
                optOutroWrapper.classList.remove('d-none');
                if (selectOutro && (!selectOutro.options || selectOutro.options.length <= 1)) {
                    var lista = await carregarAnosLetivos();
                    popularSelectOutro(lista);
                }
            } else if (optOutroWrapper) {
                optOutroWrapper.classList.add('d-none');
            }
        });

        function lerEscolha() {
            var input = modalEl.querySelector('input[name="progressao-opcao"]:checked');
            if (!input) return 0;
            if (input.value) {
                return Number(input.value);
            }
            // "Estou noutro ano" → o id real vem do <select>
            if (selectOutro && selectOutro.value) {
                return Number(selectOutro.value);
            }
            return 0;
        }

        async function confirmar() {
            if (bloqueado) return;
            limparErro();

            var anoLetivoId = lerEscolha();
            if (!anoLetivoId || anoLetivoId <= 0) {
                mostrarErro('Escolhe uma opção antes de confirmar.');
                return;
            }
            var curriculoAdaptado = chkAdaptado && chkAdaptado.checked ? 1 : 0;

            bloqueado = true;
            btnConfirmar.disabled = true;
            btnConfirmar.setAttribute('aria-busy', 'true');
            var textoOriginal = btnConfirmar.innerHTML;
            btnConfirmar.innerHTML = '<span>A guardar...</span>';

            var token = obterToken();
            try {
                var res = await fetch('/api/v1/aluno/progressao/confirmar', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'Idempotency-Key': requestId,
                        'Authorization': token ? 'Bearer ' + token : '',
                    },
                    body: JSON.stringify({
                        ano_letivo_id: anoLetivoId,
                        ciclo: ciclo,
                        request_id: requestId,
                        curriculo_adaptado: curriculoAdaptado,
                    }),
                });

                var data = {};
                try {
                    data = await res.json();
                } catch (_) {
                    data = {};
                }

                var ok = res.ok && data && data.success;
                var jaConfirmado = data && data.data && data.data.status === 'ja_confirmado';
                if (ok || jaConfirmado) {
                    try { sessionStorage.setItem(storageKeyOk, '1'); } catch (_) { /* noop */ }
                    try { localStorage.removeItem(storageKeyAdiar); } catch (_) { /* noop */ }
                    // Fecha o modal antes do reload (Bootstrap remove o backdrop limpo).
                    try { modal.hide(); } catch (_) { /* noop */ }
                    // Pequeno delay para a animação do modal não cortar o reload.
                    setTimeout(function () { window.location.reload(); }, 150);
                    return;
                }

                var msg = (data && data.error && data.error.message)
                    || (data && data.message)
                    || 'Não foi possível confirmar. Tenta de novo.';
                mostrarErro(msg);
            } catch (e) {
                mostrarErro('Sem ligação. Verifica a tua internet e tenta de novo.');
            } finally {
                bloqueado = false;
                btnConfirmar.disabled = false;
                btnConfirmar.removeAttribute('aria-busy');
                btnConfirmar.innerHTML = textoOriginal;
            }
        }

        // Toast efémero (3.5s) com auto-dismiss. Auto-contido para não
        // depender de markup extra no partial nem do Bootstrap Toast.
        function mostrarToast(texto) {
            try {
                var prev = document.getElementById('progressao-ano-toast');
                if (prev && prev.parentNode) { prev.parentNode.removeChild(prev); }
                var t = document.createElement('div');
                t.id = 'progressao-ano-toast';
                t.className = 'progressao-ano-toast';
                t.setAttribute('role', 'status');
                t.setAttribute('aria-live', 'polite');
                t.textContent = String(texto || '');
                document.body.appendChild(t);
                // Força reflow antes de animar para garantir a transição.
                void t.offsetWidth;
                t.classList.add('progressao-ano-toast--show');
                setTimeout(function () {
                    t.classList.remove('progressao-ano-toast--show');
                    setTimeout(function () {
                        if (t && t.parentNode) { t.parentNode.removeChild(t); }
                    }, 250);
                }, 3500);
            } catch (e) { /* noop */ }
        }

        // Cap do adiamento: nunca empurra para depois do fim da janela
        // (set+out). Sem isso, adiar a 30 de outubro acabava por silenciar
        // o modal já dentro de novembro, quando a janela já fechou.
        function calcularAdiarAte() {
            var amanha = Date.now() + 24 * 60 * 60 * 1000;
            var janelaFim = Number(modalEl.dataset.janelaFimMs || 0);
            if (!janelaFim || janelaFim <= 0) { return amanha; }
            // 1h de folga antes do fecho para o aluno ainda ver o modal
            // e poder confirmar/escolher uma última vez.
            var capJanela = janelaFim - 60 * 60 * 1000;
            if (capJanela <= Date.now()) { return amanha; }
            return Math.min(amanha, capJanela);
        }

        function adiar() {
            var adiarAte = calcularAdiarAte();
            try {
                localStorage.setItem(storageKeyAdiar, String(adiarAte));
            } catch (_) { /* noop */ }
            try { modal.hide(); } catch (_) { /* noop */ }

            // Mensagem adapta-se ao cap: se o aluno adiou para hoje
            // (porque a janela fecha hoje), evitamos prometer "amanhã".
            var amanha = Date.now() + 24 * 60 * 60 * 1000;
            var msg = adiarAte < amanha
                ? 'Combinado. Voltamos a perguntar mais tarde, ainda hoje.'
                : 'Combinado. Voltamos a perguntar amanhã.';
            mostrarToast(msg);
        }

        if (btnConfirmar) {
            btnConfirmar.addEventListener('click', confirmar);
        }
        if (btnAdiar) {
            btnAdiar.addEventListener('click', adiar);
        }

        atualizarSelecionada();

        if (autoshow) {
            modal.show();
        } else {
            // Modo manual (página de preview): expõe um abridor global e
            // dispara um evento para quem quiser ouvir.
            window.__abrirModalProgressao = function () {
                try { modal.show(); } catch (e) { /* noop */ }
            };
            try {
                document.dispatchEvent(new CustomEvent('progressao:pronto'));
            } catch (e) { /* noop */ }
        }
    });
})();
