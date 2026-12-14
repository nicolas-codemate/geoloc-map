import { SAVE_BAR_SUBMIT_BUTTON_SELECTOR } from './save_shortcut.js';
import { markFormAsChanged } from './unsaved_changes.js';

const NETWORK_FAILURE_MESSAGE = 'Enregistrement impossible : vérifiez votre connexion.';

// Hiding the slot during a new attempt drops the focus of the retry button to the body.
const formsSubmittedFromTheFailureSlot = new WeakSet();

function hideSubmissionFailure(form) {
    const failureSlot = form.querySelector('[data-submission-failure]');
    if (!failureSlot) {
        return;
    }

    failureSlot.hidden = true;
    failureSlot.querySelector('[data-submission-failure-message]').textContent = '';
}

function showSubmissionFailure(form) {
    const failureSlot = form.querySelector('[data-submission-failure]');
    if (!failureSlot) {
        return;
    }

    failureSlot.querySelector('[data-submission-failure-message]').textContent = NETWORK_FAILURE_MESSAGE;
    failureSlot.hidden = false;
    markFormAsChanged(form);

    if (formsSubmittedFromTheFailureSlot.has(form)) {
        failureSlot.querySelector('[data-submission-retry]').focus();
    }
}

document.addEventListener('turbo:submit-start', (event) => {
    const form = event.target;
    const failureSlot = form.querySelector('[data-submission-failure]');
    if (failureSlot?.contains(document.activeElement)) {
        formsSubmittedFromTheFailureSlot.add(form);
    } else {
        formsSubmittedFromTheFailureSlot.delete(form);
    }

    hideSubmissionFailure(form);
});

document.addEventListener('turbo:submit-end', (event) => {
    const isNetworkFailure = event.detail.success === false && Boolean(event.detail.error);
    if (isNetworkFailure) {
        showSubmissionFailure(event.target);
    }
});

// Turbo sends a form from its own submit listener, which skips a cancelled event.
document.addEventListener(
    'submit',
    (submitEvent) => {
        if (submitEvent.target.getAttribute('aria-busy') !== 'true') {
            return;
        }

        submitEvent.preventDefault();
        submitEvent.stopImmediatePropagation();
    },
    true,
);

document.addEventListener('click', (event) => {
    const retryButton = event.target.closest('[data-submission-retry]');
    if (retryButton) {
        const form = retryButton.closest('form');
        form.requestSubmit(form.querySelector(SAVE_BAR_SUBMIT_BUTTON_SELECTOR));
    }
});
