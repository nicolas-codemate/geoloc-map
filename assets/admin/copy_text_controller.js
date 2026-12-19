import { Controller } from '@hotwired/stimulus';

const COPIED_LABEL = 'Code copié';
const SELECTED_LABEL = 'Sélectionné : copiez avec Ctrl+C';
const LABEL_RESET_DELAY_IN_MILLISECONDS = 2000;

export default class extends Controller {
    static targets = ['source', 'button', 'label', 'field'];

    originalLabel = null;
    pendingLabelResetTimeout = null;

    disconnect() {
        window.clearTimeout(this.pendingLabelResetTimeout);
    }

    async copy() {
        const labelElement = this.hasLabelTarget ? this.labelTarget : this.buttonTarget;
        this.originalLabel ??= labelElement.textContent;

        let hasCopied = false;
        try {
            await navigator.clipboard.writeText(this.sourceTarget.value);
            hasCopied = true;
        } catch {
            // The Clipboard API is missing or refused: the code is shown and selected for a manual copy.
            if (this.hasFieldTarget) {
                this.fieldTarget.classList.remove('visually-hidden');
                this.fieldTarget.removeAttribute('aria-hidden');
            }
            this.sourceTarget.removeAttribute('tabindex');
            this.sourceTarget.focus();
            this.sourceTarget.select();
        }

        window.clearTimeout(this.pendingLabelResetTimeout);

        // The shorter success label keeps the width of the button; the longer fallback label lets it grow.
        if (!hasCopied) {
            this.buttonTarget.style.minWidth = '';
        } else if (!this.buttonTarget.style.minWidth) {
            labelElement.textContent = this.originalLabel;
            this.buttonTarget.style.minWidth = `${this.buttonTarget.offsetWidth}px`;
        }
        labelElement.textContent = hasCopied ? COPIED_LABEL : SELECTED_LABEL;

        if (hasCopied) {
            this.dispatch('copied');
        }

        this.pendingLabelResetTimeout = window.setTimeout(() => {
            labelElement.textContent = this.originalLabel;
            this.buttonTarget.style.minWidth = '';
        }, LABEL_RESET_DELAY_IN_MILLISECONDS);
    }
}
