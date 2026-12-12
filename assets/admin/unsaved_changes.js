const FORM_SELECTOR = 'form[data-unsaved-changes-form]';
const LEAVE_CONFIRMATION_QUESTION = 'Quitter sans enregistrer ?';

export function markFormAsChanged(form) {
    const unsavedChangesMessage = form?.querySelector('[data-unsaved-changes]');
    if (!unsavedChangesMessage || !unsavedChangesMessage.hidden) {
        return;
    }

    unsavedChangesMessage.hidden = false;
    form.querySelectorAll('[data-discard-changes]').forEach((discardChangesLink) => {
        discardChangesLink.hidden = false;
    });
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

document.addEventListener('input', markClosestFormAsChanged);
document.addEventListener('change', markClosestFormAsChanged);

// The page that answers a sent form replaces it, be it the saved page or the login page of a lost session: showing it never asks.
document.addEventListener('turbo:submit-end', (event) => {
    const unsavedChangesMessage = event.target.querySelector('[data-unsaved-changes]');
    if (event.detail.success && unsavedChangesMessage) {
        unsavedChangesMessage.hidden = true;
        event.target.querySelectorAll('[data-discard-changes]').forEach((discardChangesLink) => {
            discardChangesLink.hidden = true;
        });
    }
});

// The label of the link already says that the changes are dropped, so leaving through it does not ask.
document.addEventListener('click', (event) => {
    const discardChangesLink = event.target.closest('[data-discard-changes]');
    const unsavedChangesMessage = discardChangesLink?.closest(FORM_SELECTOR)?.querySelector('[data-unsaved-changes]');
    if (unsavedChangesMessage) {
        unsavedChangesMessage.hidden = true;
    }
});

document.addEventListener('turbo:before-visit', (event) => {
    if (hasUnsavedChanges() && !window.confirm(LEAVE_CONFIRMATION_QUESTION)) {
        event.preventDefault();
    }
});

window.addEventListener('beforeunload', (event) => {
    if (hasUnsavedChanges()) {
        event.preventDefault();
        event.returnValue = '';
    }
});
