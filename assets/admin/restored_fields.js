function isRestoredWithAnotherValue(field) {
    switch (field.type) {
        case 'checkbox':
            return field.checked !== field.defaultChecked;
        case 'radio':
            // A browser never fires change on the radio that gets unchecked: only the newly checked one counts.
            return field.checked && !field.defaultChecked;
        case 'select-one':
        case 'select-multiple':
            return Array.from(field.options).some((option) => option.selected !== option.defaultSelected);
    }

    return field.value !== field.defaultValue;
}

// The browser puts back the values typed before leaving the page without firing input or change.
export function listFieldsRestoredWithAnotherValue(form) {
    return Array.from(form.elements).filter((field) => field.name !== '' && isRestoredWithAnotherValue(field));
}
