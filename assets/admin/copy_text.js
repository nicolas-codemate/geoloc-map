const COPIED_LABEL = 'Code copié';
const SELECTED_LABEL = 'Sélectionné : copiez avec Ctrl+C';
const LABEL_RESET_DELAY_IN_MILLISECONDS = 2000;

async function copyInputValue(copyButton) {
    const sourceInput = document.getElementById(copyButton.dataset.copyTarget);
    if (!sourceInput) {
        return;
    }

    const labelElement = copyButton.querySelector('[data-copy-label]') ?? copyButton;
    const originalLabel = copyButton.dataset.originalLabel ?? labelElement.textContent;
    copyButton.dataset.originalLabel = originalLabel;

    let resultLabel = SELECTED_LABEL;
    try {
        await navigator.clipboard.writeText(sourceInput.value);
        resultLabel = COPIED_LABEL;
    } catch {
        // The Clipboard API is missing or refused: the code is shown and selected for a manual copy.
        const embedCodeField = sourceInput.closest('[data-embed-code-field]');
        embedCodeField?.classList.remove('visually-hidden');
        embedCodeField?.removeAttribute('aria-hidden');
        sourceInput.removeAttribute('tabindex');
        sourceInput.focus();
        sourceInput.select();
    }

    labelElement.textContent = resultLabel;
    window.setTimeout(() => {
        labelElement.textContent = originalLabel;
    }, LABEL_RESET_DELAY_IN_MILLISECONDS);
}

document.addEventListener('click', (clickEvent) => {
    const copyButton = clickEvent.target.closest('button[data-copy-target]');
    if (copyButton) {
        copyInputValue(copyButton);
    }
});
