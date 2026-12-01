/**
 * Lista estilo teacher-layout: 1 clique selecciona (inclui clique no título com <a>);
 * 2 cliques no mesmo item navegam. Evita navegar ao clicar rápido em itens diferentes.
 */
(function (w) {
    'use strict';

    /**
     * @param {HTMLElement} item
     * @param {{ onSelect: function(Event): void, getNavigateUrl?: function(): string }} opts
     */
    function bindItem(item, opts) {
        if (!item || !opts || typeof opts.onSelect !== 'function') {
            return;
        }

        item.addEventListener('click', function (e) {
            var link = item.querySelector('a');
            if (link && (link === e.target || (typeof link.contains === 'function' && link.contains(e.target)))) {
                e.preventDefault();
            }
            opts.onSelect(e);
        });

        item.addEventListener('dblclick', function (e) {
            e.preventDefault();
            if (typeof e.stopPropagation === 'function') {
                e.stopPropagation();
            }
            var url = '';
            if (typeof opts.getNavigateUrl === 'function') {
                try {
                    url = opts.getNavigateUrl() || '';
                } catch (err) {}
            }
            if (!url) {
                var l = item.querySelector('a');
                url = l ? l.getAttribute('href') || '' : '';
            }
            url = String(url).trim();
            if (url && url !== '#' && url.toLowerCase().indexOf('javascript:') !== 0) {
                w.location.assign(url);
            }
        });
    }

    w.MiniPassageirosTeacherList = { bindItem: bindItem };
})(window);
