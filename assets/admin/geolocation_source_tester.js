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

function clearPreviousResult(resultRegion) {
    resultRegion.replaceChildren();

    for (const markedField of document.querySelectorAll(`[${MARKED_INVALID_ATTRIBUTE}]`)) {
        markedField.removeAttribute('aria-invalid');
        markedField.removeAttribute(MARKED_INVALID_ATTRIBUTE);
    }

    for (const describedField of document.querySelectorAll(`[aria-describedby*="${ERROR_ID_PREFIX}"]`)) {
        removeSourceTestErrorIdsFromDescription(describedField);
    }
}

function markRefusedFields(resultRegion) {
    for (const errorParagraph of resultRegion.querySelectorAll('[data-source-test-field-id]')) {
        const field = document.getElementById(errorParagraph.dataset.sourceTestFieldId);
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

async function runSourceTest(testButton) {
    const resultRegion = document.querySelector('[data-geolocation-source-test-result]');
    const labelBeforeTest = testButton.textContent;

    clearPreviousResult(resultRegion);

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
        markRefusedFields(resultRegion);
    } catch {
        showAlertMessage(resultRegion, NETWORK_ERROR_MESSAGE);
    } finally {
        testButton.disabled = false;
        testButton.textContent = labelBeforeTest;
    }
}

document.addEventListener('click', (clickEvent) => {
    const testButton = clickEvent.target.closest('button[data-geolocation-source-test-url]');
    if (!testButton || testButton.disabled) {
        return;
    }

    runSourceTest(testButton);
});
