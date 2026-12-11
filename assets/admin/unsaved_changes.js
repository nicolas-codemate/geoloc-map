const FORM_SELECTOR = 'form[data-unsaved-changes-form]';

export function markFormAsChanged(form) {
    const unsavedChangesMessage = form?.querySelector('[data-unsaved-changes]');
    if (unsavedChangesMessage) {
        unsavedChangesMessage.hidden = false;
    }
}

function markClosestFormAsChanged(event) {
    markFormAsChanged(event.target.closest(FORM_SELECTOR));
}

document.addEventListener('input', markClosestFormAsChanged);
document.addEventListener('change', markClosestFormAsChanged);
