// Página Atividades - Sistema de Abas
document.addEventListener('DOMContentLoaded', function() {
    const tabButtons = document.querySelectorAll('.tab-button');
    
    // Mapeamento de abas para classes de seção
    const tabSections = {
        'todas': ['section-em-andamento', 'section-ano-letivo', 'section-percursos-professores', 'section-atribuidas', 'section-recomendadas', 'section-favoritas'],
        'meu-ano': ['section-ano-letivo', 'section-percursos-professores'],
        'recomendadas': ['section-recomendadas'],
        'atribuidas': ['section-atribuidas'],
        'favoritas': ['section-favoritas'],
        'em-andamento': ['section-em-andamento']
    };
    
    // Função para alternar entre as abas
    function switchTab(tabName) {
        // Remove active de todos os botões
        tabButtons.forEach(btn => {
            btn.classList.remove('active');
        });
        
        // Ativa o botão clicado
        const activeButton = document.querySelector(`[data-tab="${tabName}"]`);
        if (activeButton) {
            activeButton.classList.add('active');
        }
        
        // Sempre mostra a aba "Todas" (que contém todo o conteúdo)
        const todasTab = document.getElementById('tab-todas');
        if (todasTab) {
            todasTab.style.display = 'block';
            
            // Esconde todas as seções primeiro
            document.querySelectorAll('.section-em-andamento, .section-ano-letivo, .section-percursos-professores, .section-atribuidas, .section-recomendadas, .section-favoritas').forEach(section => {
                section.style.display = 'none';
            });
            
            // Mostra apenas as seções correspondentes à aba clicada
            const sectionsToShow = tabSections[tabName] || [];
            sectionsToShow.forEach(sectionClass => {
                document.querySelectorAll(`.${sectionClass}`).forEach(section => {
                    section.style.display = 'block';
                });
            });
        }
        
        // Esconde as outras abas (que estão vazias agora)
        document.querySelectorAll('.tab-content').forEach(content => {
            if (content.id !== 'tab-todas') {
                content.style.display = 'none';
            }
        });
    }
    
    // Adiciona event listeners aos botões
    tabButtons.forEach(button => {
        button.addEventListener('click', function() {
            const tabName = this.getAttribute('data-tab');
            if (tabName) {
                switchTab(tabName);
            }
        });
    });
    
    // Abre a aba certa (ex.: link das notificações #section-ano-letivo)
    if (typeof window.location.hash === 'string' && window.location.hash.toLowerCase() === '#section-ano-letivo') {
        const btnMeuAno = document.querySelector('.tab-button[data-tab="meu-ano"]');
        if (btnMeuAno) {
            switchTab('meu-ano');
            window.requestAnimationFrame(function() {
                const el = document.getElementById('section-ano-letivo');
                if (el && typeof el.scrollIntoView === 'function') {
                    el.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            });
        } else {
            switchTab('todas');
        }
    } else {
        switchTab('todas');
    }
});

// Funcionalidade do botão "Na minha lista"
document.addEventListener('DOMContentLoaded', function() {
    const listButtons = document.querySelectorAll('.teacher-list-button');
    
    listButtons.forEach(button => {
        button.addEventListener('click', function() {
            const isSelected = this.classList.contains('selected');
            const icon = this.querySelector('i');
            
            if (isSelected) {
                // Deselecionar: troca check por coração outline
                this.classList.remove('selected');
                icon.className = 'far fa-heart';
                this.setAttribute('data-selected', 'false');
            } else {
                // Selecionar: troca coração por check
                this.classList.add('selected');
                icon.className = 'fas fa-check';
                this.setAttribute('data-selected', 'true');
            }
        });
    });
});
