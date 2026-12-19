import { Controller } from '@hotwired/stimulus';
import { isPlainLeftClick } from './plain_left_click.js';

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

    closeWhenOpen() {
        if (this.dialogTarget.open) {
            this.dialogTarget.close();
        }
    }

    restoreFocus() {
        this.linkThatOpenedTheDialog?.focus();
        this.linkThatOpenedTheDialog = null;
    }
}
