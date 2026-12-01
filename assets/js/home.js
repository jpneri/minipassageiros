// Página Home - Mini Passageiros

document.addEventListener('DOMContentLoaded', function() {
    const HOME_SKEL_MIN_MS = 320;
    const HOME_SKEL_FADE_MS = 480;

    const skelStart = typeof performance !== 'undefined' && performance.now ? performance.now() : 0;

    function esconderSkeletonOverlayComTransicao(skelId, exitingClass) {
        const skel = document.getElementById(skelId);
        if (!skel || skel.hidden) {
            return;
        }

        const reduced = typeof window.matchMedia === 'function'
            && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        function finalizar() {
            skel.hidden = true;
            skel.setAttribute('aria-hidden', 'true');
            skel.removeAttribute('aria-busy');
            skel.classList.remove(exitingClass);
        }

        if (reduced) {
            finalizar();
            return;
        }

        let done = false;
        function once() {
            if (done) return;
            done = true;
            finalizar();
        }

        requestAnimationFrame(function() {
            skel.classList.add(exitingClass);
        });

        skel.addEventListener('transitionend', function onEnd(ev) {
            if (ev.target !== skel || ev.propertyName !== 'opacity') {
                return;
            }
            skel.removeEventListener('transitionend', onEnd);
            once();
        });

        setTimeout(once, HOME_SKEL_FADE_MS);
    }

    const wait = Math.max(
        0,
        HOME_SKEL_MIN_MS - (typeof performance !== 'undefined' && performance.now ? performance.now() - skelStart : 0)
    );
    setTimeout(function() {
        esconderSkeletonOverlayComTransicao('home-page-skeleton', 'home-page-skel--exiting');
    }, wait);
    setTimeout(function() {
        esconderSkeletonOverlayComTransicao('professores-page-skeleton', 'professores-page-skel--exiting');
    }, wait);
    setTimeout(function() {
        esconderSkeletonOverlayComTransicao('atividades-dash-page-skeleton', 'atividades-dash-page-skel--exiting');
    }, wait);
    setTimeout(function() {
        esconderSkeletonOverlayComTransicao('respostas-dash-page-skeleton', 'respostas-dash-page-skel--exiting');
    }, wait);

    // Navegação do sidebar
    const navLinks = document.querySelectorAll('.nav-link');

    if (navLinks.length) {
        // Define o item ativo com base na página atual
        const currentPage = window.location.pathname.split('/').pop() || 'home';

        navLinks.forEach(link => {
            const href = (link.getAttribute('href') || '').split('/').pop();
            const navItem = link.closest('.nav-item');

            if (!navItem) return;

            if (href && href === currentPage) {
                navItem.classList.add('active');
            } else if (href !== '#') {
                // Garante que outros itens com href real não fiquem ativos
                navItem.classList.remove('active');
            }
        });

        // Clique: só impede o comportamento padrão para links "#"
        navLinks.forEach(link => {
            link.addEventListener('click', function(e) {
                // Handler só faz sentido para <a>; ignora <button> e outros
                // (evita marcar como .active o botão "Terminar sessão" da sidebar).
                if (this.tagName !== 'A') return;
                const href = this.getAttribute('href');

                if (!href || href === '#') {
                    e.preventDefault();

                    navLinks.forEach(l => {
                        const item = l.closest('.nav-item');
                        if (item) item.classList.remove('active');
                    });

                    const item = this.closest('.nav-item');
                    if (item) item.classList.add('active');
                }
            });
        });
    }

    // Remover filtros (legado: só páginas sem painel dedicado)
    const filterRemoveButtons = document.querySelectorAll('.filter-remove');
    
    filterRemoveButtons.forEach(button => {
        button.addEventListener('click', function() {
            const filterTag = this.closest('.filter-tag');
            filterTag.remove();
        });
    });

    const painelFiltrosDash = document.getElementById('painel-filtros-respostas')
        || document.getElementById('painel-filtros-atividades')
        || document.getElementById('painel-filtros-meus-alunos')
        || document.getElementById('painel-filtros-meus-grupos');

    // Limpar / Aplicar / Refinar genéricos — não interferir com páginas que têm lógica própria
    if (!painelFiltrosDash) {
        const btnClear = document.querySelector('.btn-clear');
        
        if (btnClear) {
            btnClear.addEventListener('click', function() {
                const filtersActive = document.querySelector('.filters-active');
                if (filtersActive) {
                    filtersActive.innerHTML = '';
                }
            });
        }

        const btnApply = document.querySelector('.btn-apply');
        
        if (btnApply) {
            btnApply.addEventListener('click', function() {
                console.log('Aplicar filtros');
            });
        }

        const refineItems = document.querySelectorAll('.refine-item');
        
        refineItems.forEach(item => {
            item.addEventListener('click', function() {
                console.log('Refinar:', this.textContent.trim());
            });
        });
    }

    // Tabs navigation
    const tabButtons = document.querySelectorAll('.tab-button');
    
    tabButtons.forEach(button => {
        button.addEventListener('click', function() {
            // Remove active de todos
            tabButtons.forEach(btn => btn.classList.remove('active'));
            
            // Adiciona active ao clicado
            this.classList.add('active');
            
            // Adicionar lógica para filtrar conteúdo
            console.log('Tab ativo:', this.textContent.trim());
        });
    });

    // Back button
    const backButton = document.querySelector('.back-button');
    
    if (backButton) {
        backButton.addEventListener('click', function() {
            // Adicionar lógica para voltar
            console.log('Voltar');
            // window.history.back(); // ou navegação personalizada
        });
    }

    // Carrossel de Disciplinas com Navegação Restrita e card central fixo
    const carousel = document.querySelector('[data-carousel="disciplinas"]');
    const prevBtn = document.querySelector('.carousel-btn-prev');
    const nextBtn = document.querySelector('.carousel-btn-next');
    const carouselContainer = document.querySelector('.carousel-container');

    if (carousel) {
        const slotElements = {
            prev: carousel.querySelector('[data-slot="prev"]'),
            active: carousel.querySelector('[data-slot="active"]'),
            next: carousel.querySelector('[data-slot="next"]')
        };

        // Dados das disciplinas carregados do JSON via PHP
        // Será definido no template via script inline
        const DISCIPLINES = window.DISCIPLINES_DATA || [
            {
                logicalIndex: 0,
                id: 'portugues',
                title: 'português',
                subtitle: 'Palavras que nos levam',
                color: '#07489E'
            },
            {
                logicalIndex: 1,
                id: 'matematica',
                title: 'matemática',
                subtitle: 'Amigos do transporte!',
                color: '#007D08'
            },
            {
                logicalIndex: 2,
                id: 'historia-geografia',
                title: 'história e geografia',
                subtitle: 'Uma viagem no tempo!',
                color: '#E69C12'
            },
            {
                logicalIndex: 3,
                id: 'ingles',
                title: 'inglês',
                subtitle: 'Aprende enquanto viajas',
                color: '#05888F'
            },
            {
                logicalIndex: 4,
                id: 'educacao-fisica',
                title: 'educação física',
                subtitle: 'Caminhos do mundo!',
                color: '#AC21A0'
            },
            {
                logicalIndex: 5,
                id: 'ciencias-naturais',
                title: 'ciências naturais',
                subtitle: 'A natureza se move com a',
                color: '#749200'
            },
            {
                logicalIndex: 6,
                id: 'educacao-visual',
                title: 'educação visual',
                subtitle: 'Vê o mundo com outros olhos',
                color: '#6B21A8'
            },
            {
                logicalIndex: 7,
                id: 'educacao-tecnologica',
                title: 'educação tecnológica',
                subtitle: 'Inovação em movimento',
                color: '#C04E01'
            },
            {
                logicalIndex: 8,
                id: 'educacao-musical',
                title: 'educação musical',
                subtitle: 'Música e viagem',
                color: '#CD0808'
            }
        ];

        const SIDE_ANIMATION_CLASS = 'side-animate';
        const SIDE_ANIMATION_DURATION = 350;
        const FADE_DURATION = 220;

        let currentIndex = 2; // História e Geografia como padrão
        let isTransitioning = false;

        // Configuração de ícones voláteis
        const ICON_CONFIG = {
            'portugues': {
                pizza: {
                    position: { top: '-20px', right: '30px', left: 'auto', bottom: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#0E4BA6',
                        '#E69C12': '#0C3C84'
                    }
                },
                calculator: {
                    position: { bottom: '-10px', right: '50px', left: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#0E4BA6',
                        '#FFF7D7': '#DDE9FF',
                        '#FFE5A3': '#AAC4F9'
                    }
                },
                path: {
                    position: { top: '70%', left: '-30px', right: 'auto', bottom: 'auto', transform: 'translateY(-50%)' },
                    colors: {
                        '#FDBB3F': '#4A90FF',
                        '#E69C12': '#208D27'
                    }
                }
            },
            'matematica': {
                pizza: {
                    position: { top: '90px', right: '-17px', left: 'auto', bottom: 'auto', transform: 'translateY(-50%)' },
                    colors: {
                        '#FDBB3F': '#1BB825',
                        '#E69C12': '#208D27'
                    }
                },
                calculator: {
                    position: { bottom: '-8px', left: '5px', right: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#007D08',
                        '#FFF7D7': '#E6E6E6',
                        '#FFE5A3': '#CCCCCC'
                    }
                },
                path: {
                    position: { top: '-20px', right: '70px', left: 'auto', bottom: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#1BB825',
                        '#E69C12': '#208D27'
                    }
                }
            },
            'historia-geografia': {
                pizza: {
                    position: { bottom: '40px', left: '-20px', right: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#FDBB3F',
                        '#E69C12': '#E69C12'
                    }
                },
                calculator: {
                    position: { bottom: '-10px', right: '50px', left: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#FDBB3F',
                        '#FFF7D7': '#FFF7D7',
                        '#FFE5A3': '#FFE5A3'
                    }
                },
                path: {
                    position: { top: '15px', right: '-15px', left: 'auto', bottom: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#FDBB3F',
                        '#E69C12': '#E69C12'
                    }
                }
            },
            'ingles': {
                pizza: {
                    position: { top: '-20px', right: '25px', left: 'auto', bottom: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#05888F',
                        '#E69C12': '#047A82'
                    }
                },
                calculator: {
                    position: { bottom: '-8px', left: '30px', right: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#05888F',
                        '#FFF7D7': '#E0F7FA',
                        '#FFE5A3': '#B2EBF2'
                    }
                },
                path: {
                    position: { top: '60%', right: '-25px', left: 'auto', bottom: 'auto', transform: 'translateY(-50%)' },
                    colors: {
                        '#FDBB3F': '#05888F',
                        '#E69C12': '#047A82'
                    }
                }
            },
            'educacao-fisica': {
                pizza: {
                    position: { bottom: '-20px', right: '20px', left: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#AC21A0',
                        '#E69C12': '#8B1A7A'
                    }
                },
                calculator: {
                    position: { top: '-30px', left: '40px', right: 'auto', bottom: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#AC21A0',
                        '#FFF7D7': '#FCE7F3',
                        '#FFE5A3': '#F9A8D4'
                    }
                },
                path: {
                    position: { top: '70px', left: '-25px', right: 'auto', bottom: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#AC21A0',
                        '#E69C12': '#8B1A7A'
                    }
                }
            },
            'ciencias-naturais': {
                pizza: {
                    position: { top: '80px', left: '-25px', right: 'auto', bottom: 'auto', transform: 'translateY(-50%)' },
                    colors: {
                        '#FDBB3F': '#749200',
                        '#E69C12': '#5C7300'
                    }
                },
                calculator: {
                    position: { bottom: '-10px', right: '35px', left: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#749200',
                        '#FFF7D7': '#F0F9E8',
                        '#FFE5A3': '#D4ED9F'
                    }
                },
                path: {
                    position: { top: '-18px', right: '60px', left: 'auto', bottom: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#749200',
                        '#E69C12': '#5C7300'
                    }
                }
            },
            'educacao-visual': {
                pizza: {
                    position: { bottom: '45px', right: '-18px', left: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#6B21A8',
                        '#E69C12': '#581C87'
                    }
                },
                calculator: {
                    position: { top: '-30px', left: '210px', right: 'auto', bottom: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#6B21A8',
                        '#FFF7D7': '#F3E8FF',
                        '#FFE5A3': '#E9D5FF'
                    }
                },
                path: {
                    position: { top: '50%', left: '-28px', right: 'auto', bottom: 'auto', transform: 'translateY(-50%)' },
                    colors: {
                        '#FDBB3F': '#6B21A8',
                        '#E69C12': '#581C87'
                    }
                }
            },
            'educacao-tecnologica': {
                pizza: {
                    position: { top: '-30px', left: '40px', right: 'auto', bottom: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#C04E01',
                        '#E69C12': '#9A3E01'
                    }
                },
                calculator: {
                    position: { bottom: '-12px', left: '15px', right: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#C04E01',
                        '#FFF7D7': '#FFF4ED',
                        '#FFE5A3': '#FFE1CC'
                    }
                },
                path: {
                    position: { top: '70px', right: '-20px', left: 'auto', bottom: 'auto', transform: 'translateY(-50%)' },
                    colors: {
                        '#FDBB3F': '#C04E01',
                        '#E69C12': '#9A3E01'
                    }
                }
            },
            'educacao-musical': {
                pizza: {
                    position: { bottom: '40px', left: '-20px', right: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#CD0808',
                        '#E69C12': '#A50606'
                    }
                },
                calculator: {
                    position: { bottom: '-10px', right: '50px', left: 'auto', top: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#CD0808',
                        '#FFF7D7': '#FEE2E2',
                        '#FFE5A3': '#FECACA'
                    }
                },
                path: {
                    position: { top: '15px', right: '-15px', left: 'auto', bottom: 'auto', transform: 'none' },
                    colors: {
                        '#FDBB3F': '#CD0808',
                        '#E69C12': '#A50606'
                    }
                }
            }
        };

        const DEFAULT_ICON_CONFIG = {
            pizza: {
                position: { bottom: '40px', left: '-20px', right: 'auto', top: 'auto', transform: 'none' }
            },
            calculator: {
                position: { bottom: '-10px', right: '50px', left: 'auto', top: 'auto', transform: 'none' }
            },
            path: {
                position: { top: '15px', right: '-15px', left: 'auto', bottom: 'auto', transform: 'none' }
            }
        };

        // Layout dedicado para os 3 últimos registros de disciplinas
        const LAST_THREE_ICON_CONFIGS = [
            {
                pizza: {
                    // Topo-esquerda, encostando na borda
                    position: { top: '-24px', left: '-16px', right: 'auto', bottom: 'auto', transform: 'none' }
                },
                calculator: {
                    // Base-direita, encostando na borda
                    position: { bottom: '-18px', right: '-10px', left: 'auto', top: 'auto', transform: 'none' }
                },
                path: {
                    // Meio-esquerda, colado na lateral
                    position: { top: '50%', left: '-30px', right: 'auto', bottom: 'auto', transform: 'translateY(-50%)' }
                }
            },
            {
                pizza: {
                    // Topo-direita, encostando na borda
                    position: { top: '-24px', right: '-16px', left: 'auto', bottom: 'auto', transform: 'none' }
                },
                calculator: {
                    // Base-esquerda, encostando na borda
                    position: { bottom: '-18px', left: '-10px', right: 'auto', top: 'auto', transform: 'none' }
                },
                path: {
                    // Meio-direita, colado na lateral
                    position: { top: '50%', right: '-30px', left: 'auto', bottom: 'auto', transform: 'translateY(-50%)' }
                }
            },
            {
                pizza: {
                    // Quase centro da borda superior
                    position: { top: '-24px', left: '50%', right: 'auto', bottom: 'auto', transform: 'translateX(-50%)' }
                },
                calculator: {
                    // Centro da borda inferior
                    position: { bottom: '-18px', left: '50%', right: 'auto', top: 'auto', transform: 'translateX(-50%)' }
                },
                path: {
                    // Meio-direita para diferenciar dos dois anteriores
                    position: { top: '50%', right: '-30px', left: 'auto', bottom: 'auto', transform: 'translateY(-50%)' }
                }
            }
        ];

        const getLastThreeDisciplinesConfig = (disciplineId) => {
            const lastThreeIds = DISCIPLINES.slice(-3).map((item) => item.id);
            const index = lastThreeIds.indexOf(disciplineId);
            if (index === -1) return null;
            return LAST_THREE_ICON_CONFIGS[index];
        };

        // Referências aos ícones voláteis
        const volatileIcons = {
            pizza: document.querySelector('.volatile-icon-pizza'),
            calculator: document.querySelector('.volatile-icon-calculator'),
            path: document.querySelector('.volatile-icon-path')
        };
        
        const volatileIconsContainer = carousel.querySelector('.volatile-icons-container');

        // Função para atualizar posição do container de ícones
        const updateIconsContainerPosition = () => {
            if (!volatileIconsContainer || !slotElements.active) return;
            
            const activeCard = slotElements.active;
            const cardRect = activeCard.getBoundingClientRect();
            const carouselRect = carousel.getBoundingClientRect();
            
            // Calcular posição relativa ao carrossel (que é o pai do container)
            const top = cardRect.top - carouselRect.top + (cardRect.height / 2);
            const left = cardRect.left - carouselRect.left + (cardRect.width / 2);
            
            volatileIconsContainer.style.top = `${top}px`;
            volatileIconsContainer.style.left = `${left}px`;
            volatileIconsContainer.style.transform = 'translate(-50%, -50%)';
            volatileIconsContainer.style.width = `${cardRect.width}px`;
            volatileIconsContainer.style.height = `${cardRect.height}px`;
        };

        const getDiscipline = (offset) => {
            const total = DISCIPLINES.length;
            const normalizedIndex = (currentIndex + offset + total) % total;
            return DISCIPLINES[normalizedIndex];
        };

        const updateCardContent = (slotName, discipline, options = {}) => {
            let slot;
            
            // Se um elemento específico foi passado, usar ele
            if (options.cardElement) {
                slot = options.cardElement;
            } else if (slotName) {
                // Caso contrário, usar o slot
                slot = slotElements[slotName];
            }
            
            if (!slot || !discipline) return;

            const { activate = false } = options;

            slot.setAttribute('data-disciplina', discipline.id);
            slot.setAttribute('data-index', discipline.logicalIndex);
            
            const titleElement = slot.querySelector('.card-title');
            const subtitleElement = slot.querySelector('.card-subtitle');
            
            if (titleElement) titleElement.textContent = discipline.title;
            if (subtitleElement) subtitleElement.textContent = discipline.subtitle;

            const disciplinaCor = resolveDisciplineColor(discipline);
            const disciplinaCorBackground = resolveDisciplineBackgroundColor(discipline);
            slot.style.setProperty('--disciplina-cor', disciplinaCor);
            slot.style.setProperty('--disciplina-cor-light', disciplinaCorBackground);
            slot.style.setProperty('--disciplina-cor-background', disciplinaCorBackground);
            slot.classList.toggle('active', activate);
            slot.setAttribute('tabindex', activate ? '0' : '-1');
            slot.setAttribute('aria-label', discipline.title);
        };

        const renderSides = () => {
            updateCardContent('prev', getDiscipline(-1));
            updateCardContent('next', getDiscipline(1));
            renderStaticCards(); // Atualizar cards estáticos também
        };

        const renderActive = () => {
            updateCardContent('active', getDiscipline(0), { activate: true });
            updateVolatileIcons(getDiscipline(0).id, false);
            renderStaticCards(); // Atualizar cards estáticos também
        };

        // Função para atualizar todos os cards estáticos
        const renderStaticCards = () => {
            const staticCards = carousel.querySelectorAll('.disciplina-card-static');
            if (!staticCards.length) return;
            
            // Encontrar a posição relativa de cada card no carrossel
            const allCards = Array.from(carousel.querySelectorAll('.disciplina-card'));
            const activeIndex = allCards.indexOf(slotElements.active);
            
            staticCards.forEach((card) => {
                const currentCardIndex = allCards.indexOf(card);
                
                // Calcular offset relativo ao card ativo
                // Se o card está antes do ativo: offset negativo
                // Se o card está depois do ativo: offset positivo
                const offset = currentCardIndex - activeIndex;
                
                const discipline = getDiscipline(offset);
                if (discipline) {
                    updateCardContent(null, discipline, { activate: false, cardElement: card });
                }
            });
        };

        // Função para recriar SVG do símbolo original
        const recreateIconSVG = (iconElement) => {
            if (!iconElement) return false;
            
            // Obter o símbolo original do atributo data-symbol ou do use
            let symbolId = iconElement.getAttribute('data-symbol');
            const useElement = iconElement.querySelector('use');
            
            if (!symbolId && useElement) {
                symbolId = useElement.getAttribute('href');
            }
            
            if (!symbolId) return false;
            
            const symbolElement = document.querySelector(symbolId);
            if (!symbolElement) return false;
            
            // Limpar todo o conteúdo atual
            while (iconElement.firstChild) {
                iconElement.removeChild(iconElement.firstChild);
            }
            
            // Clonar o conteúdo do símbolo original (sempre do original, nunca modificado)
            const clonedContent = symbolElement.cloneNode(true);
            clonedContent.removeAttribute('id');
            
            // Adicionar os elementos clonados ao SVG
            while (clonedContent.firstChild) {
                iconElement.appendChild(clonedContent.firstChild);
            }
            
            // Armazenar o símbolo ID para uso futuro
            iconElement.setAttribute('data-symbol', symbolId);
            
            return true;
        };

        // Função para inicializar SVG (clonar conteúdo do símbolo)
        const initializeIconSVG = (iconElement) => {
            if (!iconElement) return false;
            
            // Verificar se já foi inicializado (não tem mais use)
            if (!iconElement.querySelector('use')) {
                return true; // Já inicializado
            }
            
            return recreateIconSVG(iconElement);
        };

        // Mapeamento de todas as cores possíveis para cada disciplina
        const ALL_COLOR_MAPS = {
            'portugues': {
                // Cores originais (história) -> cores de português
                '#FDBB3F': '#0E4BA6',
                '#E69C12': '#0C3C84',
                '#FFF7D7': '#DDE9FF',
                '#FFE5A3': '#AAC4F9',
                // Cores de matemática -> cores de português
                '#1BB825': '#0E4BA6',
                '#208D27': '#0C3C84',
                '#007D08': '#0E4BA6',
                '#E6E6E6': '#DDE9FF',
                '#CCCCCC': '#AAC4F9',
                // Cores de português (manter)
                '#0E4BA6': '#0E4BA6',
                '#0C3C84': '#0C3C84',
                '#DDE9FF': '#DDE9FF',
                '#AAC4F9': '#AAC4F9',
                '#4A90FF': '#4A90FF'
            },
            'matematica': {
                // Cores originais (história) -> cores de matemática
                '#FDBB3F': '#1BB825',
                '#E69C12': '#208D27',
                '#FFF7D7': '#E6E6E6',
                '#FFE5A3': '#CCCCCC',
                // Cores de português -> cores de matemática
                '#0E4BA6': '#1BB825',
                '#0C3C84': '#208D27',
                '#DDE9FF': '#E6E6E6',
                '#AAC4F9': '#CCCCCC',
                '#4A90FF': '#1BB825',
                // Cores de matemática (manter)
                '#1BB825': '#1BB825',
                '#208D27': '#208D27',
                '#007D08': '#007D08',
                '#E6E6E6': '#E6E6E6',
                '#CCCCCC': '#CCCCCC'
            },
            'historia-geografia': {
                // Cores de português -> cores de história
                '#0E4BA6': '#FDBB3F',
                '#0C3C84': '#E69C12',
                '#DDE9FF': '#FFF7D7',
                '#AAC4F9': '#FFE5A3',
                '#4A90FF': '#FDBB3F',
                // Cores de matemática -> cores de história
                '#1BB825': '#FDBB3F',
                '#208D27': '#E69C12',
                '#007D08': '#FDBB3F',
                '#E6E6E6': '#FFF7D7',
                '#CCCCCC': '#FFE5A3',
                // Cores de história (manter)
                '#FDBB3F': '#FDBB3F',
                '#E69C12': '#E69C12',
                '#FFF7D7': '#FFF7D7',
                '#FFE5A3': '#FFE5A3'
            },
            'ingles': {
                // Cores de todas as outras disciplinas -> cores de inglês
                '#FDBB3F': '#05888F',
                '#E69C12': '#047A82',
                '#FFF7D7': '#E0F7FA',
                '#FFE5A3': '#B2EBF2',
                '#0E4BA6': '#05888F',
                '#0C3C84': '#047A82',
                '#DDE9FF': '#E0F7FA',
                '#AAC4F9': '#B2EBF2',
                '#4A90FF': '#05888F',
                '#1BB825': '#05888F',
                '#208D27': '#047A82',
                '#007D08': '#05888F',
                '#E6E6E6': '#E0F7FA',
                '#CCCCCC': '#B2EBF2',
                // Cores de inglês (manter)
                '#05888F': '#05888F',
                '#047A82': '#047A82',
                '#E0F7FA': '#E0F7FA',
                '#B2EBF2': '#B2EBF2'
            },
            'educacao-fisica': {
                // Cores de todas as outras disciplinas -> cores de educação física
                '#FDBB3F': '#AC21A0',
                '#E69C12': '#8B1A7A',
                '#FFF7D7': '#FCE7F3',
                '#FFE5A3': '#F9A8D4',
                '#0E4BA6': '#AC21A0',
                '#0C3C84': '#8B1A7A',
                '#DDE9FF': '#FCE7F3',
                '#AAC4F9': '#F9A8D4',
                '#4A90FF': '#AC21A0',
                '#1BB825': '#AC21A0',
                '#208D27': '#8B1A7A',
                '#007D08': '#AC21A0',
                '#E6E6E6': '#FCE7F3',
                '#CCCCCC': '#F9A8D4',
                '#05888F': '#AC21A0',
                '#047A82': '#8B1A7A',
                '#E0F7FA': '#FCE7F3',
                '#B2EBF2': '#F9A8D4',
                // Cores de educação física (manter)
                '#AC21A0': '#AC21A0',
                '#8B1A7A': '#8B1A7A',
                '#FCE7F3': '#FCE7F3',
                '#F9A8D4': '#F9A8D4'
            },
            'ciencias-naturais': {
                // Cores de todas as outras disciplinas -> cores de ciências naturais
                '#FDBB3F': '#749200',
                '#E69C12': '#5C7300',
                '#FFF7D7': '#F0F9E8',
                '#FFE5A3': '#D4ED9F',
                '#0E4BA6': '#749200',
                '#0C3C84': '#5C7300',
                '#DDE9FF': '#F0F9E8',
                '#AAC4F9': '#D4ED9F',
                '#4A90FF': '#749200',
                '#1BB825': '#749200',
                '#208D27': '#5C7300',
                '#007D08': '#749200',
                '#E6E6E6': '#F0F9E8',
                '#CCCCCC': '#D4ED9F',
                '#05888F': '#749200',
                '#047A82': '#5C7300',
                '#E0F7FA': '#F0F9E8',
                '#B2EBF2': '#D4ED9F',
                '#AC21A0': '#749200',
                '#8B1A7A': '#5C7300',
                '#FCE7F3': '#F0F9E8',
                '#F9A8D4': '#D4ED9F',
                // Cores de ciências naturais (manter)
                '#749200': '#749200',
                '#5C7300': '#5C7300',
                '#F0F9E8': '#F0F9E8',
                '#D4ED9F': '#D4ED9F'
            },
            'educacao-visual': {
                // Cores de todas as outras disciplinas -> cores de educação visual
                '#FDBB3F': '#6B21A8',
                '#E69C12': '#581C87',
                '#FFF7D7': '#F3E8FF',
                '#FFE5A3': '#E9D5FF',
                '#0E4BA6': '#6B21A8',
                '#0C3C84': '#581C87',
                '#DDE9FF': '#F3E8FF',
                '#AAC4F9': '#E9D5FF',
                '#4A90FF': '#6B21A8',
                '#1BB825': '#6B21A8',
                '#208D27': '#581C87',
                '#007D08': '#6B21A8',
                '#E6E6E6': '#F3E8FF',
                '#CCCCCC': '#E9D5FF',
                '#05888F': '#6B21A8',
                '#047A82': '#581C87',
                '#E0F7FA': '#F3E8FF',
                '#B2EBF2': '#E9D5FF',
                '#AC21A0': '#6B21A8',
                '#8B1A7A': '#581C87',
                '#FCE7F3': '#F3E8FF',
                '#F9A8D4': '#E9D5FF',
                '#749200': '#6B21A8',
                '#5C7300': '#581C87',
                '#F0F9E8': '#F3E8FF',
                '#D4ED9F': '#E9D5FF',
                // Cores de educação visual (manter)
                '#6B21A8': '#6B21A8',
                '#581C87': '#581C87',
                '#F3E8FF': '#F3E8FF',
                '#E9D5FF': '#E9D5FF'
            },
            'educacao-tecnologica': {
                // Cores de todas as outras disciplinas -> cores de educação tecnológica
                '#FDBB3F': '#C04E01',
                '#E69C12': '#9A3E01',
                '#FFF7D7': '#FFF4ED',
                '#FFE5A3': '#FFE1CC',
                '#0E4BA6': '#C04E01',
                '#0C3C84': '#9A3E01',
                '#DDE9FF': '#FFF4ED',
                '#AAC4F9': '#FFE1CC',
                '#4A90FF': '#C04E01',
                '#1BB825': '#C04E01',
                '#208D27': '#9A3E01',
                '#007D08': '#C04E01',
                '#E6E6E6': '#FFF4ED',
                '#CCCCCC': '#FFE1CC',
                '#05888F': '#C04E01',
                '#047A82': '#9A3E01',
                '#E0F7FA': '#FFF4ED',
                '#B2EBF2': '#FFE1CC',
                '#AC21A0': '#C04E01',
                '#8B1A7A': '#9A3E01',
                '#FCE7F3': '#FFF4ED',
                '#F9A8D4': '#FFE1CC',
                '#749200': '#C04E01',
                '#5C7300': '#9A3E01',
                '#F0F9E8': '#FFF4ED',
                '#D4ED9F': '#FFE1CC',
                '#6B21A8': '#C04E01',
                '#581C87': '#9A3E01',
                '#F3E8FF': '#FFF4ED',
                '#E9D5FF': '#FFE1CC',
                // Cores de educação tecnológica (manter)
                '#C04E01': '#C04E01',
                '#9A3E01': '#9A3E01',
                '#FFF4ED': '#FFF4ED',
                '#FFE1CC': '#FFE1CC'
            },
            'educacao-musical': {
                // Cores de todas as outras disciplinas -> cores de educação musical
                '#FDBB3F': '#CD0808',
                '#E69C12': '#A50606',
                '#FFF7D7': '#FEE2E2',
                '#FFE5A3': '#FECACA',
                '#0E4BA6': '#CD0808',
                '#0C3C84': '#A50606',
                '#DDE9FF': '#FEE2E2',
                '#AAC4F9': '#FECACA',
                '#4A90FF': '#CD0808',
                '#1BB825': '#CD0808',
                '#208D27': '#A50606',
                '#007D08': '#CD0808',
                '#E6E6E6': '#FEE2E2',
                '#CCCCCC': '#FECACA',
                '#05888F': '#CD0808',
                '#047A82': '#A50606',
                '#E0F7FA': '#FEE2E2',
                '#B2EBF2': '#FECACA',
                '#AC21A0': '#CD0808',
                '#8B1A7A': '#A50606',
                '#FCE7F3': '#FEE2E2',
                '#F9A8D4': '#FECACA',
                '#749200': '#CD0808',
                '#5C7300': '#A50606',
                '#F0F9E8': '#FEE2E2',
                '#D4ED9F': '#FECACA',
                '#6B21A8': '#CD0808',
                '#581C87': '#A50606',
                '#F3E8FF': '#FEE2E2',
                '#E9D5FF': '#FECACA',
                '#C04E01': '#CD0808',
                '#9A3E01': '#A50606',
                '#FFF4ED': '#FEE2E2',
                '#FFE1CC': '#FECACA',
                // Cores de educação musical (manter)
                '#CD0808': '#CD0808',
                '#A50606': '#A50606',
                '#FEE2E2': '#FEE2E2',
                '#FECACA': '#FECACA'
            }
        };

        const hexToRgb = (hexColor) => {
            if (!hexColor || typeof hexColor !== 'string' || !hexColor.startsWith('#')) return null;
            const hex = hexColor.slice(1);
            const normalized = hex.length === 3
                ? hex.split('').map((c) => c + c).join('')
                : hex;
            if (normalized.length !== 6) return null;
            const parsed = Number.parseInt(normalized, 16);
            if (Number.isNaN(parsed)) return null;
            return {
                r: (parsed >> 16) & 255,
                g: (parsed >> 8) & 255,
                b: parsed & 255
            };
        };

        const rgbToHex = ({ r, g, b }) => {
            const toHex = (value) => Math.max(0, Math.min(255, value)).toString(16).padStart(2, '0');
            return `#${toHex(r)}${toHex(g)}${toHex(b)}`.toUpperCase();
        };

        const COLOR_FALLBACK_BY_ID = {
            'portugues': '#07489E',
            'matematica': '#007D08',
            'historia-geografia': '#FDBB3F',
            'ingles': '#05888F',
            'educacao-fisica': '#AC21A0',
            'ciencias-naturais': '#749200',
            'educacao-visual': '#6B21A8',
            'educacao-tecnologica': '#C04E01',
            'educacao-musical': '#CD0808',
            'estudo-do-meio': '#0EA5A4'
        };

        const isValidHexColor = (value) => /^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/.test(value);

        const normalizeHexColor = (value) => {
            if (typeof value !== 'string') return null;
            const trimmed = value.trim();
            if (!isValidHexColor(trimmed)) return null;
            if (trimmed.length === 4) {
                const r = trimmed[1];
                const g = trimmed[2];
                const b = trimmed[3];
                return `#${r}${r}${g}${g}${b}${b}`.toUpperCase();
            }
            return trimmed.toUpperCase();
        };

        const parseRgbColor = (value) => {
            if (typeof value !== 'string') return null;
            const match = value.trim().match(/^rgba?\(\s*(\d{1,3})\s*[, ]\s*(\d{1,3})\s*[, ]\s*(\d{1,3})(?:\s*[,/]\s*[\d.]+)?\s*\)$/i);
            if (!match) return null;
            return rgbToHex({
                r: Number.parseInt(match[1], 10),
                g: Number.parseInt(match[2], 10),
                b: Number.parseInt(match[3], 10)
            });
        };

        const colorFromSlugHash = (slug) => {
            const input = (slug || 'disciplina').toString();
            let hash = 0;
            for (let i = 0; i < input.length; i += 1) {
                hash = ((hash << 5) - hash) + input.charCodeAt(i);
                hash |= 0;
            }

            const hue = Math.abs(hash) % 360;
            const c = 0.55 * 0.72;
            const x = c * (1 - Math.abs(((hue / 60) % 2) - 1));
            const m = 0.72 - c;
            let r1 = 0; let g1 = 0; let b1 = 0;

            if (hue < 60) { r1 = c; g1 = x; b1 = 0; }
            else if (hue < 120) { r1 = x; g1 = c; b1 = 0; }
            else if (hue < 180) { r1 = 0; g1 = c; b1 = x; }
            else if (hue < 240) { r1 = 0; g1 = x; b1 = c; }
            else if (hue < 300) { r1 = x; g1 = 0; b1 = c; }
            else { r1 = c; g1 = 0; b1 = x; }

            return rgbToHex({
                r: Math.round((r1 + m) * 255),
                g: Math.round((g1 + m) * 255),
                b: Math.round((b1 + m) * 255)
            });
        };

        const resolveDisciplineColor = (discipline) => {
            const rawColor = discipline?.color;
            const normalizedHex = normalizeHexColor(rawColor);
            if (normalizedHex) return normalizedHex;

            const parsedRgb = parseRgbColor(rawColor);
            if (parsedRgb) return parsedRgb;

            const idFallback = COLOR_FALLBACK_BY_ID[discipline?.id];
            if (idFallback) return idFallback;

            return colorFromSlugHash(discipline?.id);
        };

        const resolveDisciplineBackgroundColor = (discipline) => {
            const rawBackground = discipline?.backgroundColor;
            const normalizedHex = normalizeHexColor(rawBackground);
            if (normalizedHex) return normalizedHex;

            const parsedRgb = parseRgbColor(rawBackground);
            if (parsedRgb) return parsedRgb;

            const baseColor = resolveDisciplineColor(discipline);
            const baseRgb = hexToRgb(baseColor);
            if (!baseRgb) return adjustBrightness(baseColor, 185);

            const luminance = (0.299 * baseRgb.r) + (0.587 * baseRgb.g) + (0.114 * baseRgb.b);
            return luminance > 170
                ? adjustBrightness(baseColor, -30)
                : adjustBrightness(baseColor, 185);
        };

        const adjustBrightness = (hexColor, amount) => {
            const rgb = hexToRgb(hexColor);
            if (!rgb) return hexColor;
            return rgbToHex({
                r: rgb.r + amount,
                g: rgb.g + amount,
                b: rgb.b + amount
            });
        };

        const applyGenericIconColors = (iconElement, disciplineId) => {
            const discipline = DISCIPLINES.find((item) => item.id === disciplineId);
            const baseColor = resolveDisciplineColor(discipline);
            const darkColor = adjustBrightness(baseColor, -35);
            const lightColor = adjustBrightness(baseColor, 105);

            iconElement.querySelectorAll('path').forEach((path) => {
                const fill = path.getAttribute('fill');
                if (!fill || fill === 'none' || fill === 'black' || fill === '#000' || fill === '#000000') {
                    return;
                }

                const rgb = hexToRgb(fill);
                if (!rgb) {
                    path.setAttribute('fill', baseColor);
                    return;
                }

                const luminance = (0.299 * rgb.r) + (0.587 * rgb.g) + (0.114 * rgb.b);
                if (luminance > 200) {
                    path.setAttribute('fill', lightColor);
                } else if (luminance < 110) {
                    path.setAttribute('fill', darkColor);
                } else {
                    path.setAttribute('fill', baseColor);
                }
            });
        };

        // Função para atualizar cores dos SVGs
        const updateIconColors = (iconElement, disciplineId) => {
            if (!iconElement) return;
            
            // IMPORTANTE: Sempre recriar o SVG do símbolo original antes de aplicar cores
            // Isso garante que sempre começamos com as cores originais
            if (!recreateIconSVG(iconElement)) {
                // Se não conseguiu recriar, tentar inicializar normalmente
                if (!initializeIconSVG(iconElement)) return;
            }
            
            // Obter o tipo de ícone
            const iconType = iconElement.getAttribute('data-icon');
            
            // Obter o mapeamento completo de cores para esta disciplina
            const colorMap = ALL_COLOR_MAPS[disciplineId];
            if (!colorMap) {
                applyGenericIconColors(iconElement, disciplineId);
                return;
            }
            
            // Modificar cores nos paths diretamente
            const paths = iconElement.querySelectorAll('path');
            
            // Tratamento especial para português
            if (disciplineId === 'portugues') {
                if (iconType === 'pizza') {
                    // Gráfico de pizza: aplicar cores específicas baseado no índice absoluto
                    // Path[0] = parte maior (#2BA5F7)
                    // Path[1] = parte menor com listras (#07489E)
                    // Path[3] = outra parte (#07489E)
                    // Path[4] = outra parte menor (#07489E)
                    paths.forEach((path, index) => {
                        const fill = path.getAttribute('fill');
                        // Ignorar paths pretos (bordas/contornos)
                        if (fill === 'black' || fill === '#000000' || fill === '#000' || fill === 'none') {
                            return;
                        }
                        
                        // Aplicar cores específicas baseado no índice absoluto do path
                        if (index === 0) {
                            // Primeira parte maior -> #2BA5F7
                            path.setAttribute('fill', '#2BA5F7');
                        } else if (index === 1) {
                            // Parte menor com listras -> #07489E
                            path.setAttribute('fill', '#07489E');
                        } else if (index === 3) {
                            // Outra parte -> #07489E
                            path.setAttribute('fill', '#07489E');
                        } else if (index === 4) {
                            // Outra parte menor -> #07489E
                            path.setAttribute('fill', '#07489E');
                        } else if (index === 5) {
                            // Outra parte -> #07489E
                            path.setAttribute('fill', '#07489E');
                        } else if (fill && colorMap[fill]) {
                            // Outros paths coloridos usam mapeamento normal
                            path.setAttribute('fill', colorMap[fill]);
                        }
                    });
                } else if (iconType === 'path') {
                    // Ícone A-B: bolinha B são sempre os paths de índice 0 e 1 (primeiros paths coloridos)
                    // Path[0] = bolinha B externa (#2BA5F7)
                    // Path[1] = bolinha B interna (#07489E)
                    paths.forEach((path, index) => {
                        const fill = path.getAttribute('fill');
                        if (fill && fill !== 'black' && fill !== 'none') {
                            // Primeiros 2 paths coloridos são sempre a bolinha B
                            if (index === 0) {
                                // Bolinha B externa -> #2BA5F7
                                path.setAttribute('fill', '#2BA5F7');
                            } else if (index === 1) {
                                // Bolinha B interna -> #07489E
                                path.setAttribute('fill', '#07489E');
                            } else {
                                // Outros paths (bolinha A e outros) usam mapeamento normal
                                if (colorMap[fill]) {
                                    path.setAttribute('fill', colorMap[fill]);
                                }
                            }
                        }
                    });
                } else {
                    // Outros ícones (calculadora) usam mapeamento normal
                    paths.forEach(path => {
                        const fill = path.getAttribute('fill');
                        if (fill && fill !== 'black' && fill !== 'none' && colorMap[fill]) {
                            path.setAttribute('fill', colorMap[fill]);
                        }
                    });
                }
            } else if (disciplineId === 'matematica') {
                // Tratamento especial para matemática
                if (iconType === 'pizza') {
                    // Gráfico de pizza: aplicar cores específicas baseado no índice absoluto
                    // Path[0] = parte maior (#1BB825)
                    // Path[1] = parte menor com listras (#208D27)
                    // Path[3] = outra parte (#007D08)
                    // Path[4] = outra parte menor (#007D08)
                    paths.forEach((path, index) => {
                        const fill = path.getAttribute('fill');
                        // Ignorar paths pretos (bordas/contornos)
                        if (fill === 'black' || fill === '#000000' || fill === '#000' || fill === 'none') {
                            return;
                        }
                        
                        // Aplicar cores específicas baseado no índice absoluto do path
                        if (index === 0) {
                            // Primeira parte maior -> #1BB825
                            path.setAttribute('fill', '#1BB825');
                        } else if (index === 1) {
                            // Parte menor com listras -> #208D27
                            path.setAttribute('fill', '#208D27');
                        } else if (index === 3) {
                            // Outra parte -> #007D08
                            path.setAttribute('fill', '#007D08');
                        } else if (index === 4) {
                            // Outra parte menor -> #007D08
                            path.setAttribute('fill', '#007D08');
                        } else if (index === 5) {
                            // Outra parte -> #007D08
                            path.setAttribute('fill', '#007D08');
                        } else if (fill && colorMap[fill]) {
                            // Outros paths coloridos usam mapeamento normal
                            path.setAttribute('fill', colorMap[fill]);
                        }
                    });
                } else if (iconType === 'calculator') {
                    // Calculadora: aplicar cores específicas baseado no índice absoluto
                    // Path[0] = parte superior (#E6E6E6)
                    // Path[1] = corpo principal (#007D08)
                    // Path[2] = outra parte (#CCCCCC)
                    // Path[3] = outra parte (#007D08)
                    // Path[4] = outra parte (#007D08)
                    // Path[5] = outra parte (#007D08)
                    // Path[6] = outra parte (#007D08)
                    paths.forEach((path, index) => {
                        const fill = path.getAttribute('fill');
                        // Ignorar paths pretos (bordas/contornos)
                        if (fill === 'black' || fill === '#000000' || fill === '#000' || fill === 'none') {
                            return;
                        }
                        
                        // Aplicar cores específicas baseado no índice absoluto do path
                        if (index === 0) {
                            // Parte superior -> #E6E6E6
                            path.setAttribute('fill', '#E6E6E6');
                        } else if (index === 1) {
                            // Corpo principal -> #007D08
                            path.setAttribute('fill', '#007D08');
                        } else if (index === 2) {
                            // Outra parte -> #CCCCCC
                            path.setAttribute('fill', '#CCCCCC');
                        } else if (index === 3) {
                            // Outra parte -> #007D08
                            path.setAttribute('fill', '#007D08');
                        } else if (index === 4) {
                            // Outra parte -> #007D08
                            path.setAttribute('fill', '#007D08');
                        } else if (index === 5) {
                            // Outra parte -> #007D08
                            path.setAttribute('fill', '#007D08');
                        } else if (index === 6) {
                            // Outra parte -> #007D08
                            path.setAttribute('fill', '#007D08');
                        } else if (fill && colorMap[fill]) {
                            // Outros paths coloridos usam mapeamento normal
                            path.setAttribute('fill', colorMap[fill]);
                        }
                    });
                } else {
                    // Outros ícones (A-B) usam mapeamento normal
                    paths.forEach(path => {
                        const fill = path.getAttribute('fill');
                        if (fill && fill !== 'black' && fill !== 'none' && colorMap[fill]) {
                            path.setAttribute('fill', colorMap[fill]);
                        }
                    });
                }
            } else {
                // Para outras disciplinas, usar mapeamento normal
                paths.forEach(path => {
                    const fill = path.getAttribute('fill');
                    if (fill && fill !== 'black' && fill !== 'none' && colorMap[fill]) {
                        path.setAttribute('fill', colorMap[fill]);
                    }
                });
            }
        };

        // Função para atualizar posições dos ícones
        const updateIconPosition = (iconElement, position, forceImmediate = false) => {
            if (!iconElement) return;
            
            if (forceImmediate) {
                // Para inicialização: aplicar imediatamente sem transição
                iconElement.style.transition = 'none';
                Object.keys(position).forEach(prop => {
                    if (position[prop] !== undefined && position[prop] !== null) {
                        iconElement.style[prop] = position[prop];
                    }
                });
                // Forçar reflow
                void iconElement.offsetHeight;
                // Restaurar transição
                iconElement.style.transition = '';
            } else {
                // Para animação: garantir que posição atual está definida antes de animar
                const computedStyle = window.getComputedStyle(iconElement);
                
                // Capturar valores atuais (podem estar em top/bottom ou left/right)
                const currentTop = computedStyle.top !== 'auto' ? computedStyle.top : null;
                const currentBottom = computedStyle.bottom !== 'auto' ? computedStyle.bottom : null;
                const currentLeft = computedStyle.left !== 'auto' ? computedStyle.left : null;
                const currentRight = computedStyle.right !== 'auto' ? computedStyle.right : null;
                const currentTransform = computedStyle.transform !== 'none' ? computedStyle.transform : null;
                
                // Se não há posição definida (tudo é auto), aplicar sem transição primeiro
                if (!currentTop && !currentBottom && !currentLeft && !currentRight && !currentTransform) {
                    updateIconPosition(iconElement, position, true);
                    return;
                }
                
                // Aplicar posição atual explicitamente (sem transição)
                // Limpar propriedades opostas primeiro
                iconElement.style.transition = 'none';
                
                // Aplicar valores atuais
                if (currentTop) iconElement.style.top = currentTop;
                if (currentBottom) iconElement.style.bottom = currentBottom;
                if (currentLeft) iconElement.style.left = currentLeft;
                if (currentRight) iconElement.style.right = currentRight;
                if (currentTransform) iconElement.style.transform = currentTransform;
                
                // Limpar propriedades opostas que não estão sendo usadas
                if (!currentTop && position.top !== undefined) iconElement.style.bottom = 'auto';
                if (!currentBottom && position.bottom !== undefined) iconElement.style.top = 'auto';
                if (!currentLeft && position.left !== undefined) iconElement.style.right = 'auto';
                if (!currentRight && position.right !== undefined) iconElement.style.left = 'auto';
                
                // Forçar reflow
                void iconElement.offsetHeight;
                
                // Restaurar transição
                iconElement.style.transition = '';
                
                // Forçar reflow novamente
                void iconElement.offsetHeight;
                
                // Agora aplicar nova posição (vai animar)
                // Limpar propriedades opostas primeiro
                if (position.top !== undefined) iconElement.style.bottom = 'auto';
                if (position.bottom !== undefined) iconElement.style.top = 'auto';
                if (position.left !== undefined) iconElement.style.right = 'auto';
                if (position.right !== undefined) iconElement.style.left = 'auto';
                
                Object.keys(position).forEach(prop => {
                    if (position[prop] !== undefined && position[prop] !== null) {
                        iconElement.style[prop] = position[prop];
                    }
                });
            }
        };

        // Função principal para atualizar ícones voláteis
        const updateVolatileIcons = (disciplineId, animate = true) => {
            const config =
                getLastThreeDisciplinesConfig(disciplineId)
                || ICON_CONFIG[disciplineId]
                || DEFAULT_ICON_CONFIG;

            // Atualizar atributo do container para CSS
            if (carouselContainer) {
                carouselContainer.setAttribute('data-active-disciplina', disciplineId);
            }

            if (animate) {
                // ANIMAÇÃO: Garantir que ícones partem da posição atual
                
                // Passo 1: Garantir que todos os ícones estão visíveis
                Object.keys(volatileIcons).forEach(iconKey => {
                    const iconElement = volatileIcons[iconKey];
                    if (iconElement) {
                        iconElement.style.opacity = '1';
                        iconElement.style.display = 'block';
                    }
                });
                
                // Passo 2: Atualizar posição do container ANTES de animar
                updateIconsContainerPosition();
                
                // Passo 3: Usar requestAnimationFrame para garantir sincronização
                requestAnimationFrame(() => {
                    // Garantir que container está posicionado
                    updateIconsContainerPosition();
                    
                    // Aguardar um frame para container se estabilizar
                    requestAnimationFrame(() => {
                        // Passo 4: Aplicar posições atuais explicitamente (sem transição)
                        Object.keys(volatileIcons).forEach(iconKey => {
                            const iconElement = volatileIcons[iconKey];
                            if (!iconElement || !config[iconKey]) return;
                            
                            // Capturar e aplicar posição atual
                            const computedStyle = window.getComputedStyle(iconElement);
                            iconElement.style.transition = 'none';
                            iconElement.style.top = computedStyle.top;
                            iconElement.style.left = computedStyle.left;
                            iconElement.style.right = computedStyle.right;
                            iconElement.style.bottom = computedStyle.bottom;
                            iconElement.style.transform = computedStyle.transform;
                            
                            void iconElement.offsetHeight; // Forçar reflow
                        });
                        
                        // Passo 5: Agora animar para novas posições
                        requestAnimationFrame(() => {
                            Object.keys(volatileIcons).forEach(iconKey => {
                                const iconElement = volatileIcons[iconKey];
                                if (!iconElement || !config[iconKey]) return;

                                const iconConfig = config[iconKey];
                                
                                // Restaurar transição
                                iconElement.style.transition = '';
                                
                                // Aplicar nova posição (vai animar)
                                updateIconPosition(iconElement, iconConfig.position);
                                
                                // Fade de cor durante movimento
                                setTimeout(() => {
                                    iconElement.style.opacity = '0.4';
                                    
                                    setTimeout(() => {
                                        updateIconColors(iconElement, disciplineId);
                                        iconElement.style.opacity = '1';
                                    }, 150);
                                }, 100);
                            });
                        });
                    });
                });
            } else {
                // SEM ANIMAÇÃO (inicialização)
                updateIconsContainerPosition();
                
                if (carouselContainer) {
                    carouselContainer.setAttribute('data-active-disciplina', disciplineId);
                }
                
                Object.keys(volatileIcons).forEach(iconKey => {
                    const iconElement = volatileIcons[iconKey];
                    if (!iconElement || !config[iconKey]) return;

                    const iconConfig = config[iconKey];
                    
                    // Aplicar posição sem animação
                    updateIconPosition(iconElement, iconConfig.position, true);
                    
                    // Atualizar cores
                    updateIconColors(iconElement, disciplineId);
                    iconElement.style.opacity = '1';
                });
            }
        };

        const animateSideCard = (card) => {
            if (!card) return;
            card.classList.remove(SIDE_ANIMATION_CLASS);
            void card.offsetWidth;
            card.classList.add(SIDE_ANIMATION_CLASS);
        };

        const handleNavigation = (direction) => {
            if (isTransitioning) return;
            isTransitioning = true;

            const activeCard = slotElements.active;
            const total = DISCIPLINES.length;

            if (!activeCard) {
                isTransitioning = false;
                return;
            }

            // Capturar disciplina atual antes da mudança
            const currentDiscipline = getDiscipline(0);
            
            // Calcular nova disciplina ANTES de mudar
            const tempIndex = direction === 'next'
                ? (currentIndex + 1) % total
                : (currentIndex - 1 + total) % total;
            const newDiscipline = DISCIPLINES[tempIndex];
            
            // IMPORTANTE: Iniciar animação dos ícones ANTES do card mudar
            // Isso garante que os ícones tenham tempo suficiente para se deslocar
            updateVolatileIcons(newDiscipline.id, true);

            activeCard.classList.add('is-fading-out');

            setTimeout(() => {
                activeCard.classList.add('is-hidden');
                activeCard.classList.remove('is-fading-out');

                currentIndex = tempIndex;

                renderActive();
                renderSides();

                // Animar todos os cards que mudaram (prev, next e estáticos)
                animateSideCard(slotElements.prev);
                animateSideCard(slotElements.next);
                
                // Animar todos os cards estáticos também
                const staticCards = carousel.querySelectorAll('.disciplina-card-static');
                staticCards.forEach(card => {
                    animateSideCard(card);
                });

                requestAnimationFrame(() => {
                    activeCard.classList.remove('is-hidden');
                });

                setTimeout(() => {
                    isTransitioning = false;
                }, SIDE_ANIMATION_DURATION);
            }, FADE_DURATION);
        };

        const goToNext = () => handleNavigation('next');
        const goToPrev = () => handleNavigation('prev');

        nextBtn?.addEventListener('click', goToNext);
        prevBtn?.addEventListener('click', goToPrev);
        slotElements.next?.addEventListener('click', goToNext);
        slotElements.prev?.addEventListener('click', goToPrev);

        renderSides();
        renderActive();
        
        // Inicializar ícones voláteis na posição inicial (sem animação)
        setTimeout(() => {
            const initialDiscipline = getDiscipline(0);
            updateVolatileIcons(initialDiscipline.id, false);
        }, 100);
        
        // Atualizar posição do container quando a janela redimensionar
        window.addEventListener('resize', () => {
            const currentDiscipline = getDiscipline(0);
            updateIconsContainerPosition();
        });
    }

    // Navegação para página de detalhes ao clicar em qualquer card de disciplina
    const disciplinaCards = document.querySelectorAll('.disciplina-card');
    
    disciplinaCards.forEach(card => {
        card.addEventListener('click', function(e) {
            // Verificar se o card está ativo ou é o próximo/prev (cliques válidos)
            const slot = this.getAttribute('data-slot');
            const isActive = this.classList.contains('active') || slot === 'active' || slot === 'next' || slot === 'prev';
            
            // Só redirecionar se não for um card estático e for um clique válido
            if (!this.classList.contains('disciplina-card-static') && isActive) {
                const disciplinaId = this.getAttribute('data-disciplina');
                const disciplinaIndex = this.getAttribute('data-index');
                
                // Usar o índice lógico (data-index) como ID da rota
                if (disciplinaIndex !== null) {
                    if (window.mpNavigate) window.mpNavigate(`/dash/disciplinas/detalhes/${disciplinaIndex}`);
                    else window.location.href = `/dash/disciplinas/detalhes/${disciplinaIndex}`;
                }
            }
        });
    });
});

