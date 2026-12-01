/**
 * mp-curso-reorder.js — Componente reutilizável para reordenar atividades de percursos.
 *
 * Dependência: assets/js/vendor/sortable.min.js (SortableJS 1.15.x, MIT).
 *
 * Uso:
 *   var instance = window.MpCursoReorder.init({
 *       container: HTMLElement,             // pai direto dos itens reordenáveis
 *       itemSelector: '.mp-item',           // CSS selector dos itens dentro do container
 *       handleSelector: '.mp-drag-grip',    // CSS selector do handle drag (injetado se ausente)
 *       getId: function (el) { return Number(el.dataset.vinculoId); },
 *       getLabel: function (el) { return el.querySelector('.titulo').textContent; },
 *       onChange: function (newOrderIds, ctx) { ... },   // chamado após cada movimento bem sucedido
 *       liveRegion: HTMLElement (opcional),  // aria-live="polite" para anúncios
 *       injectControls: 'grip-only' | 'grip+arrows' | false,
 *           // 'grip-only'  → injeta apenas o grip ⋮⋮ (recomendado para drag direto)
 *           // 'grip+arrows'→ injeta grip + setas ↑↓ visíveis (acessibilidade explícita)
 *           // false        → não injeta nada (o template já fornece os controlos)
 *           // default: 'grip-only'
 *   });
 *
 *   instance.destroy();                 // desliga Sortable e remove listeners
 *   instance.refresh();                 // re-aplica controlos a novos itens (após adicionar/remover)
 *   instance.setOrder(arrayDeIds);      // reposiciona o DOM segundo a ordem fornecida (rollback)
 */
(function () {
    'use strict';

    if (window.MpCursoReorder) {
        return;
    }

    var REDUCED_MOTION = false;
    try {
        REDUCED_MOTION = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    } catch (e) {
        REDUCED_MOTION = false;
    }

    function createSvgIcon(d, ariaLabel) {
        var svgNS = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(svgNS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        svg.setAttribute('width', '14');
        svg.setAttribute('height', '14');
        var path = document.createElementNS(svgNS, 'path');
        path.setAttribute('d', d);
        path.setAttribute('fill', 'currentColor');
        svg.appendChild(path);
        if (ariaLabel) {
            svg.setAttribute('aria-label', ariaLabel);
        }
        return svg;
    }

    /** Grip vertical (2 colunas × 5 linhas) — affordance alta e clara de "agarrar e arrastar". */
    function createGripIcon() {
        var svgNS = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(svgNS, 'svg');
        var rows = 5;
        var viewH = 28;
        svg.setAttribute('viewBox', '0 0 12 ' + viewH);
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        svg.setAttribute('width', '10');
        svg.setAttribute('height', '24');
        svg.style.pointerEvents = 'none';

        var step = viewH / (rows + 1);
        for (var r = 1; r <= rows; r++) {
            var cy = r * step;
            for (var col = 0; col < 2; col++) {
                var c = document.createElementNS(svgNS, 'circle');
                c.setAttribute('cx', col === 0 ? '3' : '9');
                c.setAttribute('cy', String(cy));
                c.setAttribute('r', '1.4');
                c.setAttribute('fill', 'currentColor');
                svg.appendChild(c);
            }
        }
        return svg;
    }

    function ensureControls(itemEl, opts) {
        if (opts.injectControls === false) {
            return;
        }
        if (itemEl.querySelector('[data-mp-reorder-controls="1"]')) {
            return;
        }
        var label = '';
        try {
            label = opts.getLabel ? String(opts.getLabel(itemEl) || '') : '';
        } catch (e) {
            label = '';
        }
        var safeLabel = label.trim() || 'item';

        var wrap = document.createElement('div');
        wrap.className = 'mp-reorder-controls mp-reorder-controls--' + (opts.injectControls === 'grip+arrows' ? 'full' : 'grip');
        wrap.setAttribute('data-mp-reorder-controls', '1');

        var handle = document.createElement('button');
        handle.type = 'button';
        handle.className = 'mp-drag-grip';
        handle.setAttribute('aria-label', 'Arrastar ' + safeLabel + ' para reordenar (use as setas do teclado quando focado)');
        handle.title = 'Arrastar para reordenar';
        handle.appendChild(createGripIcon());
        wrap.appendChild(handle);

        if (opts.injectControls === 'grip+arrows') {
            var btnUp = document.createElement('button');
            btnUp.type = 'button';
            btnUp.className = 'mp-reorder-arrow mp-reorder-arrow--up';
            btnUp.setAttribute('aria-label', 'Mover ' + safeLabel + ' para cima');
            btnUp.title = 'Mover para cima';
            btnUp.appendChild(createSvgIcon('M12 5l-7 7h4v7h6v-7h4z'));

            var btnDown = document.createElement('button');
            btnDown.type = 'button';
            btnDown.className = 'mp-reorder-arrow mp-reorder-arrow--down';
            btnDown.setAttribute('aria-label', 'Mover ' + safeLabel + ' para baixo');
            btnDown.title = 'Mover para baixo';
            btnDown.appendChild(createSvgIcon('M12 19l7-7h-4V5h-6v7H5z'));

            wrap.appendChild(btnUp);
            wrap.appendChild(btnDown);
        }

        // Insere no início do item para ficar à esquerda
        if (itemEl.firstChild) {
            itemEl.insertBefore(wrap, itemEl.firstChild);
        } else {
            itemEl.appendChild(wrap);
        }
    }

    function collectOrder(container, opts) {
        var nodes = container.querySelectorAll(opts.itemSelector);
        var out = [];
        for (var i = 0; i < nodes.length; i++) {
            var id;
            try {
                id = opts.getId(nodes[i]);
            } catch (e) {
                id = null;
            }
            if (id != null && !isNaN(id)) {
                out.push(id);
            }
        }
        return out;
    }

    function announce(opts, message) {
        if (!opts.liveRegion || !message) {
            return;
        }
        try {
            opts.liveRegion.textContent = '';
            // Pequeno timeout para garantir que screen readers detetam a mudança
            setTimeout(function () {
                opts.liveRegion.textContent = message;
            }, 30);
        } catch (e) { /* ignore */ }
    }

    function moveItem(container, itemEl, direction, opts) {
        if (!itemEl || !itemEl.parentNode) {
            return false;
        }
        var sibling = direction === -1 ? itemEl.previousElementSibling : itemEl.nextElementSibling;
        // Saltar nós que não correspondem ao itemSelector
        while (sibling && !sibling.matches(opts.itemSelector)) {
            sibling = direction === -1 ? sibling.previousElementSibling : sibling.nextElementSibling;
        }
        if (!sibling) {
            return false;
        }
        if (direction === -1) {
            container.insertBefore(itemEl, sibling);
        } else {
            container.insertBefore(itemEl, sibling.nextElementSibling);
        }
        var newOrder = collectOrder(container, opts);
        var label = '';
        try {
            label = opts.getLabel ? String(opts.getLabel(itemEl) || 'Atividade') : 'Atividade';
        } catch (e) {
            label = 'Atividade';
        }
        var idx = newOrder.indexOf(opts.getId(itemEl));
        if (idx >= 0) {
            announce(opts, label + ' movida para posição ' + (idx + 1) + ' de ' + newOrder.length + '.');
        }
        if (typeof opts.onChange === 'function') {
            opts.onChange(newOrder, { itemEl: itemEl, reason: 'keyboard' });
        }
        return true;
    }

    function bindKeyboardHandlers(container, opts) {
        if (container._mpReorderKbBound) {
            return;
        }
        container._mpReorderKbBound = true;

        // Clicks nas setas (apenas se forem injetadas)
        container.addEventListener('click', function (ev) {
            var up = ev.target.closest && ev.target.closest('.mp-reorder-arrow--up');
            var down = ev.target.closest && ev.target.closest('.mp-reorder-arrow--down');
            if (!up && !down) {
                return;
            }
            ev.preventDefault();
            ev.stopPropagation();
            var item = (up || down).closest(opts.itemSelector);
            if (!item) {
                return;
            }
            moveItem(container, item, up ? -1 : 1, opts);
            var nextFocus = item.querySelector(up ? '.mp-reorder-arrow--up' : '.mp-reorder-arrow--down');
            if (nextFocus) {
                try { nextFocus.focus(); } catch (e) { /* ignore */ }
            }
        });

        // Setas do teclado quando o grip está focado (acessibilidade total mesmo sem botões visíveis)
        container.addEventListener('keydown', function (ev) {
            var target = ev.target;
            if (!target || !target.closest) {
                return;
            }
            var grip = target.closest('.mp-drag-grip');
            if (!grip) {
                return;
            }
            var key = ev.key;
            if (key !== 'ArrowUp' && key !== 'ArrowDown') {
                return;
            }
            ev.preventDefault();
            var item = grip.closest(opts.itemSelector);
            if (!item) {
                return;
            }
            moveItem(container, item, key === 'ArrowUp' ? -1 : 1, opts);
            // Manter foco no grip para permitir movimentos sucessivos
            try { grip.focus(); } catch (e) { /* ignore */ }
        });

        // Impede que click no grip dispare o click do item pai (que abriria detalhes)
        container.addEventListener('click', function (ev) {
            if (ev.target && ev.target.closest && ev.target.closest('.mp-drag-grip')) {
                ev.stopPropagation();
                ev.preventDefault();
            }
        }, true);
    }

    function init(opts) {
        opts = opts || {};
        if (!opts.container || !opts.itemSelector || typeof opts.getId !== 'function') {
            throw new Error('MpCursoReorder.init: opções obrigatórias em falta (container, itemSelector, getId).');
        }
        if (typeof window.Sortable !== 'function') {
            throw new Error('MpCursoReorder.init: SortableJS não está carregado.');
        }
        if (opts.injectControls === undefined) {
            opts.injectControls = 'grip-only';
        }
        if (!opts.handleSelector) {
            opts.handleSelector = '.mp-drag-grip';
        }

        var container = opts.container;

        function applyControlsToAll() {
            var nodes = container.querySelectorAll(opts.itemSelector);
            for (var i = 0; i < nodes.length; i++) {
                ensureControls(nodes[i], opts);
            }
        }

        applyControlsToAll();

        var sortable = new window.Sortable(container, {
            animation: REDUCED_MOTION ? 0 : 180,
            handle: opts.handleSelector,
            draggable: opts.itemSelector,
            ghostClass: 'mp-sortable-ghost',
            chosenClass: 'mp-sortable-chosen',
            dragClass: 'mp-sortable-drag',
            forceFallback: false,
            onStart: function () {
                document.body.classList.add('mp-reorder-dragging');
            },
            onEnd: function (evt) {
                document.body.classList.remove('mp-reorder-dragging');
                if (evt.oldIndex === evt.newIndex) {
                    return;
                }
                var newOrder = collectOrder(container, opts);
                var label = '';
                try {
                    label = opts.getLabel ? String(opts.getLabel(evt.item) || 'Atividade') : 'Atividade';
                } catch (e) {
                    label = 'Atividade';
                }
                announce(opts, label + ' movida para posição ' + (evt.newIndex + 1) + ' de ' + newOrder.length + '.');
                if (typeof opts.onChange === 'function') {
                    opts.onChange(newOrder, { itemEl: evt.item, reason: 'drag' });
                }
            }
        });

        var instance = {
            destroy: function () {
                try { sortable.destroy(); } catch (e) { /* ignore */ }
                // Remove controlos injetados
                var nodes = container.querySelectorAll('[data-mp-reorder-controls="1"]');
                for (var i = 0; i < nodes.length; i++) {
                    if (nodes[i].parentNode) {
                        nodes[i].parentNode.removeChild(nodes[i]);
                    }
                }
                container._mpReorderKbBound = false;
                document.body.classList.remove('mp-reorder-dragging');
            },
            refresh: function () {
                applyControlsToAll();
            },
            getOrder: function () {
                return collectOrder(container, opts);
            },
            setOrder: function (ids) {
                if (!Array.isArray(ids)) {
                    return;
                }
                var byId = {};
                var nodes = container.querySelectorAll(opts.itemSelector);
                for (var i = 0; i < nodes.length; i++) {
                    var id;
                    try { id = opts.getId(nodes[i]); } catch (e) { id = null; }
                    if (id != null) {
                        byId[id] = nodes[i];
                    }
                }
                for (var j = 0; j < ids.length; j++) {
                    var node = byId[ids[j]];
                    if (node) {
                        container.appendChild(node);
                    }
                }
            }
        };

        bindKeyboardHandlers(container, opts);
        return instance;
    }

    window.MpCursoReorder = { init: init };
})();
