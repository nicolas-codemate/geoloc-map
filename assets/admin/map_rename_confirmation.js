document.addEventListener('input', (inputEvent) => {
    const nameField = inputEvent.target.closest('input[data-original-map-name]');
    if (!nameField || nameField.dataset.originalMapName === '') {
        return;
    }

    const renameConfirmation = nameField.form.querySelector('[data-rename-confirmation]');
    if (renameConfirmation) {
        renameConfirmation.hidden = nameField.value === nameField.dataset.originalMapName;
    }
});
