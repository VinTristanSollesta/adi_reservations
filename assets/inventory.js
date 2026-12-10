(() => {
    function setEditState(row, open) {
        const editButton = row.querySelector('[data-inventory-edit]');
        const editForm = row.querySelector('.inventory-edit-form');
        editForm.hidden = !open;
        editButton.setAttribute('aria-expanded', String(open));
        if (open) {
            editForm.querySelector('input[name="label"]').focus();
        } else {
            editButton.focus();
        }
    }

    document.querySelectorAll('[data-inventory-edit]').forEach((button) => {
        button.addEventListener('click', () => {
            setEditState(button.closest('.inventory-row'), true);
        });
    });

    document.querySelectorAll('[data-inventory-cancel]').forEach((button) => {
        button.addEventListener('click', () => {
            setEditState(button.closest('.inventory-row'), false);
        });
    });
})();
