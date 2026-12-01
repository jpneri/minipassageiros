/**
 * ============================================================================
 * MpDisciplinasChips — componente utilitário de chips de disciplina(s)
 * ----------------------------------------------------------------------------
 * Item 6 Fase 1: a partir desta versão as atividades são multi-disciplina e
 * deixam de ter o conceito de "disciplina principal". Sempre que precisarmos
 * de renderizar as disciplinas associadas a uma atividade no frontend, este
 * helper é o ponto canónico:
 *
 *   const html = window.MpDisciplinasChips.renderHtml(atividade.disciplinas);
 *   container.innerHTML = html;
 *
 * Cada chip recebe a classe base `.regras-activity-tag` mais a classe
 * modificadora derivada do `slug` (ex.: `portugues`, `matematica`). A ordem
 * dos chips é sempre alfabética por nome — o backend já devolve ordenado,
 * mas reforçamos aqui para garantir consistência caso o consumidor passe
 * uma ordem arbitrária.
 *
 * Aceita dois formatos de input por conveniência:
 *   - array de objectos `{ id, nome, slug, cor? }` (formato canónico do backend)
 *   - string única (ex.: legado `atividade.disciplina`) — neste caso é
 *     embrulhada num array de 1 elemento para manter o output coerente.
 * ============================================================================
 */
(function () {
    'use strict';

    if (typeof window === 'undefined') return;
    if (window.MpDisciplinasChips) return; // singleton

    function escapeHtml(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    /**
     * Normaliza um nome de disciplina em slug CSS (fallback quando o backend
     * não envia `slug`). Mantém compatibilidade com a derivação histórica
     * usada em `templates/curso/index.html.twig`.
     */
    function slugifyFallback(nome) {
        if (!nome) return '';
        return String(nome)
            .toLowerCase()
            .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');
    }

    function normalizeList(disciplinas) {
        if (disciplinas == null) return [];
        if (typeof disciplinas === 'string') {
            var nome = disciplinas.trim();
            return nome ? [{ id: 0, nome: nome, slug: slugifyFallback(nome) }] : [];
        }
        if (!Array.isArray(disciplinas)) return [];
        var out = [];
        for (var i = 0; i < disciplinas.length; i++) {
            var d = disciplinas[i];
            if (!d) continue;
            if (typeof d === 'string') {
                var nm = d.trim();
                if (!nm) continue;
                out.push({ id: 0, nome: nm, slug: slugifyFallback(nm) });
                continue;
            }
            var nome2 = String(d.nome || '').trim();
            if (!nome2) continue;
            var slug = String(d.slug || '').trim() || slugifyFallback(nome2);
            out.push({
                id: Number(d.id) || 0,
                nome: nome2,
                slug: slug,
                cor: d.cor || null
            });
        }
        return out;
    }

    function sortByNome(list) {
        return list.slice().sort(function (a, b) {
            return String(a.nome).localeCompare(String(b.nome), 'pt');
        });
    }

    function dedupe(list) {
        var seenById = Object.create(null);
        var seenByName = Object.create(null);
        var out = [];
        for (var i = 0; i < list.length; i++) {
            var d = list[i];
            var keyId = d.id ? 'id:' + d.id : null;
            var keyNm = 'nm:' + d.nome.toLowerCase();
            if (keyId && seenById[keyId]) continue;
            if (seenByName[keyNm]) continue;
            if (keyId) seenById[keyId] = true;
            seenByName[keyNm] = true;
            out.push(d);
        }
        return out;
    }

    /**
     * Renderiza a lista de chips como HTML.
     *
     * @param {Array<object>|string} disciplinas
     * @param {object} [opts]
     * @param {string} [opts.baseClass='regras-activity-tag']
     * @returns {string}
     */
    function renderHtml(disciplinas, opts) {
        opts = opts || {};
        var baseClass = opts.baseClass || 'regras-activity-tag';
        var list = dedupe(sortByNome(normalizeList(disciplinas)));
        if (!list.length) return '';
        return list.map(function (d) {
            var cls = baseClass + (d.slug ? ' ' + escapeHtml(d.slug) : '');
            return '<span class="' + cls + '">' + escapeHtml(d.nome) + '</span>';
        }).join('');
    }

    /**
     * Variante que devolve DOM nodes em vez de string HTML — útil quando o
     * consumidor já tem um container e quer fazer `appendChild` controlado.
     *
     * @returns {DocumentFragment}
     */
    function renderFragment(disciplinas, opts) {
        opts = opts || {};
        var baseClass = opts.baseClass || 'regras-activity-tag';
        var list = dedupe(sortByNome(normalizeList(disciplinas)));
        var frag = document.createDocumentFragment();
        list.forEach(function (d) {
            var span = document.createElement('span');
            span.className = baseClass + (d.slug ? ' ' + d.slug : '');
            span.textContent = d.nome;
            frag.appendChild(span);
        });
        return frag;
    }

    /**
     * Conveniência para o consumidor que quer apenas a primeira disciplina
     * (ex.: rotular um cabeçalho compacto). Devolve o objecto normalizado ou
     * `null` se a lista estiver vazia.
     */
    function primeira(disciplinas) {
        var list = dedupe(sortByNome(normalizeList(disciplinas)));
        return list.length ? list[0] : null;
    }

    window.MpDisciplinasChips = {
        renderHtml: renderHtml,
        renderFragment: renderFragment,
        primeira: primeira,
        _normalize: normalizeList,
        _slugify: slugifyFallback
    };
})();
