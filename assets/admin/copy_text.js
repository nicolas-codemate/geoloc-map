const COPIED_LABEL = 'Code copié';
const SELECTED_LABEL = 'Sélectionné : copiez avec Ctrl+C';
const COPY_ANNOUNCEMENT = "Code d'intégration copié";
const LABEL_RESET_DELAY_IN_MILLISECONDS = 2000;

const pendingLabelResetTimeoutByCopyButton = new WeakMap();
let pendingAnnouncementResetTimeout = null;

function findCopyAnnouncementElement() {
    return document.querySelector('[data-copy-announcement]');
}

async function copyInputValue(copyButton) {
    const sourceInput = document.getElementById(copyButton.dataset.copyTarget);
    if (!sourceInput) {
        return;
    }

    const labelElement = copyButton.querySelector('[data-copy-label]') ?? copyButton;
    const originalLabel = copyButton.dataset.originalLabel ?? labelElement.textContent;
    copyButton.dataset.originalLabel = originalLabel;

    let resultLabel = SELECTED_LABEL;
    let hasCopied = false;
    try {
        await navigator.clipboard.writeText(sourceInput.value);
        resultLabel = COPIED_LABEL;
        hasCopied = true;
    } catch {
        // The Clipboard API is missing or refused: the code is shown and selected for a manual copy.
        const embedCodeField = sourceInput.closest('[data-embed-code-field]');
        embedCodeField?.classList.remove('visually-hidden');
        embedCodeField?.removeAttribute('aria-hidden');
        sourceInput.removeAttribute('tabindex');
        sourceInput.focus();
        sourceInput.select();
    }

    window.clearTimeout(pendingLabelResetTimeoutByCopyButton.get(copyButton));

    // The shorter success label keeps the width of the button; the longer fallback label lets it grow.
    if (!hasCopied) {
        copyButton.style.minWidth = '';
    } else if (!copyButton.style.minWidth) {
        labelElement.textContent = originalLabel;
        copyButton.style.minWidth = `${copyButton.offsetWidth}px`;
    }
    labelElement.textContent = resultLabel;

    const copyAnnouncementElement = findCopyAnnouncementElement();
    if (copyAnnouncementElement) {
        window.clearTimeout(pendingAnnouncementResetTimeout);
        copyAnnouncementElement.textContent = '';
        if (hasCopied) {
            copyAnnouncementElement.textContent = COPY_ANNOUNCEMENT;
            pendingAnnouncementResetTimeout = window.setTimeout(() => {
                copyAnnouncementElement.textContent = '';
            }, LABEL_RESET_DELAY_IN_MILLISECONDS);
        }
    }

    pendingLabelResetTimeoutByCopyButton.set(copyButton, window.setTimeout(() => {
        pendingLabelResetTimeoutByCopyButton.delete(copyButton);
        labelElement.textContent = originalLabel;
        copyButton.style.minWidth = '';
    }, LABEL_RESET_DELAY_IN_MILLISECONDS));
}

document.addEventListener('click', (clickEvent) => {
    const copyButton = clickEvent.target.closest('button[data-copy-target]');
    if (copyButton) {
        copyInputValue(copyButton);
    }
});
