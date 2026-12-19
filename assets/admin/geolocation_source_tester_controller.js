import { Controller } from '@hotwired/stimulus';

const RUNNING_LABEL = 'Test en cours…';
const NETWORK_ERROR_MESSAGE = "Le test n'a pas pu être lancé. Réessayez.";
const RESULT_FRAGMENT_MARKER_HEADER = 'X-Geolocation-Source-Test-Fragment';
const MARKED_INVALID_ATTRIBUTE = 'data-source-test-marked-invalid';
const ERROR_ID_PREFIX = 'geolocation-source-test-error-';

function describeUnexpectedStatus(status) {
    return `Le test n'a pas pu aboutir (statut ${status}). Rechargez la page.`;
}

function showAlertMessage(resultRegion, message) {
    const alertElement = document.createElement('div');
    alertElement.setAttribute('role', 'alert');
    alertElement.textContent = message;
    resultRegion.replaceChildren(alertElement);
}

function removeSourceTestErrorIdsFromDescription(field) {
    const remainingIds = (field.getAttribute('aria-describedby') ?? '')
        .split(/\s+/)
        .filter((describedById) => describedById !== '' && !describedById.startsWith(ERROR_ID_PREFIX));

    if (remainingIds.length === 0) {
        field.removeAttribute('aria-describedby');
        return;
    }

    field.setAttribute('aria-describedby', remainingIds.join(' '));
}

export default class extends Controller {
    static targets = ['testButton', 'result'];

    clearPreviousResult() {
        this.resultTarget.replaceChildren();

        for (const markedField of this.element.querySelectorAll(`[${MARKED_INVALID_ATTRIBUTE}]`)) {
            markedField.removeAttribute('aria-invalid');
            markedField.removeAttribute(MARKED_INVALID_ATTRIBUTE);
        }

        for (const describedField of this.element.querySelectorAll(`[aria-describedby*="${ERROR_ID_PREFIX}"]`)) {
            removeSourceTestErrorIdsFromDescription(describedField);
        }
    }

    markRefusedFields() {
        for (const errorParagraph of this.resultTarget.querySelectorAll('[data-source-test-field-id]')) {
            const field = this.element.querySelector(`#${CSS.escape(errorParagraph.dataset.sourceTestFieldId)}`);
            if (!field) {
                continue;
            }

            if (field.getAttribute('aria-invalid') !== 'true') {
                field.setAttribute('aria-invalid', 'true');
                field.setAttribute(MARKED_INVALID_ATTRIBUTE, '');
            }

            const describedByIds = (field.getAttribute('aria-describedby') ?? '').split(/\s+/).filter((describedById) => describedById !== '');
            describedByIds.push(errorParagraph.id);
            field.setAttribute('aria-describedby', describedByIds.join(' '));
        }
    }

    async run() {
        const testButton = this.testButtonTarget;
        const resultRegion = this.resultTarget;
        const labelBeforeTest = testButton.textContent;

        this.clearPreviousResult();

        testButton.disabled = true;
        testButton.textContent = RUNNING_LABEL;

        try {
            const response = await fetch(testButton.dataset.geolocationSourceTestUrl, {
                method: 'POST',
                body: new FormData(testButton.form),
                // Following the redirect of a lost session would load the login page unseen, and use up the message it holds for the administrator.
                redirect: 'manual',
            });

            if (response.type === 'opaqueredirect') {
                showAlertMessage(resultRegion, testButton.dataset.expiredFormMessage);
                return;
            }

            // Any other status carries a whole error page, whose styles would apply to the form.
            if (!response.headers.has(RESULT_FRAGMENT_MARKER_HEADER)) {
                showAlertMessage(resultRegion, describeUnexpectedStatus(response.status));
                return;
            }

            resultRegion.innerHTML = await response.text();
            this.markRefusedFields();
        } catch {
            showAlertMessage(resultRegion, NETWORK_ERROR_MESSAGE);
        } finally {
            testButton.disabled = false;
            testButton.textContent = labelBeforeTest;
        }
    }
}
