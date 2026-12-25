import { Controller } from '@hotwired/stimulus';
import { isPlainLeftClick } from './plain_left_click.js';
import { listFieldsRestoredWithAnotherValue } from './restored_fields.js';

const LEAVE_CONFIRMATION_QUESTION = 'Quitter sans enregistrer ?';

export default class extends Controller {
    static targets = ['message', 'discardLink'];

    connect() {
        this.replayRestoredValues();
    }

    markEdited() {
        if (!this.messageTarget.hidden) {
            return;
        }

        this.showUnsavedChanges(true);
        this.dispatch('changed');
    }

    // The page that answers a sent form replaces the whole page, be it the saved page, the login page of a lost session or the list
    // after a deletion confirmed in its window: showing it never asks.
    clearAfterSubmit(submitEndEvent) {
        if (submitEndEvent.detail.success) {
            this.showUnsavedChanges(false);
        }
    }

    // The label of the link already says that the changes are dropped, so leaving through it does not ask.
    discard(clickEvent) {
        if (isPlainLeftClick(clickEvent)) {
            this.showUnsavedChanges(false);
        }
    }

    confirmLeaving(visitEvent) {
        if (this.hasUnsavedChanges() && !window.confirm(LEAVE_CONFIRMATION_QUESTION)) {
            visitEvent.preventDefault();
        }
    }

    warnBeforeUnload(unloadEvent) {
        if (this.hasUnsavedChanges()) {
            unloadEvent.preventDefault();
            unloadEvent.returnValue = '';
        }
    }

    // The browser puts back the values typed before leaving the page without firing input or change. The script can load after
    // the page was shown, hence the call from connect() as well as from pageshow.
    replayRestoredValues() {
        listFieldsRestoredWithAnotherValue(this.element).forEach((restoredField) => {
            restoredField.dispatchEvent(new Event('input', { bubbles: true }));
            restoredField.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }

    hasUnsavedChanges() {
        return !this.messageTarget.hidden;
    }

    showUnsavedChanges(isShown) {
        this.messageTarget.hidden = !isShown;
        this.discardLinkTargets.forEach((discardLink) => {
            discardLink.hidden = !isShown;
        });
    }
}
