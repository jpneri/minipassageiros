// Matemática Resultados - JavaScript

document.addEventListener('DOMContentLoaded', function() {
    // Tabs Navigation
    const tabButtons = document.querySelectorAll('.tab-button');
    const tabContents = document.querySelectorAll('.tab-content');

    tabButtons.forEach(button => {
        button.addEventListener('click', function() {
            const targetTab = this.getAttribute('data-tab');

            // Remove active class from all buttons
            tabButtons.forEach(btn => btn.classList.remove('active'));
            // Add active class to clicked button
            this.classList.add('active');

            // Hide all tab contents
            tabContents.forEach(content => {
                content.style.display = 'none';
            });

            // Show target tab content
            const targetContent = document.getElementById(`tab-${targetTab}`);
            if (targetContent) {
                targetContent.style.display = 'block';
            }
        });
    });

    // List item selection
    const listItems = document.querySelectorAll('.disciplina-resultados-list-item');
    
    listItems.forEach(item => {
        item.addEventListener('click', function() {
            // Remove active class from all items
            listItems.forEach(li => li.classList.remove('active'));
            // Add active class to clicked item
            this.classList.add('active');
        });
    });

    // Filter remove buttons
    const filterRemoveButtons = document.querySelectorAll('.disciplina-filter-remove');
    
    filterRemoveButtons.forEach(button => {
        button.addEventListener('click', function(e) {
            e.stopPropagation();
            const filterTag = this.closest('.disciplina-filter-tag');
            if (filterTag) {
                filterTag.remove();
            }
        });
    });

    // Clear filters button
    const btnClear = document.querySelector('.disciplina-btn-clear');
    
    if (btnClear) {
        btnClear.addEventListener('click', function() {
            const filterTags = document.querySelectorAll('.disciplina-filter-tag');
            filterTags.forEach(tag => tag.remove());
        });
    }
});

