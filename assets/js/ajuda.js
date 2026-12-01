// Página de Ajuda - Mini Passageiros
// Funcionalidades para a Central de Ajuda

document.addEventListener('DOMContentLoaded', function() {
    // ============================================
    // 1. FUNCIONALIDADE DE PESQUISA
    // ============================================
    const searchInput = document.querySelector('.search-input');
    const faqItems = document.querySelectorAll('.faq-item');
    
    if (searchInput) {
        searchInput.addEventListener('input', function(e) {
            const searchTerm = e.target.value.toLowerCase().trim();
            filterFAQs(searchTerm, activeFilters);
        });
        
        // Limpar pesquisa ao clicar no ícone (opcional)
        const searchIcon = document.querySelector('.search-icon');
        if (searchIcon) {
            searchIcon.addEventListener('click', function() {
                searchInput.focus();
            });
        }
    }
    
    // ============================================
    // 2. FUNCIONALIDADE DE FILTROS
    // ============================================
    const filterCheckboxes = document.querySelectorAll('.filter-option input[type="checkbox"]');
    const btnClearFilters = document.querySelector('.btn-clear-filters');
    const btnApplyFilters = document.querySelector('.btn-apply-filters');
    const filterCategoryBtn = document.querySelector('.filter-category-btn');
    
    // Estado dos filtros
    let activeFilters = {
        'Todos': true,
        'Primeiros Passos': false,
        'Conta e Perfil': false,
        'Atividades': false,
        'Notificações': false,
        'Privacidade': false,
        'Problemas Técnicos': false
    };
    
    // Mapeamento de FAQs para categorias (baseado no conteúdo)
    const faqCategories = {
        0: ['Primeiros Passos'], // "Como faço o primeiro login"
        1: ['Primeiros Passos', 'Conta e Perfil'], // "O que é o ID de Aluno"
        2: ['Atividades'], // "Como posso aceder às atividades"
        3: ['Notificações'], // "Como gerir as minhas notificações"
        4: ['Privacidade'] // "Os meus dados estão seguros"
    };
    
    // Toggle do botão de categoria
    if (filterCategoryBtn) {
        filterCategoryBtn.addEventListener('click', function() {
            const filterOptions = document.querySelector('.filter-options');
            if (filterOptions) {
                const isVisible = filterOptions.style.display !== 'none';
                filterOptions.style.display = isVisible ? 'none' : 'flex';
            }
        });
    }
    
    // Gerir checkboxes
    filterCheckboxes.forEach(checkbox => {
        checkbox.addEventListener('change', function() {
            const label = this.closest('.filter-option');
            const filterName = label.querySelector('span').textContent.trim();
            
            // Se "Todos" foi marcado, desmarcar todos os outros
            if (filterName === 'Todos' && this.checked) {
                filterCheckboxes.forEach(cb => {
                    if (cb !== this) {
                        cb.checked = false;
                        const cbLabel = cb.closest('.filter-option');
                        const cbName = cbLabel.querySelector('span').textContent.trim();
                        activeFilters[cbName] = false;
                    }
                });
                activeFilters['Todos'] = true;
            } else if (filterName !== 'Todos' && this.checked) {
                // Se outro filtro foi marcado, desmarcar "Todos"
                const todosCheckbox = Array.from(filterCheckboxes).find(cb => {
                    const label = cb.closest('.filter-option');
                    return label && label.querySelector('span').textContent.trim() === 'Todos';
                });
                if (todosCheckbox) {
                    todosCheckbox.checked = false;
                    activeFilters['Todos'] = false;
                }
                activeFilters[filterName] = true;
            } else {
                activeFilters[filterName] = false;
                
                // Se nenhum filtro está marcado, marcar "Todos"
                const hasActiveFilter = Object.values(activeFilters).some((val, idx) => {
                    if (idx === 0) return false; // Pular "Todos"
                    return val === true;
                });
                
                if (!hasActiveFilter) {
                    const todosCheckbox = Array.from(filterCheckboxes).find(cb => {
                        const label = cb.closest('.filter-option');
                        return label && label.querySelector('span').textContent.trim() === 'Todos';
                    });
                    if (todosCheckbox) {
                        todosCheckbox.checked = true;
                        activeFilters['Todos'] = true;
                    }
                }
            }
        });
    });
    
    // Botão Limpar Filtros
    if (btnClearFilters) {
        btnClearFilters.addEventListener('click', function() {
            // Desmarcar todos os checkboxes
            filterCheckboxes.forEach(cb => {
                cb.checked = false;
            });
            
            // Marcar apenas "Todos"
            const todosCheckbox = Array.from(filterCheckboxes).find(cb => {
                const label = cb.closest('.filter-option');
                return label && label.querySelector('span').textContent.trim() === 'Todos';
            });
            if (todosCheckbox) {
                todosCheckbox.checked = true;
            }
            
            // Resetar estado
            activeFilters = {
                'Todos': true,
                'Primeiros Passos': false,
                'Conta e Perfil': false,
                'Atividades': false,
                'Notificações': false,
                'Privacidade': false,
                'Problemas Técnicos': false
            };
            
            // Aplicar filtros (mostrar todos)
            applyFilters();
        });
    }
    
    // Botão Aplicar Filtros
    if (btnApplyFilters) {
        btnApplyFilters.addEventListener('click', function() {
            applyFilters();
            
            // Feedback visual
            this.style.transform = 'scale(0.95)';
            setTimeout(() => {
                this.style.transform = 'scale(1)';
            }, 150);
        });
    }
    
    // Função para aplicar filtros
    function applyFilters() {
        const searchTerm = searchInput ? searchInput.value.toLowerCase().trim() : '';
        filterFAQs(searchTerm, activeFilters);
    }
    
    // ============================================
    // 3. FUNÇÃO DE FILTRAGEM DE FAQs
    // ============================================
    function filterFAQs(searchTerm = '', filters = null) {
        // Se não há filtros especificados, usar os ativos
        if (filters === null) {
            filters = activeFilters;
        }
        
        // Verificar se "Todos" está ativo
        const showAll = filters['Todos'] === true;
        
        faqItems.forEach((item, index) => {
            const question = item.querySelector('.faq-question');
            const content = item.querySelector('.faq-content');
            const questionText = question ? question.textContent.toLowerCase() : '';
            const contentText = content ? content.textContent.toLowerCase() : '';
            
            // Verificar filtro de categoria
            let matchesCategory = showAll;
            if (!showAll) {
                const itemCategories = faqCategories[index] || [];
                matchesCategory = itemCategories.some(cat => filters[cat] === true);
            }
            
            // Verificar termo de pesquisa
            const matchesSearch = !searchTerm || 
                questionText.includes(searchTerm) || 
                contentText.includes(searchTerm);
            
            // Mostrar ou ocultar item
            if (matchesCategory && matchesSearch) {
                item.style.display = '';
            } else {
                item.style.display = 'none';
                // Fechar item se estiver aberto
                item.classList.remove('active');
            }
        });
        
        // Mostrar mensagem se não houver resultados
        showNoResultsMessage(searchTerm, filters);
    }
    
    // Função para mostrar mensagem quando não há resultados
    function showNoResultsMessage(searchTerm, filters) {
        const faqContainer = document.querySelector('.faq-container');
        if (!faqContainer) return;
        
        // Remover mensagem existente
        const existingMessage = faqContainer.querySelector('.no-results-message');
        if (existingMessage) {
            existingMessage.remove();
        }
        
        // Verificar se há itens visíveis
        const visibleItems = Array.from(faqItems).filter(item => 
            item.style.display !== 'none'
        );
        
        if (visibleItems.length === 0) {
            const message = document.createElement('div');
            message.className = 'no-results-message';
            message.style.cssText = `
                text-align: center;
                padding: 48px 24px;
                color: #6B7280;
            `;
            message.innerHTML = `
                <i class="fas fa-search" style="font-size: 48px; margin-bottom: 16px; opacity: 0.5;"></i>
                <h3 style="font-size: 18px; font-weight: 600; color: #1F2937; margin: 0 0 8px 0;">Nenhum resultado encontrado</h3>
                <p style="font-size: 14px; margin: 0;">Tenta ajustar os filtros ou pesquisar por outros termos.</p>
            `;
            faqContainer.appendChild(message);
        }
    }
    
    // ============================================
    // 4. FUNCIONALIDADE DE TOGGLE FAQ (MELHORADA)
    // ============================================
    const faqHeaders = document.querySelectorAll('.faq-header');
    
    // Função para calcular altura real do conteúdo
    function getContentHeight(contentElement) {
        if (!contentElement) return 0;
        
        // Guardar todos os estilos atuais
        const originalMaxHeight = contentElement.style.maxHeight;
        const originalOverflow = contentElement.style.overflow;
        const originalDisplay = contentElement.style.display;
        const originalVisibility = contentElement.style.visibility;
        const originalPosition = contentElement.style.position;
        const originalHeight = contentElement.style.height;
        const originalPadding = contentElement.style.padding;
        
        // Obter estilos computados para padding
        const computedStyle = window.getComputedStyle(contentElement);
        const paddingTop = parseInt(computedStyle.paddingTop) || 0;
        const paddingBottom = parseInt(computedStyle.paddingBottom) || 0;
        
        // Remover todas as restrições temporariamente para medir altura real
        contentElement.style.maxHeight = 'none';
        contentElement.style.height = 'auto';
        contentElement.style.overflow = 'visible';
        contentElement.style.display = 'block';
        contentElement.style.visibility = 'visible';
        contentElement.style.position = 'static';
        contentElement.style.padding = computedStyle.padding;
        
        // Forçar reflow para garantir que o navegador recalcula
        void contentElement.offsetHeight;
        
        // Medir altura real do conteúdo incluindo todo o padding
        // Usar scrollHeight que inclui padding interno
        const height = contentElement.scrollHeight;
        
        // Não adicionar margem extra - usar altura exata
        const finalHeight = height;
        
        // Restaurar todos os estilos originais
        contentElement.style.maxHeight = originalMaxHeight;
        contentElement.style.height = originalHeight;
        contentElement.style.overflow = originalOverflow;
        contentElement.style.display = originalDisplay;
        contentElement.style.visibility = originalVisibility;
        contentElement.style.position = originalPosition;
        contentElement.style.padding = originalPadding;
        
        return finalHeight;
    }
    
    // Função para animar abertura do FAQ (simplificada como na demo)
    function openFaq(faqItem, contentElement) {
        if (!faqItem || !contentElement) return;
        // Apenas adicionar a classe active - o CSS cuida da animação
        faqItem.classList.add('active');
        
        // Scroll suave para o item se necessário
        setTimeout(() => {
            const rect = faqItem.getBoundingClientRect();
            const viewportHeight = window.innerHeight;
            const itemTop = rect.top;
            const itemBottom = rect.bottom;
            
            // Verificar se o item está completamente visível
            const isFullyVisible = itemTop >= 0 && itemBottom <= viewportHeight;
            
            if (!isFullyVisible) {
                // Scroll para mostrar o item, mantendo algum espaço no topo
                const scrollOffset = itemTop - 100; // 100px de espaço no topo
                window.scrollBy({
                    top: scrollOffset,
                    behavior: 'smooth'
                });
            }
        }, 250);
    }
    
    // Função para animar fechamento do FAQ (simplificada como na demo)
    function closeFaq(faqItem, contentElement) {
        if (!faqItem || !contentElement) return;
        // Apenas remover a classe active - o CSS cuida da animação
        faqItem.classList.remove('active');
    }
    
    faqHeaders.forEach(header => {
        header.addEventListener('click', function() {
            toggleFaq(this);
        });
        
        // Suporte para teclado (acessibilidade)
        header.setAttribute('role', 'button');
        header.setAttribute('tabindex', '0');
        header.setAttribute('aria-expanded', 'false');
        header.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                toggleFaq(this);
            }
        });
    });
    
    // Função melhorada de toggle com animações suaves
    function toggleFaq(header) {
        const faqItem = header.parentElement;
        if (!faqItem) return;
        
        const contentElement = faqItem.querySelector('.faq-content');
        if (!contentElement) return;
        
        const isActive = faqItem.classList.contains('active');
        const allFaqItems = document.querySelectorAll('.faq-item');
        
        // Fechar todos os outros itens com animação
        allFaqItems.forEach(item => {
            if (item !== faqItem && item.classList.contains('active')) {
                const otherContent = item.querySelector('.faq-content');
                closeFaq(item, otherContent);
                const otherHeader = item.querySelector('.faq-header');
                if (otherHeader) {
                    otherHeader.setAttribute('aria-expanded', 'false');
                }
            }
        });
        
        // Toggle do item clicado
        if (isActive) {
            closeFaq(faqItem, contentElement);
            header.setAttribute('aria-expanded', 'false');
        } else {
            openFaq(faqItem, contentElement);
            header.setAttribute('aria-expanded', 'true');
        }
    }
    
    // Nota: Não precisamos ajustar altura no resize - o CSS cuida disso
    
    // ============================================
    // 5. FUNCIONALIDADE DE CONTACTAR SUPORTE
    // ============================================
    const btnContactSupport = document.querySelector('.btn-contact-support');
    
    if (btnContactSupport && btnContactSupport.tagName === 'BUTTON') {
        btnContactSupport.addEventListener('click', function() {
            // Adicionar lógica para abrir um modal, redirecionar, etc.
            // Por enquanto, vamos mostrar um alerta (pode ser substituído por modal)
            
            // Opção 1: Abrir email
            const email = 'suporte@minipassageiros.pt';
            const subject = encodeURIComponent('Pedido de Suporte - Mini Passageiros');
            const body = encodeURIComponent('Olá,\n\nPreciso de ajuda com:\n\n');
            window.location.href = `mailto:${email}?subject=${subject}&body=${body}`;
            
            // Opção 2: Se preferir um modal ou outra ação, descomente e ajuste:
            /*
            // Exemplo de modal (requer Bootstrap ou outra biblioteca)
            const modal = new bootstrap.Modal(document.getElementById('contactModal'));
            modal.show();
            */
        });
    }
    
    // ============================================
    // 6. INICIALIZAÇÃO
    // ============================================
    // Garantir que aria-expanded está correto para itens ativos
    const activeFaqs = document.querySelectorAll('.faq-item.active');
    activeFaqs.forEach(faqItem => {
        const header = faqItem.querySelector('.faq-header');
        if (header) {
            header.setAttribute('aria-expanded', 'true');
        }
    });
    
    // Inicializar aria-expanded para FAQs fechados
    const closedFaqs = document.querySelectorAll('.faq-item:not(.active)');
    closedFaqs.forEach(faqItem => {
        const header = faqItem.querySelector('.faq-header');
        if (header && !header.getAttribute('aria-expanded')) {
            header.setAttribute('aria-expanded', 'false');
        }
    });
    
    // Aplicar filtros iniciais
    applyFilters();
});

