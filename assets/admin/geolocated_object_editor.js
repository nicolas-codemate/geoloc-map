const SANDBOX_SOURCE_TYPE_VALUE = 'sandbox';
const PARAMETER_INDEX_PATTERN = /(\[queryParameters\]\[|_queryParameters_)(\d+|__parameter__)(?=\]|_|$)/g;
const INDEXED_ATTRIBUTE_NAMES = ['name', 'id', 'for', 'aria-describedby', 'aria-labelledby'];
const FIRST_FIELD_SELECTOR = 'input:not([type="hidden"]):not(:disabled)';

function findParameterList() {
    return document.querySelector('[data-query-parameter-list]');
}

function listParameters() {
    return Array.from(findParameterList().querySelectorAll(':scope > [data-query-parameter]'));
}

function rewriteIndexedAttributes(rootElement, indexPattern, newIndex) {
    const elements = [rootElement, ...rootElement.querySelectorAll('*')];

    for (const element of elements) {
        for (const attributeName of INDEXED_ATTRIBUTE_NAMES) {
            const attributeValue = element.getAttribute(attributeName);
            if (attributeValue === null) {
                continue;
            }

            const rewrittenValue = attributeValue.replace(indexPattern, `$1${newIndex}`);
            if (rewrittenValue !== attributeValue) {
                element.setAttribute(attributeName, rewrittenValue);
            }
        }
    }
}

function renumberParameters() {
    listParameters().forEach((parameterItem, parameterIndex) => {
        rewriteIndexedAttributes(parameterItem, PARAMETER_INDEX_PATTERN, parameterIndex);
    });
}

function focusFirstField(containerElement) {
    containerElement.querySelector(FIRST_FIELD_SELECTOR)?.focus();
}

function addParameter() {
    const parameterPrototype = document.querySelector('[data-query-parameter-prototype]');
    const prototypeContent = document.importNode(parameterPrototype.content, true);
    const parameterItem = prototypeContent.querySelector('[data-query-parameter]');

    findParameterList().append(parameterItem);
    renumberParameters();
    focusFirstField(parameterItem);
}

function removeParameter(parameterItem) {
    const parameters = listParameters();
    const removedParameterIndex = parameters.indexOf(parameterItem);
    const neighbourParameter = parameters[removedParameterIndex + 1] ?? parameters[removedParameterIndex - 1];

    parameterItem.remove();
    renumberParameters();

    if (neighbourParameter) {
        focusFirstField(neighbourParameter);
        return;
    }
    document.querySelector('[data-query-parameter-action="add"]').focus();
}

document.addEventListener('click', (clickEvent) => {
    const actionButton = clickEvent.target.closest('button[data-query-parameter-action]');
    if (!actionButton) {
        return;
    }

    switch (actionButton.dataset.queryParameterAction) {
        case 'add':
            addParameter();
            break;
        case 'remove':
            removeParameter(actionButton.closest('[data-query-parameter]'));
            break;
        default:
            break;
    }
});

document.addEventListener('change', (changeEvent) => {
    const changedField = changeEvent.target;
    const isSourceTypeRadioButton = changedField.matches('input[type="radio"][name$="[sourceType]"]');
    if (!isSourceTypeRadioButton) {
        return;
    }

    document.querySelector('[data-http-source-fields]').hidden = changedField.value === SANDBOX_SOURCE_TYPE_VALUE;
});
