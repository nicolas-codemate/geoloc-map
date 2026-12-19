import { Controller } from '@hotwired/stimulus';
import { announceFormEdited } from './form_edited_event.js';
import { SAVE_BAR_SUBMIT_BUTTON_SELECTOR } from './save_shortcut_controller.js';

const NETWORK_FAILURE_MESSAGE = 'Enregistrement impossible : vérifiez votre connexion.';

export default class extends Controller {
    static targets = ['failureSlot', 'failureMessage', 'retryButton'];

    // Hiding the slot during a new attempt drops the focus of the retry button to the body.
    wasSubmittedFromFailureSlot = false;

    prepareSubmission() {
        this.wasSubmittedFromFailureSlot = this.failureSlotTarget.contains(document.activeElement);

        this.failureSlotTarget.hidden = true;
        this.failureMessageTarget.textContent = '';
    }

    showNetworkFailure(submitEndEvent) {
        const isNetworkFailure = submitEndEvent.detail.success === false && Boolean(submitEndEvent.detail.error);
        if (!isNetworkFailure) {
            return;
        }

        this.failureMessageTarget.textContent = NETWORK_FAILURE_MESSAGE;
        this.failureSlotTarget.hidden = false;
        announceFormEdited(this.element);

        if (this.wasSubmittedFromFailureSlot) {
            this.retryButtonTarget.focus();
        }
    }

    // Turbo sends a form from its own submit listener, which skips a cancelled event.
    refuseSubmitWhileBusy(submitEvent) {
        if (this.element.getAttribute('aria-busy') !== 'true') {
            return;
        }

        submitEvent.preventDefault();
        submitEvent.stopImmediatePropagation();
    }

    retry() {
        this.element.requestSubmit(this.element.querySelector(SAVE_BAR_SUBMIT_BUTTON_SELECTOR));
    }
}
