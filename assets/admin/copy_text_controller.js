import { Controller } from '@hotwired/stimulus';

const COPIED_LABEL = 'Code copié';
const SELECTED_LABEL = 'Sélectionné : copiez avec Ctrl+C';
const LABEL_RESET_DELAY_IN_MILLISECONDS = 2000;
const COPY_ANNOUNCEMENT = "Code d'intégration copié";
const ANNOUNCEMENT_DURATION_IN_MILLISECONDS = 2000;

export default class extends Controller {
    static targets = ['source', 'button', 'label', 'field', 'announcement'];

    static values = {
        copiedLabel: { type: String, default: COPIED_LABEL },
        selectedLabel: { type: String, default: SELECTED_LABEL },
        announcement: { type: String, default: COPY_ANNOUNCEMENT },
    };

    originalLabel = null;
    pendingLabelResetTimeout = null;
    pendingAnnouncementResetTimeout = null;

    disconnect() {
        window.clearTimeout(this.pendingLabelResetTimeout);
        window.clearTimeout(this.pendingAnnouncementResetTimeout);
    }

    async copy() {
        this.originalLabel ??= this.labelTarget.textContent;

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
            this.labelTarget.textContent = this.originalLabel;
            this.buttonTarget.style.minWidth = `${this.buttonTarget.offsetWidth}px`;
        }
        this.labelTarget.textContent = hasCopied ? this.copiedLabelValue : this.selectedLabelValue;

        if (hasCopied) {
            this.announceCopy();
        }

        this.pendingLabelResetTimeout = window.setTimeout(() => {
            this.labelTarget.textContent = this.originalLabel;
            this.buttonTarget.style.minWidth = '';
        }, LABEL_RESET_DELAY_IN_MILLISECONDS);
    }

    announceCopy() {
        window.clearTimeout(this.pendingAnnouncementResetTimeout);
        this.announcementTarget.textContent = this.announcementValue;
        this.pendingAnnouncementResetTimeout = window.setTimeout(() => {
            this.announcementTarget.textContent = '';
        }, ANNOUNCEMENT_DURATION_IN_MILLISECONDS);
    }
}
