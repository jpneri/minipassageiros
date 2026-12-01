// Página Atividade Detalhes - Sistema de Abas
document.addEventListener('DOMContentLoaded', function() {
    const tabButtons = document.querySelectorAll('.atividade-tab-btn');
    const tabContents = document.querySelectorAll('.atividade-tab-content');
    
    // Função para alternar entre as abas
    function switchTab(tabName) {
        // Remove active de todos os botões
        tabButtons.forEach(btn => {
            btn.classList.remove('active');
        });
        
        // Esconde todo o conteúdo
        tabContents.forEach(content => {
            content.style.display = 'none';
        });
        
        // Ativa o botão clicado
        const activeButton = document.querySelector(`[data-tab="${tabName}"]`);
        if (activeButton) {
            activeButton.classList.add('active');
        }
        
        // Mostra o conteúdo correspondente
        const activeContent = document.getElementById(`tab-${tabName}`);
        if (activeContent) {
            activeContent.style.display = 'block';
        }
    }
    
    // Adiciona event listeners aos botões
    tabButtons.forEach(button => {
        button.addEventListener('click', function() {
            if (button.hasAttribute('hidden')) {
                return;
            }
            const tabName = this.getAttribute('data-tab');
            if (tabName) {
                switchTab(tabName);
            }
        });
    });
    
    // Por padrão, mostra a aba "Conteúdo"
    switchTab('conteudo');
    
    // Botão "Na minha lista" com animação
    const listButton = document.getElementById('botao-lista');
    if (listButton) {
        listButton.addEventListener('click', function() {
            // Toggle da classe ativo (o CSS cuida da animação)
            this.classList.toggle('ativo');
            
            // Adicionar lógica para guardar no backend, se necessário
            // Exemplo: fetch('/api/atividades/toggle-list', { method: 'POST', body: JSON.stringify({ atividadeId: id }) });
        });
    }

    initMpTabConteudoImageLightbox();
});

/**
 * Lightbox nas imagens do HTML do separador Conteúdo (#tab-conteudo): tamanho próximo ao original até ao limite do ecrã.
 */
function initMpTabConteudoImageLightbox() {
    var root = document.getElementById('tab-conteudo');
    if (!root) {
        return;
    }

    if (document.getElementById('mp-img-lightbox')) {
        return;
    }

    var html =
        '<div id="mp-img-lightbox" class="mp-img-lightbox mp-img-lightbox--hidden" role="dialog" aria-modal="true" aria-label="Visualização da imagem" aria-hidden="true">' +
        '<div class="mp-img-lightbox__backdrop" data-mp-lb-close tabindex="-1"></div>' +
        '<div class="mp-img-lightbox__frame" role="document">' +
        '<button type="button" class="mp-img-lightbox__close" aria-label="Fechar visualização">&times;</button>' +
        '<div class="mp-img-lightbox__stage"><img class="mp-img-lightbox__img" alt="" decoding="async" /></div>' +
        '<p class="mp-img-lightbox__caption" hidden></p>' +
        '</div></div>';

    document.body.insertAdjacentHTML('beforeend', html);

    var lb = document.getElementById('mp-img-lightbox');
    var backdrop = lb.querySelector('.mp-img-lightbox__backdrop');
    var closeBtn = lb.querySelector('.mp-img-lightbox__close');
    var imgEl = lb.querySelector('.mp-img-lightbox__img');
    var capEl = lb.querySelector('.mp-img-lightbox__caption');
    var lastFocus = null;

    function isDecorativeOrExcluded(img) {
        if (!img || img.tagName !== 'IMG') {
            return true;
        }
        if (img.getAttribute('data-mp-no-lightbox') != null) {
            return true;
        }
        if (img.closest('.mp-content-media-placeholder')) {
            return true;
        }
        var src = (img.currentSrc || img.getAttribute('src') || '').trim();
        return !src;
    }

    function captionFor(img) {
        var cap = '';
        var fig = img.closest('figure');
        if (fig) {
            var fc = fig.querySelector('figcaption');
            if (fc) {
                cap = (fc.textContent || '').replace(/\u00a0/g, ' ').trim();
            }
        }
        if (!cap) {
            cap = (img.getAttribute('alt') || '').trim();
        }
        return cap;
    }

    function openFrom(img) {
        var src = img.currentSrc || img.src;
        if (!src) {
            return;
        }
        lastFocus = document.activeElement;
        imgEl.src = src;
        imgEl.alt = img.getAttribute('alt') || '';
        var cap = captionFor(img);
        if (cap) {
            capEl.textContent = cap;
            capEl.removeAttribute('hidden');
        } else {
            capEl.textContent = '';
            capEl.setAttribute('hidden', '');
        }
        lb.classList.remove('mp-img-lightbox--hidden');
        lb.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        closeBtn.focus();
    }

    function closeLb() {
        lb.classList.add('mp-img-lightbox--hidden');
        lb.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        imgEl.removeAttribute('src');
        imgEl.alt = '';
        if (lastFocus && typeof lastFocus.focus === 'function') {
            try {
                lastFocus.focus();
            } catch (e1) {}
        }
        lastFocus = null;
    }

    root.addEventListener('click', function(ev) {
        var t = ev.target;
        if (!t || t.tagName !== 'IMG') {
            return;
        }
        if (isDecorativeOrExcluded(t)) {
            return;
        }
        ev.preventDefault();
        ev.stopPropagation();
        openFrom(t);
    });

    backdrop.addEventListener('click', closeLb);
    closeBtn.addEventListener('click', closeLb);

    document.addEventListener('keydown', function(ev) {
        if (ev.key !== 'Escape') {
            return;
        }
        if (lb.classList.contains('mp-img-lightbox--hidden')) {
            return;
        }
        ev.preventDefault();
        closeLb();
    });
}

