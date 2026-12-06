const RUNNING_LABEL = 'Test en cours…';
const SESSION_EXPIRED_MESSAGE = 'Votre session a expiré. Rechargez la page.';
const NETWORK_ERROR_MESSAGE = "Le test n'a pas pu être lancé. Réessayez.";
const STATUSES_ANSWERED_WITH_A_RESULT_FRAGMENT = [200, 403, 422, 429];

function describeUnexpectedStatus(status) {
    return `Le test n'a pas pu aboutir (statut ${status}). Rechargez la page.`;
}

function showAlertMessage(resultRegion, message) {
    const alertElement = document.createElement('div');
    alertElement.setAttribute('role', 'alert');
    alertElement.textContent = message;
    resultRegion.replaceChildren(alertElement);
}

async function runSourceTest(testButton) {
    const resultRegion = document.querySelector('[data-geolocation-source-test-result]');
    const labelBeforeTest = testButton.textContent;

    testButton.disabled = true;
    testButton.textContent = RUNNING_LABEL;

    try {
        const response = await fetch(testButton.dataset.geolocationSourceTestUrl, {
            method: 'POST',
            body: new FormData(testButton.form),
        });

        if (response.redirected) {
            showAlertMessage(resultRegion, SESSION_EXPIRED_MESSAGE);
            return;
        }

        // Any other status carries a whole error page, whose styles would apply to the form.
        if (!STATUSES_ANSWERED_WITH_A_RESULT_FRAGMENT.includes(response.status)) {
            showAlertMessage(resultRegion, describeUnexpectedStatus(response.status));
            return;
        }

        resultRegion.innerHTML = await response.text();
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
