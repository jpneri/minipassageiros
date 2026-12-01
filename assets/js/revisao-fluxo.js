// JavaScript para a página aprender

let currentPage = 1;
 const totalPages = 11;
let userAnswers = {};

// Variáveis para modo de revisão
let isReviewMode = false;
let currentReviewPage = 1;
const totalReviewPages = 7;

document.addEventListener('DOMContentLoaded', function() {
    // Botão de fechar
    const closeBtn = document.querySelector('.rev-close-btn');
    if (closeBtn) {
        closeBtn.addEventListener('click', function() {
            // Adicione aqui a lógica para fechar a janela/modal
            console.log('Fechar clicado');
        });
    }

    // Botões de ação
    const actionButtons = document.querySelectorAll('.rev-action-btn');
    actionButtons.forEach((btn, index) => {
        btn.addEventListener('click', function() {
            console.log('Botão de ação clicado:', index);
            // Adicione aqui a lógica específica para cada botão
        });
    });

    // Botões de navegação
    const nextBtn = document.getElementById('nextBtn');
    const prevBtn = document.getElementById('prevBtn');

    if (nextBtn) {
        nextBtn.addEventListener('click', function() {
            if (isReviewMode) {
                if (currentReviewPage < totalReviewPages) {
                    currentReviewPage++;
                    updateReviewPage();
                }
            } else {
            if (currentPage < totalPages) {
                currentPage++;
                updatePage();
                }
            }
        });
    }

    if (prevBtn) {
        prevBtn.addEventListener('click', function() {
            if (isReviewMode) {
                if (currentReviewPage > 1) {
                    currentReviewPage--;
                    updateReviewPage();
                }
            } else {
            if (currentPage > 1) {
                currentPage--;
                updatePage();
                }
            }
        });
    }

    // Botões de resposta (múltipla escolha) - Page 2
    const answerButtons = document.querySelectorAll('.rev-page-2-answer-btn');
    answerButtons.forEach(btn => {
        btn.addEventListener('click', function() {
            // Remove seleção anterior
            answerButtons.forEach(b => b.classList.remove('selected'));
            // Adiciona seleção atual
            this.classList.add('selected');
        });
    });

    // Botões de resposta (múltipla escolha) - Page 3
    const answerButtonsPage3 = document.querySelectorAll('.rev-page-3-answer-btn');
    answerButtonsPage3.forEach(btn => {
        btn.addEventListener('click', function() {
            // Remove seleção anterior
            answerButtonsPage3.forEach(b => b.classList.remove('selected'));
            // Adiciona seleção atual
            this.classList.add('selected');
        });
    });

    // Botões Verdadeiro/Falso - Page 4
    const trueBtn = document.querySelector('.rev-page-4-true-btn');
    const falseBtn = document.querySelector('.rev-page-4-false-btn');
    
    if (trueBtn && falseBtn) {
        trueBtn.addEventListener('click', function() {
            trueBtn.classList.add('selected');
            falseBtn.classList.remove('selected');
            // Salva a resposta
            userAnswers[4] = 'true';
            // Avança automaticamente para a próxima página após um pequeno delay
            setTimeout(() => {
                if (currentPage < totalPages) {
                    currentPage++;
                    updatePage();
                }
            }, 200);
        });
        
        falseBtn.addEventListener('click', function() {
            falseBtn.classList.add('selected');
            trueBtn.classList.remove('selected');
            // Salva a resposta
            userAnswers[4] = 'false';
            // Avança automaticamente para a próxima página após um pequeno delay
            setTimeout(() => {
                if (currentPage < totalPages) {
                    currentPage++;
                    updatePage();
                }
            }, 200);
        });
    }

    // Funcionalidade de drag and drop para reordenar opções verticais (página 4)
    let dragState = {
        draggedElement: null,
        placeholder: null,
        isDragging: false,
        startY: 0,
        currentY: 0,
        touchId: null,
        moveHandler: null,
        endHandler: null
    };
    
    function initDragAndDrop() {
        const answersContainer = document.querySelector('.rev-page-5-answers-vertical');
        if (!answersContainer) return;
        
        // Limpa estado anterior e remove listeners antigos
        cleanupDragState();
        
        const items = Array.from(answersContainer.querySelectorAll('.rev-page-5-answer-btn-vertical'));
        
        items.forEach((item, index) => {
            item.dataset.index = index;
            item.removeAttribute('draggable');
            
            // Remove listeners antigos se existirem
            const newItem = item.cloneNode(true);
            item.parentNode.replaceChild(newItem, item);
        });
        
        // Re-seleciona os itens após clonar
        const freshItems = Array.from(answersContainer.querySelectorAll('.rev-page-5-answer-btn-vertical'));
        
        freshItems.forEach((item, index) => {
            item.dataset.index = index;
            
            item.addEventListener('mousedown', (e) => startDrag(e, item, false));
            item.addEventListener('touchstart', (e) => startDrag(e, item, true), { passive: false });
        });
        
        function startDrag(e, item, isTouch) {
            if (dragState.draggedElement) return;
            
            e.preventDefault();
            e.stopPropagation();
            
            const clientY = isTouch ? e.touches[0].clientY : e.clientY;
            const touchId = isTouch ? e.touches[0].identifier : null;
            
            dragState.draggedElement = item;
            dragState.startY = clientY;
            dragState.currentY = clientY;
            dragState.isDragging = false;
            dragState.touchId = touchId;
            
            // Cria placeholder
            const rect = item.getBoundingClientRect();
            dragState.placeholder = document.createElement('div');
            dragState.placeholder.className = 'page-5-answer-btn-vertical drag-placeholder';
            dragState.placeholder.style.height = rect.height + 'px';
            dragState.placeholder.style.margin = '0';
            dragState.placeholder.style.padding = '0';
            
            // Prepara elemento
            item.style.position = 'relative';
            item.style.zIndex = '1000';
            
            // Cria handlers
            dragState.moveHandler = (e) => handleMove(e, isTouch);
            dragState.endHandler = (e) => handleEnd(e, isTouch);
            
            // Adiciona listeners
            if (isTouch) {
                document.addEventListener('touchmove', dragState.moveHandler, { passive: false });
                document.addEventListener('touchend', dragState.endHandler, { passive: false });
                document.addEventListener('touchcancel', dragState.endHandler, { passive: false });
            } else {
                document.addEventListener('mousemove', dragState.moveHandler);
                document.addEventListener('mouseup', dragState.endHandler);
            }
        }
        
        function handleMove(e, isTouch) {
            if (!dragState.draggedElement) return;
            
            let clientY, clientX;
            
            if (isTouch) {
                const touch = Array.from(e.touches).find(t => t.identifier === dragState.touchId);
                if (!touch) return;
                clientY = touch.clientY;
                clientX = touch.clientX;
            } else {
                clientY = e.clientY;
                clientX = e.clientX;
            }
            
            dragState.currentY = clientY;
            const deltaY = dragState.currentY - dragState.startY;
            
            if (Math.abs(deltaY) > 8) {
                if (!dragState.isDragging) {
                    dragState.isDragging = true;
                    dragState.draggedElement.classList.add('dragging');
                    dragState.draggedElement.style.opacity = '0.5';
                    dragState.draggedElement.style.pointerEvents = 'none';
                    
                    // Obtém posição inicial ANTES de mover
                    const rect = dragState.draggedElement.getBoundingClientRect();
                    const containerRect = answersContainer.getBoundingClientRect();
                    
                    // Insere placeholder PRIMEIRO no lugar exato do elemento
                    dragState.placeholder.style.height = rect.height + 'px';
                    answersContainer.insertBefore(dragState.placeholder, dragState.draggedElement);
                    
                    // AGORA muda para absolute e remove do fluxo
                    dragState.draggedElement.style.position = 'absolute';
                    dragState.draggedElement.style.top = (rect.top - containerRect.top) + 'px';
                    dragState.draggedElement.style.left = (rect.left - containerRect.left) + 'px';
                    dragState.draggedElement.style.width = rect.width + 'px';
                    dragState.draggedElement.style.margin = '0';
                    
                    if (isTouch) {
                        document.body.style.overflow = 'hidden';
                    }
                }
                
                // Move visualmente
                const containerRect = answersContainer.getBoundingClientRect();
                const newTop = dragState.startY - containerRect.top + deltaY;
                dragState.draggedElement.style.top = newTop + 'px';
                
                // Encontra item alvo
                const allItems = Array.from(answersContainer.querySelectorAll('.rev-page-5-answer-btn-vertical'));
                allItems.forEach(i => {
                    if (i !== dragState.draggedElement && i !== dragState.placeholder) {
                        i.classList.remove('drag-over');
                    }
                });
                
                // Encontra item na posição Y
                let targetItem = null;
                for (let item of allItems) {
                    if (item === dragState.draggedElement || item === dragState.placeholder) continue;
                    
                    const rect = item.getBoundingClientRect();
                    if (clientY >= rect.top && clientY <= rect.bottom) {
                        targetItem = item;
                        break;
                    }
                }
                
                if (targetItem) {
                    targetItem.classList.add('drag-over');
                    
                    const rect = targetItem.getBoundingClientRect();
                    const midpoint = rect.top + rect.height / 2;
                    
                    if (clientY < midpoint) {
                        if (dragState.placeholder.parentNode && dragState.placeholder !== targetItem.previousSibling) {
                            answersContainer.insertBefore(dragState.placeholder, targetItem);
                        }
                    } else {
                        if (dragState.placeholder.parentNode) {
                            const next = targetItem.nextSibling;
                            if (next && next !== dragState.placeholder) {
                                answersContainer.insertBefore(dragState.placeholder, next);
                            } else if (next !== dragState.placeholder) {
                                answersContainer.appendChild(dragState.placeholder);
                            }
                        }
                    }
                }
            }
            
            e.preventDefault();
        }
        
        function handleEnd(e, isTouch) {
            if (!dragState.draggedElement) return;
            
            if (isTouch) {
                if (dragState.touchId !== null) {
                    const touch = e.changedTouches ? Array.from(e.changedTouches).find(t => t.identifier === dragState.touchId) : null;
                    if (!touch && e.type !== 'touchcancel') return;
                }
            }
            
            // Remove listeners
            if (dragState.moveHandler) {
                document.removeEventListener('mousemove', dragState.moveHandler);
                document.removeEventListener('touchmove', dragState.moveHandler);
            }
            if (dragState.endHandler) {
                document.removeEventListener('mouseup', dragState.endHandler);
                document.removeEventListener('touchend', dragState.endHandler);
                document.removeEventListener('touchcancel', dragState.endHandler);
            }
            
            if (isTouch) {
                document.body.style.overflow = '';
            }
            
            if (dragState.isDragging) {
                // Move elemento para posição do placeholder
                if (dragState.placeholder && dragState.placeholder.parentNode) {
                    answersContainer.insertBefore(dragState.draggedElement, dragState.placeholder);
                    answersContainer.removeChild(dragState.placeholder);
                }
                
                // Limpa estilos
                const el = dragState.draggedElement;
                el.classList.remove('dragging');
                el.style.opacity = '';
                el.style.transform = '';
                el.style.position = '';
                el.style.zIndex = '';
                el.style.pointerEvents = '';
                el.style.top = '';
                el.style.left = '';
                el.style.width = '';
                el.style.margin = '';
                
                // Remove drag-over
                const allItems = Array.from(answersContainer.querySelectorAll('.rev-page-5-answer-btn-vertical'));
                allItems.forEach(i => i.classList.remove('drag-over'));
                
                // Atualiza índices
                const updatedItems = Array.from(answersContainer.querySelectorAll('.rev-page-5-answer-btn-vertical'));
                updatedItems.forEach((item, index) => {
                    item.dataset.index = index;
        });
            } else {
                dragState.draggedElement.style.position = '';
                dragState.draggedElement.style.zIndex = '';
            }
            
            cleanupDragState();
            e.preventDefault();
        }
        
        function cleanupDragState() {
            if (dragState.moveHandler) {
                document.removeEventListener('mousemove', dragState.moveHandler);
                document.removeEventListener('touchmove', dragState.moveHandler);
            }
            if (dragState.endHandler) {
                document.removeEventListener('mouseup', dragState.endHandler);
                document.removeEventListener('touchend', dragState.endHandler);
                document.removeEventListener('touchcancel', dragState.endHandler);
            }
            
            dragState.draggedElement = null;
            dragState.placeholder = null;
            dragState.isDragging = false;
            dragState.startY = 0;
            dragState.currentY = 0;
            dragState.touchId = null;
            dragState.moveHandler = null;
            dragState.endHandler = null;
            document.body.style.overflow = '';
        }
    }

    // Botões de múltipla seleção (página 7)
    const answerButtonsMulti = document.querySelectorAll('.rev-page-7-answer-btn-multi');
    answerButtonsMulti.forEach(btn => {
        btn.addEventListener('click', function() {
            // Toggle seleção (permite múltiplas seleções)
            this.classList.toggle('selected');
        });
    });

    // Botões de palavras (página 9) - preencher lacunas
    const wordOptionButtons = document.querySelectorAll('.rev-page-9-word-option-btn');
    const blankSpaces = document.querySelectorAll('.rev-page-9-blank-space');
    let currentBlankIndex = 0;

    wordOptionButtons.forEach(btn => {
        btn.addEventListener('click', function() {
            if (this.classList.contains('used')) return;
            
            // Preenche a próxima lacuna disponível
            if (currentBlankIndex < blankSpaces.length) {
                const blank = blankSpaces[currentBlankIndex];
                blank.textContent = this.textContent;
                blank.classList.add('filled');
                this.classList.add('used');
                this.classList.remove('selected');
                currentBlankIndex++;
            }
        });
    });

    // Sistema de contagem de respostas
    const totalQuestions = 8; // Página 1 não tem resposta, apenas apresentação
    
    // Respostas corretas definidas para testes
    const correctAnswers = {
        2: 'C', // Página 2 - resposta C
        3: 'true', // Página 3 - Verdadeiro
        4: '2', // Página 4 - segunda opção (data-answer="2")
        5: 'answered', // Página 5 - mapa 1 (sempre correto se movido)
        6: 'answered', // Página 6 - mapa 2 (sempre correto se movido)
        7: ['1', '3'], // Página 7 - múltipla seleção: primeira e terceira opções (data-answer="1" e "3")
        8: 'answered', // Página 8 - preenchimento livre (sempre correto se preenchido)
        9: ['sustentável', 'saudável'] // Página 9 - palavras: "sustentável" e "saudável" (em qualquer ordem)
    };
    
    // Função para coletar respostas do usuário
    function collectUserAnswers() {
        const answers = {};
        
        // Página 1 - não tem resposta (apenas apresentação)
        
        // Página 2 - múltipla escolha (A, B, C, D)
        const page2Answer = document.querySelector('.rev-page-2 .rev-page-2-answer-btn.selected');
        if (page2Answer) {
            answers[2] = page2Answer.getAttribute('data-answer');
        }
        
        // Página 3 - múltipla escolha (A, B, C, D)
        const page3Answer = document.querySelector('.rev-page-3 .rev-page-3-answer-btn.selected');
        if (page3Answer) {
            answers[3] = page3Answer.getAttribute('data-answer');
        }
        
        // Página 4 - verdadeiro/falso
        const page4True = document.querySelector('.rev-page-4 .rev-page-4-true-btn.selected');
        const page4False = document.querySelector('.rev-page-4 .rev-page-4-false-btn.selected');
        if (page4True) {
            answers[4] = 'true';
        } else if (page4False) {
            answers[4] = 'false';
        }
        
        // Página 5 - mapa 1 (sempre conta como respondida se o marcador foi movido)
        const mapMarker = document.getElementById('mapMarker');
        if (mapMarker && mapMarker.style.left && mapMarker.style.left !== '') {
            answers[5] = 'answered';
        }
        
        // Página 6 - mapa 2 (sempre conta como respondida se o marcador foi movido)
        const mapMarker2 = document.getElementById('mapMarker2');
        if (mapMarker2 && mapMarker2.style.left && mapMarker2.style.left !== '') {
            answers[6] = 'answered';
        }
        
        // Página 7 - múltipla seleção
        const page7Answers = Array.from(document.querySelectorAll('.rev-page-7 .rev-page-7-answer-btn-multi.selected'))
            .map(btn => btn.getAttribute('data-answer'))
            .sort(); // Ordena para comparação
        if (page7Answers.length > 0) {
            answers[7] = page7Answers;
        }
        
        // Página 8 - preenchimento livre (sempre conta como respondida se preenchida)
        const page8Inputs = document.querySelectorAll('.rev-page-8 .rev-page-8-fill-input');
        const page8Filled = Array.from(page8Inputs).every(input => input.value.trim() !== '');
        if (page8Filled) {
            answers[8] = 'answered';
        }
        
        // Página 9 - palavras preenchidas
        const page9Blanks = document.querySelectorAll('.rev-page-9 .rev-page-9-blank-space.filled');
        if (page9Blanks.length === 2) {
            answers[9] = Array.from(page9Blanks).map(blank => blank.textContent.trim()).sort();
        }
        
        return answers;
    }
    
    // Função para verificar se a resposta está correta
    function isAnswerCorrect(questionNum, userAnswer) {
        const correct = correctAnswers[questionNum];
        
        if (!userAnswer) {
            return false; // Não respondeu
        }
        
        // Para arrays (múltipla seleção)
        if (Array.isArray(correct)) {
            if (!Array.isArray(userAnswer)) {
                return false;
            }
            // Verifica se os arrays têm os mesmos elementos
            if (correct.length !== userAnswer.length) {
                return false;
            }
            return correct.every(ans => userAnswer.includes(ans));
        }
        
        // Para respostas simples
        return userAnswer === correct;
    }
    
    // Função para calcular a nota
    function calculateScore() {
        const userAnswers = collectUserAnswers();
        let correct = 0;
        let incorrect = 0;
        
        // Verifica cada questão (pula a página 1 que não tem resposta)
        for (let i = 2; i <= 8; i++) {
            if (isAnswerCorrect(i, userAnswers[i])) {
                correct++;
            } else if (userAnswers[i]) {
                incorrect++; // Respondeu mas errou
            } else {
                incorrect++; // Não respondeu (considera incorreto)
            }
        }
        
        // Determina se o resultado é bom (70% ou mais de acertos)
        const percentage = (correct / totalQuestions) * 100;
        const isGood = percentage >= 70;
        
        return { correct, incorrect, isGood };
    }

    // Botão de submeter
    const submitBtn = document.getElementById('submitBtn');
    if (submitBtn) {
        submitBtn.addEventListener('click', function() {
            // Calcula a nota
            const score = calculateScore();
            
            // Atualiza os contadores
            const correctCount = document.getElementById('correctCount');
            const incorrectCount = document.getElementById('incorrectCount');
            const correctCountBad = document.getElementById('correctCountBad');
            const incorrectCountBad = document.getElementById('incorrectCountBad');
            
            if (score.isGood) {
                // Resultado bom - página 10
                if (correctCount) correctCount.textContent = score.correct;
                if (incorrectCount) incorrectCount.textContent = score.incorrect;
                currentPage = 10;
            } else {
                // Resultado ruim - página 11
                if (correctCountBad) correctCountBad.textContent = score.correct;
                if (incorrectCountBad) incorrectCountBad.textContent = score.incorrect;
                currentPage = 11;
            }
            
            updatePage();
        });
    }

    function updatePage() {
        // Esconde todas as páginas
        document.querySelectorAll('.rev-page').forEach(page => {
            page.classList.remove('active');
        });

        // Mostra a página atual
        const currentPageElement = document.querySelector(`.rev-page-${currentPage}`);
        if (currentPageElement) {
            currentPageElement.classList.add('active');
        }

        // Atualiza indicadores de progresso
        updateProgressIndicators();

        // Atualiza botões de navegação
        const submitBtn = document.getElementById('submitBtn');
        
        if (prevBtn) {
            // Esconde o botão de voltar nas páginas 1 e 2
            if (currentPage <= 2) {
                prevBtn.style.display = 'none';
            } else {
            prevBtn.style.display = 'flex';
                prevBtn.style.opacity = '1';
                prevBtn.style.pointerEvents = 'auto';
            }
        }
        
        // Na última página (9), mostra botão de submeter em vez do next
        if (currentPage === 9) {
            if (nextBtn) {
                nextBtn.style.display = 'none';
            }
            if (submitBtn) {
                submitBtn.style.display = 'flex';
            }
        } else if (currentPage === 10 || currentPage === 11) {
            // Na página de resultados, esconde todos os botões de navegação
            if (nextBtn) {
                nextBtn.style.display = 'none';
            }
            if (prevBtn) {
                prevBtn.style.display = 'none';
            }
            if (submitBtn) {
                submitBtn.style.display = 'none';
            }
            
            // Esconde os botões de ação nas páginas de resultados
            const actionButtons = document.querySelector('.rev-action-buttons');
            if (actionButtons) {
                actionButtons.style.display = 'none';
            }
            
            // Adiciona listener para box de incorretas na página 10
            if (currentPage === 10) {
                const page10IncorrectBox = document.querySelector('.rev-page-10-incorrect-box');
                if (page10IncorrectBox) {
                    // Remove listener anterior se existir
                    const newBox = page10IncorrectBox.cloneNode(true);
                    page10IncorrectBox.parentNode.replaceChild(newBox, page10IncorrectBox);
                    
                    // Adiciona novo listener
                    const freshBox = document.querySelector('.rev-page-10-incorrect-box');
                    if (freshBox) {
                        freshBox.addEventListener('click', function() {
                            currentPage = 11;
                            updatePage();
                        });
                        freshBox.style.cursor = 'pointer';
                    }
                }
            }
            
            // Adiciona listeners para botões de revisão
            const reviewButtons = document.querySelectorAll('.rev-review-btn');
            reviewButtons.forEach(btn => {
                if (!btn.hasAttribute('data-review-listener')) {
                    btn.setAttribute('data-review-listener', 'true');
                    btn.addEventListener('click', function(e) {
                        e.preventDefault();
                        e.stopPropagation();
                        // Redireciona para a página de revisão
                        if (window.mpNavigate) window.mpNavigate('/aprender/revisao');
                        else window.location.href = '/aprender/revisao';
                    });
                }
            });
        } else {
            // Mostra os botões de ação nas outras páginas (exceto página 2 que tem seus próprios)
            if (currentPage !== 2) {
                const actionButtons = document.querySelector('.rev-action-buttons');
                if (actionButtons) {
                    actionButtons.style.display = 'flex';
                }
            } else {
                // Esconde os botões de ação fixos na página 2
                const actionButtons = document.querySelector('.rev-action-buttons');
                if (actionButtons) {
                    actionButtons.style.display = 'none';
                }
            }
            if (nextBtn) {
                nextBtn.style.display = 'flex';
                nextBtn.style.opacity = currentPage < totalPages ? '1' : '0.3';
                nextBtn.style.pointerEvents = currentPage < totalPages ? 'auto' : 'none';
            }
            if (submitBtn) {
                submitBtn.style.display = 'none';
            }
        }

        // Inicializa drag and drop quando a página 5 for exibida
        if (currentPage === 5) {
            setTimeout(initDragAndDrop, 100);
        }

        // Inicializa o marcador quando a página 6 for exibida
        if (currentPage === 6) {
            setTimeout(initMapMarker, 100);
        }

        // Reseta as lacunas quando a página 9 for exibida
        if (currentPage === 9) {
            currentBlankIndex = 0;
            blankSpaces.forEach(blank => {
                blank.textContent = '________';
                blank.classList.remove('filled');
            });
            wordOptionButtons.forEach(btn => {
                btn.classList.remove('used');
            });
        }
    }

    function updateProgressIndicators() {
        const segments = document.querySelectorAll('.rev-progress-segment');
        
        // Mapeia as páginas para as barrinhas:
        // Barrinha 0 (index 0): páginas 1 e 2
        // Barrinha 1 (index 1): página 3
        // Barrinha 2 (index 2): página 4
        // Barrinha 3 (index 3): página 5 (mapa 1)
        // Barrinha 4 (index 4): página 6 (mapa 2)
        // Barrinha 5 (index 5): página 7 (múltipla seleção)
        // Barrinha 6 (index 6): página 8 (preenchimento)
        // Barrinha 7 (index 7): página 9 (palavras)
        // Barrinha 8 (index 8): páginas 10 e 11 (resultados)
        
        let activeSegmentIndex = -1;
        
        if (currentPage === 1 || currentPage === 2) {
            activeSegmentIndex = 0; // Primeira barrinha para páginas 1 e 2
        } else if (currentPage === 3) {
            activeSegmentIndex = 1;
        } else if (currentPage === 4) {
            activeSegmentIndex = 2;
        } else if (currentPage === 5) {
            activeSegmentIndex = 3;
        } else if (currentPage === 6) {
            activeSegmentIndex = 4;
        } else if (currentPage === 7) {
            activeSegmentIndex = 5;
        } else if (currentPage === 8) {
            activeSegmentIndex = 6;
        } else if (currentPage === 9) {
            activeSegmentIndex = 7;
        } else if (currentPage === 10 || currentPage === 11) {
            activeSegmentIndex = 8; // Última barrinha para páginas de resultados
        }
        
        segments.forEach((segment, index) => {
            if (index === activeSegmentIndex) {
                segment.classList.add('active');
            } else {
                segment.classList.remove('active');
            }
        });
    }

    // Funcionalidade de arrastar marcador do mapa
    function initMapMarker() {
        const mapMarker = document.getElementById('mapMarker');
            const mapContainer = document.querySelector('.rev-page-5-map-container');
        
        if (mapMarker && mapContainer) {
            let isDragging = false;
            let isClickingMarker = false;
            let dragStartX = 0;
            let dragStartY = 0;
            let markerStartX = 0;
            let markerStartY = 0;
            
            const mapImage = document.querySelector('.rev-page-5-map-image');
            
            // Função para posicionar o marcador em um ponto específico
            function positionMarker(x, y) {
                const containerRect = mapContainer.getBoundingClientRect();
                const imageRect = mapImage.getBoundingClientRect();
                
                // Calcula a posição relativa ao container
                const relativeX = x - containerRect.left;
                const relativeY = y - containerRect.top;
                
                // Verifica se o ponto está dentro da imagem
                const imageLeft = imageRect.left - containerRect.left;
                const imageTop = imageRect.top - containerRect.top;
                const imageRight = imageLeft + imageRect.width;
                const imageBottom = imageTop + imageRect.height;
                
                if (relativeX >= imageLeft && relativeX <= imageRight &&
                    relativeY >= imageTop && relativeY <= imageBottom) {
                    // Limita o marcador dentro dos limites da imagem
                    const markerSize = 24;
                    const minX = imageLeft + markerSize / 2;
                    const minY = imageTop + markerSize / 2;
                    const maxX = imageRight - markerSize / 2;
                    const maxY = imageBottom - markerSize / 2;
                    
                    const finalX = Math.max(minX, Math.min(maxX, relativeX));
                    const finalY = Math.max(minY, Math.min(maxY, relativeY));
                    
                    mapMarker.style.left = finalX + 'px';
                    mapMarker.style.top = finalY + 'px';
                    mapMarker.style.display = 'block';
                }
            }
            
            // Clique no mapa para posicionar o marcador
            function handleMapClick(e) {
                // Se está arrastando o marcador, não processa o click no mapa
                if (isClickingMarker) {
                    return;
                }
                
                // Ignora se o clique foi no marcador
                if (e.target === mapMarker || (mapMarker && mapMarker.contains(e.target))) {
                    return;
                }
                
                e.preventDefault();
                e.stopPropagation();
                
                let x, y;
                if (e.type === 'touchend' && e.changedTouches) {
                    x = e.changedTouches[0].clientX;
                    y = e.changedTouches[0].clientY;
                } else {
                    x = e.clientX;
                    y = e.clientY;
                }
                
                positionMarker(x, y);
            }
            
            // Adiciona listeners de clique no mapa
            mapContainer.addEventListener('click', handleMapClick);
            mapImage.addEventListener('click', handleMapClick);
            mapImage.addEventListener('touchend', handleMapClick);
            
            // Funcionalidade de arrastar o marcador
            function dragStart(e) {
                // Marca que está clicando no marcador para evitar conflito com clique no mapa
                isClickingMarker = true;
                isDragging = false;
                const containerRect = mapContainer.getBoundingClientRect();
                
                // Posição inicial do mouse
                if (e.type === 'touchstart') {
                    dragStartX = e.touches[0].clientX;
                    dragStartY = e.touches[0].clientY;
                } else {
                    dragStartX = e.clientX;
                    dragStartY = e.clientY;
                }
                
                // Posição inicial do marcador
                markerStartX = parseFloat(mapMarker.style.left) || 0;
                markerStartY = parseFloat(mapMarker.style.top) || 0;
                
                e.preventDefault();
                e.stopPropagation();
            }
            
            function drag(e) {
                if (!isClickingMarker) return;
                
                const containerRect = mapContainer.getBoundingClientRect();
                let currentX, currentY;
                
                if (e.type === 'touchmove') {
                    currentX = e.touches[0].clientX;
                    currentY = e.touches[0].clientY;
                } else {
                    currentX = e.clientX;
                    currentY = e.clientY;
                }
                
                // Calcula o deslocamento
                const deltaX = currentX - dragStartX;
                const deltaY = currentY - dragStartY;
                
                // Verifica se moveu o suficiente para considerar como arrasto
                const dragDistance = Math.sqrt(deltaX * deltaX + deltaY * deltaY);
                if (dragDistance > 5) {
                    isDragging = true;
                }
                
                if (!isDragging) return;
                
                e.preventDefault();
                
                // Nova posição do marcador
                const newX = containerRect.left + markerStartX + deltaX;
                const newY = containerRect.top + markerStartY + deltaY;
                
                positionMarker(newX, newY);
            }
            
            function dragEnd(e) {
                if (isClickingMarker) {
                    // Pequeno delay para evitar que o click no mapa seja processado
                    setTimeout(() => {
                        isClickingMarker = false;
                    }, 100);
                }
                isDragging = false;
            }
            
            // Listeners de arrasto apenas no marcador
            mapMarker.addEventListener('mousedown', dragStart);
            mapMarker.addEventListener('touchstart', dragStart, { passive: false });
            
            // Listeners globais para o arrasto
            document.addEventListener('mousemove', drag);
            document.addEventListener('mouseup', dragEnd);
            document.addEventListener('touchmove', drag, { passive: false });
            document.addEventListener('touchend', dragEnd);
        }
    }

    // Funcionalidade de arrastar marcador do mapa 2
    function initMapMarker2() {
            const mapMarker = document.getElementById('mapMarker2');
            const mapContainer = document.querySelector('.rev-page-6-map-container');
            
            if (mapMarker && mapContainer) {
            let isDragging = false;
            let isClickingMarker = false;
            let dragStartX = 0;
            let dragStartY = 0;
            let markerStartX = 0;
            let markerStartY = 0;
            
            const mapImage = document.querySelector('.rev-page-6-map-image');
            
            // Função para posicionar o marcador em um ponto específico
            function positionMarker(x, y) {
                const containerRect = mapContainer.getBoundingClientRect();
                const imageRect = mapImage.getBoundingClientRect();
                
                // Calcula a posição relativa ao container
                const relativeX = x - containerRect.left;
                const relativeY = y - containerRect.top;
                
                // Verifica se o ponto está dentro da imagem
                const imageLeft = imageRect.left - containerRect.left;
                const imageTop = imageRect.top - containerRect.top;
                const imageRight = imageLeft + imageRect.width;
                const imageBottom = imageTop + imageRect.height;
                
                if (relativeX >= imageLeft && relativeX <= imageRight &&
                    relativeY >= imageTop && relativeY <= imageBottom) {
                    // Limita o marcador dentro dos limites da imagem
                    const markerSize = 24;
                    const minX = imageLeft + markerSize / 2;
                    const minY = imageTop + markerSize / 2;
                    const maxX = imageRight - markerSize / 2;
                    const maxY = imageBottom - markerSize / 2;
                    
                    const finalX = Math.max(minX, Math.min(maxX, relativeX));
                    const finalY = Math.max(minY, Math.min(maxY, relativeY));
                    
                    mapMarker.style.left = finalX + 'px';
                    mapMarker.style.top = finalY + 'px';
                    mapMarker.style.display = 'block';
                }
            }
            
            // Clique no mapa para posicionar o marcador
            function handleMapClick(e) {
                // Se está arrastando o marcador, não processa o click no mapa
                if (isClickingMarker) {
                    return;
                }
                
                // Ignora se o clique foi no marcador
                if (e.target === mapMarker || (mapMarker && mapMarker.contains(e.target))) {
                    return;
                }
                
                e.preventDefault();
                e.stopPropagation();
                
                let x, y;
                if (e.type === 'touchend' && e.changedTouches) {
                    x = e.changedTouches[0].clientX;
                    y = e.changedTouches[0].clientY;
                } else {
                    x = e.clientX;
                    y = e.clientY;
                }
                
                positionMarker(x, y);
            }
            
            // Adiciona listeners de clique no mapa
            mapContainer.addEventListener('click', handleMapClick);
            mapImage.addEventListener('click', handleMapClick);
            mapImage.addEventListener('touchend', handleMapClick);
            
            // Funcionalidade de arrastar o marcador
            function dragStart(e) {
                // Marca que está clicando no marcador para evitar conflito com clique no mapa
                isClickingMarker = true;
                isDragging = false;
                const containerRect = mapContainer.getBoundingClientRect();
                
                // Posição inicial do mouse
                if (e.type === 'touchstart') {
                    dragStartX = e.touches[0].clientX;
                    dragStartY = e.touches[0].clientY;
                } else {
                    dragStartX = e.clientX;
                    dragStartY = e.clientY;
                }
                
                // Posição inicial do marcador
                markerStartX = parseFloat(mapMarker.style.left) || 0;
                markerStartY = parseFloat(mapMarker.style.top) || 0;
                
                e.preventDefault();
                e.stopPropagation();
            }
            
            function drag(e) {
                if (!isClickingMarker) return;
                
                const containerRect = mapContainer.getBoundingClientRect();
                let currentX, currentY;
                
                if (e.type === 'touchmove') {
                    currentX = e.touches[0].clientX;
                    currentY = e.touches[0].clientY;
                } else {
                    currentX = e.clientX;
                    currentY = e.clientY;
                }
                
                // Calcula o deslocamento
                const deltaX = currentX - dragStartX;
                const deltaY = currentY - dragStartY;
                
                // Verifica se moveu o suficiente para considerar como arrasto
                const dragDistance = Math.sqrt(deltaX * deltaX + deltaY * deltaY);
                if (dragDistance > 5) {
                    isDragging = true;
                }
                
                if (!isDragging) return;
                
                e.preventDefault();
                
                // Nova posição do marcador
                const newX = containerRect.left + markerStartX + deltaX;
                const newY = containerRect.top + markerStartY + deltaY;
                
                positionMarker(newX, newY);
            }
            
            function dragEnd(e) {
                if (isClickingMarker) {
                    // Pequeno delay para evitar que o click no mapa seja processado
                    setTimeout(() => {
                        isClickingMarker = false;
                    }, 100);
                }
                isDragging = false;
            }
            
            // Listeners de arrasto apenas no marcador
            mapMarker.addEventListener('mousedown', dragStart);
            mapMarker.addEventListener('touchstart', dragStart, { passive: false });
            
            // Listeners globais para o arrasto
            document.addEventListener('mousemove', drag);
            document.addEventListener('mouseup', dragEnd);
            document.addEventListener('touchmove', drag, { passive: false });
            document.addEventListener('touchend', dragEnd);
        }
    }

    // Função para reiniciar o teste
    function resetTest() {
        // Reseta a página atual para a primeira
        currentPage = 1;
        
        // Limpa todas as respostas do usuário
        userAnswers = {};
        
        // Remove todas as seleções
        document.querySelectorAll('.rev-page-2-answer-btn').forEach(btn => {
            btn.classList.remove('selected');
        });
        document.querySelectorAll('.rev-page-5-answer-btn-vertical').forEach(btn => {
            btn.classList.remove('selected');
        });
        document.querySelectorAll('.rev-page-7-answer-btn-multi').forEach(btn => {
            btn.classList.remove('selected');
        });
        
        // Remove seleção dos botões verdadeiro/falso
        if (trueBtn) trueBtn.classList.remove('selected');
        if (falseBtn) falseBtn.classList.remove('selected');
        
        // Reseta o marcador do mapa 1
        const mapMarker = document.getElementById('mapMarker');
        if (mapMarker) {
            mapMarker.style.left = '';
            mapMarker.style.top = '';
            mapMarker.style.display = 'none';
        }
        
        // Reseta o marcador do mapa 2
        const mapMarker2 = document.getElementById('mapMarker2');
        if (mapMarker2) {
            mapMarker2.style.left = '';
            mapMarker2.style.top = '';
            mapMarker2.style.display = 'none';
        }
        
        // Reseta os inputs de preenchimento
        document.querySelectorAll('.rev-page-8-fill-input').forEach(input => {
            input.value = '';
        });
        
        // Reseta as lacunas da página 9
        const blankSpaces = document.querySelectorAll('.rev-page-9-blank-space');
        blankSpaces.forEach(blank => {
            blank.textContent = '________';
            blank.classList.remove('filled');
        });
        document.querySelectorAll('.rev-page-9-word-option-btn').forEach(btn => {
            btn.classList.remove('used');
        });
        currentBlankIndex = 0;
        
        // Atualiza a página
        updatePage();
    }
    
    // Botão "Tentar novamente" (retry-btn)
    const retryButtons = document.querySelectorAll('.rev-retry-btn');
    retryButtons.forEach(btn => {
        btn.addEventListener('click', function() {
            resetTest();
        });
    });

    // Box de Corretas na página 10 - navega para página 10
    const page10CorrectBox = document.querySelector('.rev-page-10-correct-box');
    if (page10CorrectBox) {
        page10CorrectBox.addEventListener('click', function() {
            currentPage = 10;
            updatePage();
        });
        page10CorrectBox.style.cursor = 'pointer';
    }

    // Box de Corretas na página 11 - navega para página 10 (Muito bem)
    const page11CorrectBox = document.querySelector('.rev-page-11-correct-box');
    if (page11CorrectBox) {
        page11CorrectBox.addEventListener('click', function() {
            currentPage = 10;
            updatePage();
        });
        page11CorrectBox.style.cursor = 'pointer';
    }

    // Box de Incorretas na página 9 - será adicionado dinamicamente quando a página 9 for exibida

    // Função para iniciar modo de revisão
    function startReviewMode() {
        isReviewMode = true;
        currentReviewPage = 1;
        updateReviewPage();
    }
    
    // Função para atualizar página de revisão
    function updateReviewPage() {
        // Esconde todas as páginas normais e de revisão
        document.querySelectorAll('.rev-page').forEach(page => {
            page.classList.remove('active');
        });
        document.querySelectorAll('.rev-review-page').forEach(page => {
            page.classList.remove('active');
        });
        
        // Mostra a página de revisão atual
        const currentReviewPageElement = document.querySelector(`.rev-review-${currentReviewPage}`);
        if (currentReviewPageElement) {
            currentReviewPageElement.classList.add('active');
        }
        
        // Atualiza botões de navegação para revisão
        if (prevBtn) {
            prevBtn.style.display = 'flex';
            prevBtn.style.opacity = currentReviewPage > 1 ? '1' : '0.3';
            prevBtn.style.pointerEvents = currentReviewPage > 1 ? 'auto' : 'none';
        }
        
        if (nextBtn) {
            if (currentReviewPage < totalReviewPages) {
                nextBtn.style.display = 'flex';
                nextBtn.style.opacity = '1';
                nextBtn.style.pointerEvents = 'auto';
            } else {
                nextBtn.style.display = 'none';
            }
        }
        
        // Mostra action buttons nas páginas de revisão
        const actionButtons = document.querySelector('.rev-action-buttons');
        if (actionButtons) {
            actionButtons.style.display = 'flex';
        }
        
        // Inicializa funcionalidades específicas de cada página de revisão
        if (currentReviewPage === 3) {
            setTimeout(() => initReviewDragAndDrop(), 100);
        }
        
        if (currentReviewPage === 4) {
            setTimeout(() => initReviewMapMarker(), 100);
        }
        
        if (currentReviewPage === 7) {
            initReviewWordOptions();
        }
    }
    
    // Função para drag and drop na página de revisão 3
    function initReviewDragAndDrop() {
        const answersContainer = document.querySelector('.rev-review-3-answers-vertical');
        if (!answersContainer) return;
        
        const items = Array.from(answersContainer.querySelectorAll('.rev-review-3-answer-btn-vertical'));
        
        items.forEach((item, index) => {
            item.dataset.index = index;
            
            const handleStart = (e, isTouch) => {
                e.preventDefault();
                e.stopPropagation();
                
                const clientY = isTouch ? e.touches[0].clientY : e.clientY;
                const startY = clientY;
                const rect = item.getBoundingClientRect();
                
                const placeholder = document.createElement('div');
                placeholder.className = 'review-3-answer-btn-vertical drag-placeholder';
                placeholder.style.height = rect.height + 'px';
                placeholder.style.margin = '0';
                
                item.classList.add('dragging');
                item.style.position = 'absolute';
                item.style.top = rect.top + 'px';
                item.style.left = rect.left + 'px';
                item.style.width = rect.width + 'px';
                item.style.margin = '0';
                item.style.zIndex = '1000';
                
                answersContainer.insertBefore(placeholder, item);
                
                const handleMove = (e) => {
                    e.preventDefault();
                    const currentY = isTouch ? e.touches[0].clientY : e.clientY;
                    const deltaY = currentY - startY;
                    
                    item.style.top = (rect.top + deltaY) + 'px';
                    
                    const allItems = Array.from(answersContainer.querySelectorAll('.rev-review-3-answer-btn-vertical'));
                    allItems.forEach(i => {
                        if (i !== item && i !== placeholder) {
                            i.classList.remove('drag-over');
                            const iRect = i.getBoundingClientRect();
                            if (currentY >= iRect.top && currentY <= iRect.bottom) {
                                i.classList.add('drag-over');
                            }
                        }
                    });
                };
                
                const handleEnd = (e) => {
                    e.preventDefault();
                    const currentY = isTouch ? (e.changedTouches ? e.changedTouches[0].clientY : currentY) : e.clientY;
                    
                    const allItems = Array.from(answersContainer.querySelectorAll('.rev-review-3-answer-btn-vertical'));
                    let targetItem = null;
                    
                    for (let i of allItems) {
                        if (i !== item && i !== placeholder) {
                            const iRect = i.getBoundingClientRect();
                            if (currentY >= iRect.top && currentY <= iRect.bottom) {
                                targetItem = i;
                                break;
                            }
                        }
                    }
                    
                    if (targetItem && placeholder.parentNode) {
                        if (currentY < targetItem.getBoundingClientRect().top + targetItem.getBoundingClientRect().height / 2) {
                            answersContainer.insertBefore(item, targetItem);
                        } else {
                            answersContainer.insertBefore(item, targetItem.nextSibling);
                        }
                    }
                    
                    placeholder.remove();
                    item.classList.remove('dragging');
                    item.style.position = '';
                    item.style.top = '';
                    item.style.left = '';
                    item.style.width = '';
                    item.style.margin = '';
                    item.style.zIndex = '';
                    
                    allItems.forEach(i => i.classList.remove('drag-over'));
                    
                    document.removeEventListener('mousemove', handleMove);
                    document.removeEventListener('mouseup', handleEnd);
                    document.removeEventListener('touchmove', handleMove);
                    document.removeEventListener('touchend', handleEnd);
                    document.body.style.overflow = '';
                };
                
                if (isTouch) {
                    document.addEventListener('touchmove', handleMove);
                    document.addEventListener('touchend', handleEnd);
                    document.body.style.overflow = 'hidden';
                } else {
                    document.addEventListener('mousemove', handleMove);
                    document.addEventListener('mouseup', handleEnd);
                }
            };
            
            item.addEventListener('mousedown', (e) => handleStart(e, false));
            item.addEventListener('touchstart', (e) => handleStart(e, true));
        });
    }
    
    // Função para inicializar marcador do mapa na revisão
    function initReviewMapMarker() {
        const mapMarker = document.getElementById('reviewMapMarker');
        const mapContainer = document.querySelector('.rev-review-4-map-container');
        const mapImage = document.querySelector('.rev-review-4-map-image');
        
        if (!mapMarker || !mapContainer || !mapImage) return;
        
        let isDragging = false;
        
        mapImage.addEventListener('click', function(e) {
            if (!mapMarker.style.display || mapMarker.style.display === 'none') {
                const rect = mapImage.getBoundingClientRect();
                const x = e.clientX - rect.left;
                const y = e.clientY - rect.top;
                
                mapMarker.style.left = (x / rect.width * 100) + '%';
                mapMarker.style.top = (y / rect.height * 100) + '%';
                mapMarker.style.display = 'block';
            }
        });
        
        mapMarker.addEventListener('mousedown', function(e) {
            isDragging = true;
            e.preventDefault();
        });
        
        document.addEventListener('mousemove', function(e) {
            if (!isDragging) return;
            const rect = mapContainer.getBoundingClientRect();
            const x = ((e.clientX - rect.left) / rect.width) * 100;
            const y = ((e.clientY - rect.top) / rect.height) * 100;
            
            mapMarker.style.left = Math.max(0, Math.min(100, x)) + '%';
            mapMarker.style.top = Math.max(0, Math.min(100, y)) + '%';
        });
        
        document.addEventListener('mouseup', function() {
            isDragging = false;
        });
    }
    
    // Função para inicializar opções de palavras na revisão
    function initReviewWordOptions() {
        const wordOptionButtons = document.querySelectorAll('.rev-review-7-word-option-btn');
        const blankSpaces = document.querySelectorAll('.rev-review-7-blank-space');
        let currentBlankIndex = 0;
        
        wordOptionButtons.forEach(btn => {
            btn.addEventListener('click', function() {
                if (this.classList.contains('used')) return;
                
                if (currentBlankIndex < blankSpaces.length) {
                    const blank = blankSpaces[currentBlankIndex];
                    blank.textContent = this.dataset.word;
                    blank.classList.add('filled');
                    this.classList.add('used');
                    currentBlankIndex++;
                }
            });
        });
    }
    
    // Inicializa os marcadores dos mapas
    initMapMarker();
    initMapMarker2();

    // Inicializa a página
    updatePage();
});

