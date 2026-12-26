/* Script for admin/admin_program_category.php */
document.addEventListener('DOMContentLoaded', () => {
    const modalOverlay = document.getElementById('categoryModalOverlay');
    const form = document.getElementById('categoryForm');
    const formAction = document.getElementById('formAction');
    const categoryId = document.getElementById('categoryId');
    const categoryName = document.getElementById('categoryName');
    const categoryDesc = document.getElementById('categoryDescription');
    const modalTitle = document.getElementById('categoryModalTitle');
    const modalSubtitle = document.getElementById('categoryModalSubtitle');
    const submitBtn = document.getElementById('categorySubmitBtn');
    
    const csrfToken = window.PROGRAM_CATEGORY_DATA.csrfToken;

    // Open Modal for ADD
    document.getElementById('addCategoryBtn').addEventListener('click', () => {
        form.reset();
        formAction.value = 'add';
        categoryId.value = '';
        modalTitle.textContent = 'Add Category';
        modalSubtitle.textContent = 'Create a new program category';
        modalOverlay.classList.add('active');
        document.body.style.overflow = 'hidden';
        categoryName.focus();
    });

    // Open Modal for EDIT
    document.getElementById('tableBody').addEventListener('click', async (e) => {
        const editBtn = e.target.closest('.edit-btn');
        const deleteBtn = e.target.closest('.delete-btn');

        if (editBtn) {
            form.reset();
            formAction.value = 'edit';
            categoryId.value = editBtn.dataset.id;
            categoryName.value = editBtn.dataset.name;
            categoryDesc.value = editBtn.dataset.description;
            modalTitle.textContent = 'Edit Category';
            modalSubtitle.textContent = 'Update category details';
            modalOverlay.classList.add('active');
            document.body.style.overflow = 'hidden';
            categoryName.focus();
        }

        if (deleteBtn) {
            const id = deleteBtn.dataset.id;
            const name = deleteBtn.dataset.name;
            if (!await AdminWin.ask(`Delete "${name}"? You cannot get it back.`)) return;

            const formData = new FormData();
            formData.append('action', 'delete');
            formData.append('id', id);
            formData.append('csrf_token', csrfToken);

            fetch('', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(data => {
                    if (data.ok) {
                        deleteBtn.closest('tr').remove();
                        AdminWin.say('success', `${name} is deleted.`);
                    } else {
                        AdminWin.error(data.error);
                    }
                })
                .catch(() => AdminWin.error('Server error.'));
        }
    });

    // Close Modal
    const closeModal = () => {
        modalOverlay.classList.remove('active', 'visible', 'open');
        document.body.style.overflow = '';
    };

    document.getElementById('categoryModalClose').addEventListener('click', closeModal);
    document.getElementById('categoryModalCancel').addEventListener('click', closeModal);
    modalOverlay.addEventListener('click', (e) => {
        if (e.target === modalOverlay) closeModal();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && modalOverlay.classList.contains('active')) closeModal();
    });
    
    // Submit Form via AJAX
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        if (!categoryName.value.trim()) return AdminWin.error('Category name is required.');

        const formData = new FormData(form);
        formData.append('csrf_token', csrfToken); // Add CSRF token to payload

        const originalText = submitBtn.innerHTML;
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving...';

        fetch('', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.ok) {
                    AdminWin.say('success', data.message || 'The program category is saved.');
                    location.reload();
                } else {
                    AdminWin.error(data.error || 'An error occurred.');
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalText;
                }
            })
            .catch(() => {
                AdminWin.error('Server error.');
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalText;
            });
    });

    // Live Search
    document.getElementById('searchInput').addEventListener('input', function() {
        const q = this.value.toLowerCase();
        document.querySelectorAll('#tableBody tr[data-search]').forEach(row => {
            row.style.display = row.dataset.search.includes(q) ? '' : 'none';
        });
    });
});
