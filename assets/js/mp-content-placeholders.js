/**
 * Placeholders multimédia (HTML + deteção) para alinhar Twig e JS dinâmico.
 * Aspeto no tema escuro: dash-a11y.css; no claro, regras espelhadas em atividade_detalhes, detalhes_* e regras_seguranca.
 */
(function () {
    'use strict';

    var SVG_ICON =
        '<svg class="mp-content-media-placeholder__icon" width="48" height="48" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">' +
        '<path d="M4 16L8.586 11.414C9.367 10.633 10.633 10.633 11.414 11.414L16 16M14 14L15.586 12.414C16.367 11.633 17.633 11.633 18.414 12.414L20 14M14 8H14.01M6 20H18C19.105 20 20 19.105 20 18V6C20 4.895 19.105 4 18 4H6C4.895 4 4 4.895 4 6V18C4 19.105 4.895 20 6 20Z" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>' +
        '</svg>';

    function escAttr(s) {
        return String(s || '')
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    function wrap(layout, label) {
        var l = escAttr(label);
        return (
            '<div class="mp-content-media-placeholder mp-content-media-placeholder--' +
            layout +
            '" role="img" aria-label="' +
            l +
            '">' +
            '<div class="mp-content-media-placeholder__inner">' +
            '<span class="mp-content-media-placeholder__frame" aria-hidden="true"></span>' +
            SVG_ICON +
            '<span class="mp-content-media-placeholder__label">' +
            l +
            '</span>' +
            '</div></div>'
        );
    }

    /** Hero com duas linhas (detalhe atividade — alinha SSR Twig com label_line2). */
    function wrapHeroTwoLines(line1, line2) {
        var a = escAttr(String(line1 || '') + ' ' + String(line2 || ''));
        var l1 = escAttr(line1);
        var l2 = escAttr(line2);
        return (
            '<div class="mp-content-media-placeholder mp-content-media-placeholder--hero" role="img" aria-label="' +
            a +
            '">' +
            '<div class="mp-content-media-placeholder__inner">' +
            '<span class="mp-content-media-placeholder__frame" aria-hidden="true"></span>' +
            SVG_ICON +
            '<span class="mp-content-media-placeholder__label mp-content-media-placeholder__label--stack">' +
            '<span class="mp-content-media-placeholder__label-line">' +
            l1 +
            '</span>' +
            '<span class="mp-content-media-placeholder__label-line">' +
            l2 +
            '</span>' +
            '</span>' +
            '</div></div>'
        );
    }

    function isConteudoPlaceholderUrl(url) {
        return String(url || '').indexOf('/imagem_conteudo/default.png') !== -1;
    }

    function isMiniaturaPlaceholderUrl(url) {
        var u = String(url || '');
        if (!u) return true;
        if (u.indexOf('/atividades_miniaturas/') === -1) return false;
        return /\.svg(\?|#|$)/i.test(u) || u.indexOf('default.png') !== -1;
    }

    function clearPlaceholderNodes(el) {
        if (!el) return;
        el.querySelectorAll('.mp-content-media-placeholder').forEach(function (n) {
            n.remove();
        });
    }

    function clearTeacherHeroDisciplinaNodes(el) {
        if (!el) return;
        el.querySelectorAll('.mp-content-media-placeholder, .disciplina-hero-miniatura-placeholder').forEach(function (n) {
            n.remove();
        });
    }

    /** Placeholder “Destaque atividade” (detalhes disciplina — alinha tema escuro com atividades/detalhes). */
    function wrapDisciplinaDestaquePlaceholder(corClara, cor) {
        return (
            '<div class="disciplina-hero-miniatura-placeholder" role="img" aria-label="Destaque atividade" style="background-color: ' +
            escAttr(corClara || '#DCFCE1') +
            '; --atividade-materia-cor: ' +
            escAttr(cor || '#166534') +
            ';">' +
            '<span class="disciplina-hero-miniatura-placeholder__line">Destaque</span>' +
            '<span class="disciplina-hero-miniatura-placeholder__line">atividade</span>' +
            '</div>'
        );
    }

    function syncLessonIllustration(el, imageUrl, isPlaceholder) {
        if (!el) return;
        var safe = String(imageUrl || '').replace(/'/g, "\\'");
        if (isPlaceholder) {
            el.classList.add('lesson-illustration--placeholder');
            clearPlaceholderNodes(el);
            el.insertAdjacentHTML('beforeend', wrapHeroTwoLines('Imagem', 'conteúdo'));
            el.style.backgroundImage = "url('" + safe + "')";
        } else {
            el.classList.remove('lesson-illustration--placeholder');
            clearPlaceholderNodes(el);
            el.style.backgroundImage = "url('" + safe + "')";
        }
    }

    function isTeacherHeroPlaceholderUrl(url) {
        return isConteudoPlaceholderUrl(url) || isMiniaturaPlaceholderUrl(url);
    }

    function syncTeacherHero(el, imageUrl, label) {
        if (!el) return;
        var text = label || 'Miniatura da atividade';
        var safe = String(imageUrl || '').replace(/'/g, "\\'");
        if (isTeacherHeroPlaceholderUrl(imageUrl)) {
            el.classList.add('teacher-hero--placeholder');
            clearPlaceholderNodes(el);
            el.insertAdjacentHTML('beforeend', wrap('banner', text));
            el.style.backgroundImage = "url('" + safe + "')";
        } else {
            el.classList.remove('teacher-hero--placeholder');
            clearPlaceholderNodes(el);
            el.style.backgroundImage = "url('" + safe + "')";
        }
    }

    function syncTeacherHeroDisciplina(el, imageUrl, corClara, cor) {
        if (!el) return;
        var safe = String(imageUrl || '').replace(/'/g, "\\'");
        var cc = corClara || '#DCFCE1';
        var c = cor || '#166534';
        if (isTeacherHeroPlaceholderUrl(imageUrl)) {
            el.classList.add('teacher-hero--placeholder');
            el.classList.add('teacher-hero--destaque-placeholder');
            clearTeacherHeroDisciplinaNodes(el);
            el.insertAdjacentHTML('beforeend', wrapDisciplinaDestaquePlaceholder(cc, c));
            el.style.backgroundImage = "url('" + safe + "')";
        } else {
            el.classList.remove('teacher-hero--placeholder');
            el.classList.remove('teacher-hero--destaque-placeholder');
            clearTeacherHeroDisciplinaNodes(el);
            el.style.backgroundImage = "url('" + safe + "')";
        }
    }

    /** Banner do detalhe do curso (/dash/curso/id): placeholder claro em regras_seguranca.css, escuro em dash-a11y. */
    function syncRegrasDetailBanner(el, imageUrl, corMateria, corClara) {
        if (!el) return;
        var safe = String(imageUrl || '').replace(/'/g, "\\'");
        var isPh = isConteudoPlaceholderUrl(imageUrl);
        var cm = corMateria || '#166534';
        var cc = corClara || '#DCFCE1';
        if (isPh) {
            el.classList.add('regras-detail-banner-bus--media-placeholder');
            clearPlaceholderNodes(el);
            el.insertAdjacentHTML('beforeend', wrapHeroTwoLines('Imagem', 'conteúdo'));
            el.style.backgroundImage = "url('" + safe + "')";
            el.style.setProperty('--atividade-materia-cor', cm);
            el.style.backgroundColor = cc;
        } else {
            el.classList.remove('regras-detail-banner-bus--media-placeholder');
            clearPlaceholderNodes(el);
            el.style.backgroundImage = "url('" + safe + "')";
            el.style.removeProperty('--atividade-materia-cor');
            el.style.removeProperty('background-color');
        }
    }

    window.mpMediaPlaceholder = {
        isConteudoPlaceholderUrl: isConteudoPlaceholderUrl,
        isMiniaturaPlaceholderUrl: isMiniaturaPlaceholderUrl,
        isTeacherHeroPlaceholderUrl: isTeacherHeroPlaceholderUrl,
        wrap: wrap,
        wrapHeroTwoLines: wrapHeroTwoLines,
        syncLessonIllustration: syncLessonIllustration,
        syncTeacherHero: syncTeacherHero,
        syncTeacherHeroDisciplina: syncTeacherHeroDisciplina,
        syncRegrasDetailBanner: syncRegrasDetailBanner,
        clearPlaceholderNodes: clearPlaceholderNodes
    };
})();
