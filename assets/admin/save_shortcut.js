export const SAVE_BAR_SUBMIT_BUTTON_SELECTOR = '.save-bar button.primary[type="submit"]';

document.addEventListener('keydown', (keyboardEvent) => {
    const isSaveCombination =
        (keyboardEvent.ctrlKey || keyboardEvent.metaKey) &&
        !keyboardEvent.altKey &&
        !keyboardEvent.shiftKey &&
        keyboardEvent.key.toLowerCase() === 's';
    if (!isSaveCombination) {
        return;
    }

    const saveButtons = document.querySelectorAll(`form ${SAVE_BAR_SUBMIT_BUTTON_SELECTOR}`);
    if (saveButtons.length !== 1) {
        return;
    }

    keyboardEvent.preventDefault();

    const saveButton = saveButtons[0];
    const formToSave = saveButton.form;
    if (keyboardEvent.repeat || formToSave.getAttribute('aria-busy') === 'true') {
        return;
    }

    formToSave.requestSubmit(saveButton);
});
