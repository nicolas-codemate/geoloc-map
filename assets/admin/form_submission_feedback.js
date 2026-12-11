import { markFormAsChanged } from './unsaved_changes.js';

const NETWORK_FAILURE_MESSAGE = 'Enregistrement impossible : vérifiez votre connexion.';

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
}

document.addEventListener('turbo:submit-start', (event) => {
    hideSubmissionFailure(event.target);
});

document.addEventListener('turbo:submit-end', (event) => {
    const isNetworkFailure = event.detail.success === false && Boolean(event.detail.error);
    if (isNetworkFailure) {
        showSubmissionFailure(event.target);
    }
});

document.addEventListener('click', (event) => {
    const retryButton = event.target.closest('[data-submission-retry]');
    if (retryButton) {
        retryButton.closest('form').requestSubmit();
    }
});
