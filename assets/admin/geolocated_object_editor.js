import {
    cloneFromPrototype,
    focusFirstField,
    removeItemAndFocusNeighbour,
    rewriteIndexedAttributes,
} from './indexed_collection.js';
import { announceFormEdited } from './form_edited_event.js';

const SANDBOX_SOURCE_TYPE_VALUE = 'sandbox';
const PARAMETER_INDEX_PATTERN = /(\[queryParameters\]\[|_queryParameters_)(\d+|__parameter__)(?=\]|_|$)/g;

function findParameterList() {
    return document.querySelector('[data-query-parameter-list]');
}

function listParameters() {
    return Array.from(findParameterList().querySelectorAll(':scope > [data-query-parameter]'));
}

function renumberParameters() {
    listParameters().forEach((parameterItem, parameterIndex) => {
        rewriteIndexedAttributes(parameterItem, PARAMETER_INDEX_PATTERN, parameterIndex);
    });
}

function addParameter() {
    const parameterPrototype = document.querySelector('[data-query-parameter-prototype]');
    const parameterItem = cloneFromPrototype(parameterPrototype, '[data-query-parameter]');

    findParameterList().append(parameterItem);
    renumberParameters();
    focusFirstField(parameterItem);
}

function removeParameter(parameterItem) {
    removeItemAndFocusNeighbour(
        parameterItem,
        listParameters(),
        renumberParameters,
        document.querySelector('[data-query-parameter-action="add"]'),
    );
}

document.addEventListener('click', (clickEvent) => {
    const actionButton = clickEvent.target.closest('button[data-query-parameter-action]');
    if (!actionButton) {
        return;
    }

    const form = actionButton.form;

    switch (actionButton.dataset.queryParameterAction) {
        case 'add':
            addParameter();
            break;
        case 'remove':
            removeParameter(actionButton.closest('[data-query-parameter]'));
            break;
    }

    announceFormEdited(form);
});

document.addEventListener('change', (changeEvent) => {
    const changedField = changeEvent.target;
    const isSourceTypeRadioButton = changedField.matches('input[type="radio"][name$="[sourceType]"]');
    if (!isSourceTypeRadioButton) {
        return;
    }

    document.querySelectorAll('[data-http-source-fields]').forEach((httpSourceSection) => {
        httpSourceSection.hidden = changedField.value === SANDBOX_SOURCE_TYPE_VALUE;
    });
});
