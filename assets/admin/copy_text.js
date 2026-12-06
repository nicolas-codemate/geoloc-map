const COPIED_LABEL = 'Code copié';
const SELECTED_LABEL = 'Sélectionné : copiez avec Ctrl+C';
const LABEL_RESET_DELAY_IN_MILLISECONDS = 2000;

async function copyInputValue(copyButton) {
    const sourceInput = document.getElementById(copyButton.dataset.copyTarget);
    if (!sourceInput) {
        return;
    }

    const originalLabel = copyButton.dataset.originalLabel ?? copyButton.textContent;
    copyButton.dataset.originalLabel = originalLabel;

    sourceInput.select();

    let resultLabel = SELECTED_LABEL;
    try {
        await navigator.clipboard.writeText(sourceInput.value);
        resultLabel = COPIED_LABEL;
    } catch {
        // The Clipboard API is missing or refused: the code stays selected for a manual copy.
    }

    copyButton.textContent = resultLabel;
    window.setTimeout(() => {
        copyButton.textContent = originalLabel;
    }, LABEL_RESET_DELAY_IN_MILLISECONDS);
}

document.addEventListener('click', (clickEvent) => {
    const copyButton = clickEvent.target.closest('button[data-copy-target]');
    if (copyButton) {
        copyInputValue(copyButton);
    }
});
