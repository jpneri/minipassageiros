/**
 * Lightbox para opções com imagem (MC + CM — Aprender + Revisão).
 */
(function () {
    'use strict';

    var EXPAND_SELECTOR = '[data-mp-mc-img-expand]';
    var CARD_SELECTOR = [
        '.page-3-answer-btn--image',
        '.revisar-page-3-answer-btn--image',
        '.page-7-answer-btn-multi--image',
        '.revisar-page-7-answer-btn-vertical--image',
        '.revisar-page-7-list-item--image'
    ].join(', ');
    var IMG_SELECTOR = '.page-3-answer-img, .revisar-page-3-answer-img, .page-7-answer-img, .revisar-page-7-answer-img';
    var CAPTION_SELECTOR = '.page-3-answer-img-caption, .revisar-page-3-answer-img-caption';
    var lightboxEl = null;
    var lastFocusEl = null;

    function expandBtnHtml() {
        return '<span role="button" tabindex="0" class="mp-mc-opt-expand" data-mp-mc-img-expand'
            + ' aria-label="Ver imagem em tamanho grande" title="Ver imagem">'
            + '<svg class="mp-mc-opt-expand__icon" xmlns="http://www.w3.org/2000/svg" width="14" height="14"'
            + ' viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"'
            + ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            + '<path d="M15 3h6v6"/><path d="M9 21H3v-6"/>'
            + '<path d="M21 3l-7 7"/><path d="M3 21l7-7"/>'
            + '</svg></span>';
    }

    function ensureLightbox() {
        if (lightboxEl) return lightboxEl;

        lightboxEl = document.createElement('div');
        lightboxEl.className = 'mp-mc-img-lightbox';
        lightboxEl.hidden = true;
        lightboxEl.setAttribute('role', 'dialog');
        lightboxEl.setAttribute('aria-modal', 'true');
        lightboxEl.setAttribute('aria-label', 'Imagem ampliada');
        lightboxEl.innerHTML =
            '<button type="button" class="mp-mc-img-lightbox__close" data-mp-mc-img-close aria-label="Fechar">'
            + '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"'
            + ' fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true">'
            + '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>'
            + '</svg></button>'
            + '<button type="button" class="mp-mc-img-lightbox__backdrop" data-mp-mc-img-close tabindex="-1" aria-label="Fechar"></button>'
            + '<div class="mp-mc-img-lightbox__stage">'
            + '<img class="mp-mc-img-lightbox__img" alt="" decoding="async" />'
            + '<p class="mp-mc-img-lightbox__caption" hidden></p>'
            + '</div>';

        document.body.appendChild(lightboxEl);

        lightboxEl.addEventListener('click', function (e) {
            if (e.target.closest('[data-mp-mc-img-close]')) {
                closeLightbox();
            }
        });

        document.addEventListener('keydown', function (e) {
            if (!lightboxEl || lightboxEl.hidden) return;
            if (e.key === 'Escape') {
                e.preventDefault();
                closeLightbox();
            }
        });

        return lightboxEl;
    }

    function openLightbox(src, alt, caption) {
        if (!src) return;
        var lb = ensureLightbox();
        var img = lb.querySelector('.mp-mc-img-lightbox__img');
        var capEl = lb.querySelector('.mp-mc-img-lightbox__caption');
        img.src = src;
        img.alt = alt || '';
        if (capEl) {
            var capText = String(caption || '').trim();
            capEl.textContent = capText;
            capEl.hidden = !capText;
        }
        lastFocusEl = document.activeElement;
        lb.hidden = false;
        document.body.classList.add('mp-mc-img-lightbox-open');
        var closeBtn = lb.querySelector('.mp-mc-img-lightbox__close');
        if (closeBtn) closeBtn.focus();
    }

    function closeLightbox() {
        if (!lightboxEl || lightboxEl.hidden) return;
        lightboxEl.hidden = true;
        document.body.classList.remove('mp-mc-img-lightbox-open');
        var img = lightboxEl.querySelector('.mp-mc-img-lightbox__img');
        if (img) {
            img.removeAttribute('src');
            img.alt = '';
        }
        var capEl = lightboxEl.querySelector('.mp-mc-img-lightbox__caption');
        if (capEl) {
            capEl.textContent = '';
            capEl.hidden = true;
        }
        if (lastFocusEl && typeof lastFocusEl.focus === 'function') {
            lastFocusEl.focus();
        }
        lastFocusEl = null;
    }

    function findOptionImage(expandEl) {
        var card = expandEl.closest(CARD_SELECTOR);
        if (!card) return null;
        return card.querySelector(IMG_SELECTOR);
    }

    function openFromExpand(expandEl) {
        var card = expandEl.closest(CARD_SELECTOR);
        var img = findOptionImage(expandEl);
        if (!img) return;
        var src = (img.currentSrc || img.src || '').trim();
        if (!src) return;
        var captionEl = card ? card.querySelector(CAPTION_SELECTOR) : null;
        var caption = captionEl ? String(captionEl.textContent || '').trim() : '';
        openLightbox(src, img.alt || '', caption);
    }

    function onExpandActivate(e) {
        var expandEl = e.target.closest(EXPAND_SELECTOR);
        if (!expandEl) return;

        e.preventDefault();
        e.stopPropagation();
        openFromExpand(expandEl);
    }

    document.addEventListener('click', onExpandActivate, true);

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        var expandEl = e.target.closest(EXPAND_SELECTOR);
        if (!expandEl) return;
        e.preventDefault();
        e.stopPropagation();
        openFromExpand(expandEl);
    }, true);

    window.mpMcOptionExpandBtnHtml = expandBtnHtml;
})();
