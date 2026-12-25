import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['nameField', 'confirmation'];
    static values = { originalName: String };

    // The browser can put back the name typed before leaving the page, without firing input.
    connect() {
        if (this.nameFieldTarget.value !== this.nameFieldTarget.defaultValue) {
            this.toggle();
        }
    }

    toggle() {
        if (this.originalNameValue === '' || !this.hasConfirmationTarget) {
            return;
        }

        this.confirmationTarget.hidden = this.nameFieldTarget.value === this.originalNameValue;
    }
}
