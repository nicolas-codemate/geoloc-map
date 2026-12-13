import { isPlainLeftClick } from './plain_left_click.js';

const FORM_SELECTOR = 'form[data-unsaved-changes-form]';
const LEAVE_CONFIRMATION_QUESTION = 'Quitter sans enregistrer ?';

function setUnsavedChangesShown(form, isShown) {
    const unsavedChangesMessage = form.querySelector('[data-unsaved-changes]');
    if (!unsavedChangesMessage) {
        return;
    }

    unsavedChangesMessage.hidden = !isShown;
    form.querySelectorAll('[data-discard-changes]').forEach((discardChangesLink) => {
        discardChangesLink.hidden = !isShown;
    });
}

export function markFormAsChanged(form) {
    const unsavedChangesMessage = form?.querySelector('[data-unsaved-changes]');
    if (!unsavedChangesMessage || !unsavedChangesMessage.hidden) {
        return;
    }

    setUnsavedChangesShown(form, true);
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

function isRestoredWithAnotherValue(field) {
    switch (field.type) {
        case 'checkbox':
            return field.checked !== field.defaultChecked;
        case 'radio':
            // A browser never fires change on the radio that gets unchecked: only the newly checked one counts.
            return field.checked && !field.defaultChecked;
        case 'text':
        case 'textarea':
        case 'search':
        case 'url':
        case 'email':
        case 'number':
        case 'tel':
        case 'password':
            return field.value !== field.defaultValue;
        case 'hidden':
        case 'submit':
        case 'button':
        case 'reset':
        case 'image':
        case 'file':
        case 'select-one':
        case 'select-multiple':
        case 'fieldset':
        case 'object':
        case 'output':
            return false;
    }

    return false;
}

function replayRestoredValuesAsEdits(form) {
    Array.from(form.elements)
        .filter((field) => field.name !== '' && isRestoredWithAnotherValue(field))
        .forEach((restoredField) => {
            restoredField.dispatchEvent(new Event('input', { bubbles: true }));
            restoredField.dispatchEvent(new Event('change', { bubbles: true }));
        });
}

document.addEventListener('input', markClosestFormAsChanged);
document.addEventListener('change', markClosestFormAsChanged);

// The page that answers a sent form replaces the whole page, be it the saved page, the login page of a lost session or the list
// after a deletion confirmed in its window: showing it never asks.
document.addEventListener('turbo:submit-end', (event) => {
    if (!event.detail.success) {
        return;
    }

    document.querySelectorAll(FORM_SELECTOR).forEach((replacedForm) => {
        setUnsavedChangesShown(replacedForm, false);
    });
});

// The label of the link already says that the changes are dropped, so leaving through it does not ask.
document.addEventListener('click', (event) => {
    const discardChangesLink = event.target.closest('[data-discard-changes]');
    const formWithChanges = discardChangesLink?.closest(FORM_SELECTOR);
    if (formWithChanges && isPlainLeftClick(event)) {
        setUnsavedChangesShown(formWithChanges, false);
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

// The browser puts back the values typed before leaving the page without firing input or change.
window.addEventListener('pageshow', () => {
    document.querySelectorAll(FORM_SELECTOR).forEach(replayRestoredValuesAsEdits);
});
