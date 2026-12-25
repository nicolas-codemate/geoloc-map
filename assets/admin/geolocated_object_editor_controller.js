import { Controller } from '@hotwired/stimulus';
import {
    cloneFromPrototype,
    focusFirstField,
    removeItemAndFocusNeighbour,
    rewriteIndexedAttributes,
} from './indexed_collection.js';
import { announceFormEdited } from './form_edited_event.js';

const PARAMETER_INDEX_PATTERN = /(\[queryParameters\]\[|_queryParameters_)(\d+|__parameter__)(?=\]|_|$)/g;
const CHECKED_SOURCE_TYPE_SELECTOR = 'input[type="radio"][name$="[sourceType]"]:checked';

export default class extends Controller {
    static values = {
        sandboxSourceType: String,
    };

    // The browser can put back the source type chosen before leaving the page, without firing change.
    connect() {
        const checkedSourceTypeRadioButton = this.element.querySelector(CHECKED_SOURCE_TYPE_SELECTOR);
        if (checkedSourceTypeRadioButton) {
            this.showFieldsOfSourceType(checkedSourceTypeRadioButton.value);
        }
    }

    get parameterList() {
        return this.element.querySelector('[data-query-parameter-list]');
    }

    get formElement() {
        return this.element.closest('form');
    }

    listParameters() {
        return Array.from(this.parameterList.querySelectorAll(':scope > [data-query-parameter]'));
    }

    renumberParameters() {
        this.listParameters().forEach((parameterItem, parameterIndex) => {
            rewriteIndexedAttributes(parameterItem, PARAMETER_INDEX_PATTERN, parameterIndex);
        });
    }

    addParameter() {
        const parameterPrototype = this.element.querySelector('[data-query-parameter-prototype]');
        const parameterItem = cloneFromPrototype(parameterPrototype, '[data-query-parameter]');

        this.parameterList.append(parameterItem);
        this.renumberParameters();
        focusFirstField(parameterItem);
        announceFormEdited(this.formElement);
    }

    removeParameter(clickEvent) {
        const parameterItem = clickEvent.currentTarget.closest('[data-query-parameter]');

        removeItemAndFocusNeighbour(
            parameterItem,
            this.listParameters(),
            () => this.renumberParameters(),
            this.element.querySelector('[data-query-parameter-action="add"]'),
        );
        announceFormEdited(this.formElement);
    }

    showSourceFields(changeEvent) {
        this.showFieldsOfSourceType(changeEvent.target.value);
    }

    showFieldsOfSourceType(sourceType) {
        const isSandboxSelected = sourceType === this.sandboxSourceTypeValue;

        this.element.querySelectorAll('[data-http-source-fields]').forEach((httpSourceSection) => {
            httpSourceSection.hidden = isSandboxSelected;
        });
    }
}
