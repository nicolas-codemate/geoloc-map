import { isPlainLeftClick } from './plain_left_click.js';

const FORM_SELECTOR = 'form[data-unsaved-changes-form]';
const CONFIRMATION_DIALOG_SELECTOR = 'dialog.confirmation-dialog';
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

function dropUnsavedChanges(form) {
    const unsavedChangesMessage = form.querySelector('[data-unsaved-changes]');
    if (!unsavedChangesMessage) {
        return;
    }

    unsavedChangesMessage.hidden = true;
    form.querySelectorAll('[data-discard-changes]').forEach((discardChangesLink) => {
        discardChangesLink.hidden = true;
    });
}

function hasUnsavedChanges() {
    const unsavedChangesMessage = document.querySelector(`${FORM_SELECTOR} [data-unsaved-changes]`);
    return Boolean(unsavedChangesMessage) && !unsavedChangesMessage.hidden;
}

document.addEventListener('input', markClosestFormAsChanged);
document.addEventListener('change', markClosestFormAsChanged);

// The page that answers a sent form replaces it, be it the saved page or the login page of a lost session: showing it never asks.
// A deletion confirmed in its window removes what the page edits, so the changes of the page go with it.
document.addEventListener('turbo:submit-end', (event) => {
    if (!event.detail.success) {
        return;
    }

    const submittedForm = event.target;
    const isConfirmedDeletion = submittedForm.closest(CONFIRMATION_DIALOG_SELECTOR) !== null;
    const formsReplacedByTheAnswer = isConfirmedDeletion ? Array.from(document.querySelectorAll(FORM_SELECTOR)) : [submittedForm];
    formsReplacedByTheAnswer.forEach(dropUnsavedChanges);
});

// The label of the link already says that the changes are dropped, so leaving through it does not ask.
document.addEventListener('click', (event) => {
    const discardChangesLink = event.target.closest('[data-discard-changes]');
    const formWithChanges = discardChangesLink?.closest(FORM_SELECTOR);
    if (formWithChanges && isPlainLeftClick(event)) {
        dropUnsavedChanges(formWithChanges);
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
