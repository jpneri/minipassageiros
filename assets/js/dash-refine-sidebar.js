/**
 * Comportamento comum do painel «Pesquisar / Refinar» (alinhado a /dash/respostas).
 * Expõe window.MpDashRefine.
 */
(function (global) {
    'use strict';

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function initToggles() {
        if (global.__mpDashRefineTogglesBound) {
            return;
        }
        global.__mpDashRefineTogglesBound = true;
        document.querySelectorAll('.refine-item-toggle').forEach(function (item) {
            item.addEventListener('click', function (e) {
                e.stopPropagation();
                var dropdown = this.nextElementSibling;
                if (!dropdown || !dropdown.classList.contains('refine-dropdown')) {
                    return;
                }
                var isOpen = dropdown.classList.contains('open');
                document.querySelectorAll('.refine-dropdown').forEach(function (dd) {
                    if (dd !== dropdown) {
                        dd.classList.remove('open');
                    }
                });
                document.querySelectorAll('.refine-item-toggle').forEach(function (tgl) {
                    if (tgl !== item) {
                        tgl.classList.remove('active');
                    }
                });
                if (isOpen) {
                    dropdown.classList.remove('open');
                    this.classList.remove('active');
                } else {
                    dropdown.classList.add('open');
                    this.classList.add('active');
                }
            });
        });
    }

    function initCloseOnOutsideClick() {
        if (global.__mpDashRefineOutsideBound) {
            return;
        }
        global.__mpDashRefineOutsideBound = true;
        document.addEventListener('click', function (e) {
            if (!e.target.closest('.refine-group')) {
                document.querySelectorAll('.refine-dropdown').forEach(function (dd) {
                    dd.classList.remove('open');
                });
                document.querySelectorAll('.refine-item-toggle').forEach(function (tgl) {
                    tgl.classList.remove('active');
                });
            }
        });
    }

    function debounce(fn, ms) {
        var t;
        ms = ms || 300;
        return function () {
            var ctx = this;
            var args = arguments;
            clearTimeout(t);
            t = setTimeout(function () {
                fn.apply(ctx, args);
            }, ms);
        };
    }

    /**
     * Chips sob #active-filters (mesmo HTML que /dash/respostas).
     * @param {HTMLElement|null} container
     * @param {ParentNode|null} inputsRoot — elemento que contém os inputs (ex.: painel lateral)
     * @param {{ onAfterRemove?: function(): void }}|undefined options
     */
    function renderFilterTags(container, inputsRoot, options) {
        options = options || {};
        if (!container || !inputsRoot) {
            return;
        }
        container.innerHTML = '';

        inputsRoot.querySelectorAll('input.filter-checkbox:checked').forEach(function (filter) {
            var val = filter.value;
            if (!val) {
                return;
            }
            var tag = document.createElement('div');
            tag.className = 'filter-tag';
            tag.innerHTML = '<span>' + esc(val) + '</span><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16" fill="none" class="filter-remove-icon" aria-hidden="true"><path d="M12 4L4 12M4 4L12 12" stroke="#6B7280" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
            tag.querySelector('.filter-remove-icon').addEventListener('click', function (e) {
                e.stopPropagation();
                filter.checked = false;
                renderFilterTags(container, inputsRoot, options);
                if (typeof options.onAfterRemove === 'function') {
                    options.onAfterRemove();
                }
            });
            container.appendChild(tag);
        });

        inputsRoot.querySelectorAll('input.filter-radio:checked').forEach(function (filter) {
            if (filter.value === 'todos') {
                return;
            }
            var val = filter.value;
            if (!val) {
                return;
            }
            var tag = document.createElement('div');
            tag.className = 'filter-tag';
            tag.innerHTML = '<span>' + esc(val) + '</span><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16" fill="none" class="filter-remove-icon" aria-hidden="true"><path d="M12 4L4 12M4 4L12 12" stroke="#6B7280" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
            tag.querySelector('.filter-remove-icon').addEventListener('click', function (e) {
                e.stopPropagation();
                filter.checked = false;
                var todos = inputsRoot.querySelector('input.filter-radio[value="todos"]');
                if (todos) {
                    todos.checked = true;
                }
                renderFilterTags(container, inputsRoot, options);
                if (typeof options.onAfterRemove === 'function') {
                    options.onAfterRemove();
                }
            });
            container.appendChild(tag);
        });
    }

    global.MpDashRefine = {
        esc: esc,
        initToggles: initToggles,
        initCloseOnOutsideClick: initCloseOnOutsideClick,
        debounce: debounce,
        renderFilterTags: renderFilterTags
    };
}(typeof window !== 'undefined' ? window : this));
