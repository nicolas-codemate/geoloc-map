export const FORM_EDITED_EVENT = 'admin:form-edited';

export function announceFormEdited(element) {
    element.dispatchEvent(new CustomEvent(FORM_EDITED_EVENT, { bubbles: true }));
}
