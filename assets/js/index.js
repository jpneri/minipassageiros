// Página Index - Mini Passageiros

document.addEventListener('DOMContentLoaded', function() {
    // Botão "inicia a tua jornada"
    const startJourneyBtn = document.getElementById('startJourneyBtn');
    
    if (startJourneyBtn) {
        startJourneyBtn.addEventListener('click', function() {
            // Redirecionar para a página de login
            if (window.mpNavigate) window.mpNavigate('/');
            else window.location.href = '/';
        });
    }

    // Adicionar interatividade aos cards
    const featureCards = document.querySelectorAll('.feature-card');
    
    featureCards.forEach(card => {
        card.addEventListener('click', function() {
            // Adicionar efeito visual ao clicar
            card.style.transform = 'scale(0.98)';
            
            setTimeout(() => {
                card.style.transform = '';
            }, 150);
            
            // Adicionar lógica para navegar para páginas específicas
            // Por exemplo, identificar qual card foi clicado e redirecionar
            const cardTitle = this.querySelector('.card-title').textContent;
            console.log('Card clicado:', cardTitle);
            
            // Exemplo de navegação (descomente quando as páginas estiverem prontas):
            // if (cardTitle.includes('Quiz')) {
            //     window.location.href = 'quiz.html';
            // }
        });
    });
});

