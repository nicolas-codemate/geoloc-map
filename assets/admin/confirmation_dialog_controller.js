import { Controller } from '@hotwired/stimulus';
import { isPlainLeftClick } from './plain_left_click.js';
import { isSaveCombination } from './save_combination.js';

export default class extends Controller {
    static targets = ['dialog', 'closeButton'];

    linkThatOpenedTheDialog = null;

    open(clickEvent) {
        if (!isPlainLeftClick(clickEvent)) {
            return;
        }

        clickEvent.preventDefault();
        this.linkThatOpenedTheDialog = clickEvent.currentTarget;
        this.dialogTarget.showModal();
        if (this.hasCloseButtonTarget) {
            this.closeButtonTarget.focus();
        }
    }

    close() {
        this.dialogTarget.close();
    }

    // Without this, the page would save the form behind the window, or the browser would open its own save window.
    swallowSaveShortcut(keyboardEvent) {
        if (!isSaveCombination(keyboardEvent) || !this.dialogTarget.open) {
            return;
        }

        keyboardEvent.preventDefault();
        keyboardEvent.stopImmediatePropagation();
    }

    restoreFocus() {
        this.linkThatOpenedTheDialog?.focus();
        this.linkThatOpenedTheDialog = null;
    }
}
