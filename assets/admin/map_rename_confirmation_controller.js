import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['confirmation'];
    static values = { originalName: String };

    toggle(inputEvent) {
        if (this.originalNameValue === '' || !this.hasConfirmationTarget) {
            return;
        }

        this.confirmationTarget.hidden = inputEvent.target.value === this.originalNameValue;
    }
}
