/*
 * stat-info-tip.js — Pequeno popover "i" de informação para cards de estatística.
 *
 * Substitui o `title` nativo (que é invisível em tablet/touch) por um balão
 * custom: aparece em tap/click, fecha em ESC, tap fora, scroll, ou após um
 * auto-dismiss dinâmico baseado no comprimento do texto (≈4s para textos
 * curtos, até 8s para textos longos).
 *
 * Uso no markup: qualquer elemento com `data-stat-info="texto"` torna-se um
 * trigger; o atributo `aria-label` espelha o texto para screen readers.
 *
 * Componente é totalmente delegado a partir de `document` — não precisa de
 * inicialização por instância, e funciona com elementos adicionados ao DOM
 * dinamicamente (renderAside, renderStatsCards, etc.).
 */
(function () {
    'use strict';

    var INFO_ATTR = 'data-stat-info';
    var POPOVER_ID = 'stat-info-popover';
    var GAP = 8;

    var dismissTimer = null;

    function clamp(n, min, max) {
        return Math.max(min, Math.min(max, n));
    }

    // Tempo de leitura proporcional ao comprimento do texto, com clamps para
    // evitar tooltips que somem antes do user terminar de ler (textos longos)
    // ou que permaneçam tempo demais por engano (textos muito curtos).
    function computeDuration(text) {
        return clamp(3000 + (String(text).length * 25), 2000, 6000);
    }

    function ensurePopover() {
        var pop = document.getElementById(POPOVER_ID);
        if (pop) return pop;
        pop = document.createElement('div');
        pop.id = POPOVER_ID;
        pop.className = 'stat-info-popover';
        pop.setAttribute('role', 'tooltip');
        pop.setAttribute('aria-hidden', 'true');
        pop.innerHTML = '<span class="stat-info-popover__arrow" aria-hidden="true"></span>' +
                        '<span class="stat-info-popover__body"></span>';
        document.body.appendChild(pop);
        return pop;
    }

    function hidePopover() {
        var pop = document.getElementById(POPOVER_ID);
        if (!pop) return;
        pop.classList.remove('is-visible');
        pop.setAttribute('aria-hidden', 'true');
        delete pop.dataset.currentFor;
        if (dismissTimer) {
            clearTimeout(dismissTimer);
            dismissTimer = null;
        }
    }

    // Posiciona o balão centrado no trigger, com auto-flip vertical quando
    // não cabe abaixo (cards perto do fundo da viewport) e clamp horizontal
    // para nunca ultrapassar as bordas da janela. A seta segue o centro do
    // trigger via custom property (--arrow-x) para casos em que o balão é
    // empurrado lateralmente pelo clamp.
    function positionPopover(pop, trigger) {
        // reset estado antes de medir (transição não interfere no rect inicial)
        pop.style.left = '0px';
        pop.style.top = '0px';
        pop.classList.remove('stat-info-popover--above');

        var r = trigger.getBoundingClientRect();
        var pr = pop.getBoundingClientRect();
        var scrollX = window.pageXOffset || document.documentElement.scrollLeft;
        var scrollY = window.pageYOffset || document.documentElement.scrollTop;
        var viewportW = document.documentElement.clientWidth;

        var top = r.bottom + GAP + scrollY;
        var left = r.left + (r.width / 2) - (pr.width / 2) + scrollX;
        var maxLeft = scrollX + viewportW - pr.width - 8;
        left = clamp(left, scrollX + 8, maxLeft);

        if (r.bottom + GAP + pr.height > window.innerHeight && r.top - GAP - pr.height > 0) {
            top = r.top - GAP - pr.height + scrollY;
            pop.classList.add('stat-info-popover--above');
        }

        var arrowX = (r.left + r.width / 2) - left + scrollX;
        pop.style.setProperty('--arrow-x', arrowX + 'px');
        pop.style.top = top + 'px';
        pop.style.left = left + 'px';
    }

    function showPopover(trigger) {
        var text = trigger.getAttribute(INFO_ATTR);
        if (!text) return;
        var pop = ensurePopover();
        pop.querySelector('.stat-info-popover__body').textContent = text;
        pop.classList.add('is-visible');
        pop.setAttribute('aria-hidden', 'false');
        positionPopover(pop, trigger);
        if (dismissTimer) clearTimeout(dismissTimer);
        dismissTimer = setTimeout(hidePopover, computeDuration(text));
    }

    document.addEventListener('click', function (e) {
        var trigger = e.target.closest('[' + INFO_ATTR + ']');
        if (trigger) {
            e.preventDefault();
            if (!trigger.dataset.statInfoId) {
                trigger.dataset.statInfoId = 'sit-' + Math.random().toString(36).slice(2, 8);
            }
            var pop = document.getElementById(POPOVER_ID);
            // tap no MESMO trigger fecha (toggle); tap noutro reabre no novo
            if (pop && pop.classList.contains('is-visible') && pop.dataset.currentFor === trigger.dataset.statInfoId) {
                hidePopover();
                return;
            }
            showPopover(trigger);
            ensurePopover().dataset.currentFor = trigger.dataset.statInfoId;
            return;
        }
        // tap fora do popover fecha-o
        var open = document.getElementById(POPOVER_ID);
        if (open && open.classList.contains('is-visible') && !open.contains(e.target)) {
            hidePopover();
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') hidePopover();
    });

    // Scroll/resize fecham o balão porque a posição relativa ao trigger fica
    // obsoleta. Capture=true para apanhar scroll em containers internos também.
    window.addEventListener('scroll', hidePopover, { passive: true, capture: true });
    window.addEventListener('resize', hidePopover, { passive: true });

    // ------------------------------------------------------------------------
    // Helper público — MpStatInfoTip
    // ------------------------------------------------------------------------
    // Fonte única do SVG (tabler-icon-alert-square-rounded) usado nos cards de
    // estatística. `tipHtml(text, opts)` devolve o markup completo do botão
    // clicável (que activa o popover acima); `iconSvg(opts)` apenas o SVG.
    //
    //   opts.variant       : 'metric'  → adiciona classe stat-info-tip--metric
    //                                    (cor amarela, 24×24, posicionado em
    //                                    grid-area `icon` ou canto absoluto)
    //   opts.className     : string extra a anexar ao botão
    //   opts.size          : tamanho do SVG (default 24)
    //
    // Reutilizado em curso/index, professor-percursos, professor-minhas-atividades,
    // grupo-perfil e aluno-perfil (este último com className próprio para herdar
    // a cor da disciplina via [data-disc]).
    function escapeAttr(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    function iconSvg(opts) {
        opts = opts || {};
        var size = opts.size || 24;
        return '<svg width="' + size + '" height="' + size +
            '" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">' +
            '<path d="M12 8V12M12 16H12.01M12 3C19.2 3 21 4.8 21 12C21 19.2 19.2 21 12 21C4.8 21 3 19.2 3 12C3 4.8 4.8 3 12 3Z" ' +
            'stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    }

    function tipHtml(text, opts) {
        if (!text) return '';
        opts = opts || {};
        var cls = 'stat-info-tip';
        if (opts.variant) cls += ' stat-info-tip--' + opts.variant;
        if (opts.className) cls += ' ' + opts.className;
        var safe = escapeAttr(text);
        return '<button type="button" class="' + cls +
            '" data-stat-info="' + safe + '" aria-label="' + safe + '">' +
            iconSvg(opts) + '</button>';
    }

    window.MpStatInfoTip = {
        iconSvg: iconSvg,
        tipHtml: tipHtml,
        _escapeAttr: escapeAttr
    };
})();
