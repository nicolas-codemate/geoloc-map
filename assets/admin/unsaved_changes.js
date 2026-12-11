const FORM_SELECTOR = 'form[data-unsaved-changes-form]';
const LEAVE_CONFIRMATION_QUESTION = 'Quitter sans enregistrer ?';

// A successful save and the redirect to the login page are Turbo visits: they must never ask.
let isTrackedFormSubmitting = false;

export function markFormAsChanged(form) {
    const unsavedChangesMessage = form?.querySelector('[data-unsaved-changes]');
    if (!unsavedChangesMessage) {
        return;
    }

    unsavedChangesMessage.hidden = false;
    document.querySelectorAll('[data-flash-type="success"]').forEach((successFlash) => {
        successFlash.hidden = true;
    });
}

function markClosestFormAsChanged(event) {
    markFormAsChanged(event.target.closest(FORM_SELECTOR));
}

function hasUnsavedChanges() {
    const unsavedChangesMessage = document.querySelector(`${FORM_SELECTOR} [data-unsaved-changes]`);
    return Boolean(unsavedChangesMessage) && !unsavedChangesMessage.hidden;
}

function shouldAskBeforeLeaving() {
    return hasUnsavedChanges() && !isTrackedFormSubmitting;
}

document.addEventListener('input', markClosestFormAsChanged);
document.addEventListener('change', markClosestFormAsChanged);

document.addEventListener('turbo:submit-start', (event) => {
    if (event.target.matches(FORM_SELECTOR)) {
        isTrackedFormSubmitting = true;
    }
});

document.addEventListener('turbo:submit-end', (event) => {
    if (!event.detail.success) {
        isTrackedFormSubmitting = false;
    }
});

document.addEventListener('turbo:load', () => {
    isTrackedFormSubmitting = false;
});

document.addEventListener('turbo:before-visit', (event) => {
    if (shouldAskBeforeLeaving() && !window.confirm(LEAVE_CONFIRMATION_QUESTION)) {
        event.preventDefault();
    }
});

window.addEventListener('beforeunload', (event) => {
    if (shouldAskBeforeLeaving()) {
        event.preventDefault();
        event.returnValue = '';
    }
});
