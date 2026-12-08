const RUNNING_LABEL = 'Test en cours…';
const EXPIRED_FORM_MESSAGE = 'Le formulaire a expiré. Rechargez la page et recommencez.';
const NETWORK_ERROR_MESSAGE = "Le test n'a pas pu être lancé. Réessayez.";
const RESULT_FRAGMENT_MARKER_HEADER = 'X-Geolocation-Source-Test-Fragment';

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
            showAlertMessage(resultRegion, EXPIRED_FORM_MESSAGE);
            return;
        }

        // Any other status carries a whole error page, whose styles would apply to the form.
        if (!response.headers.has(RESULT_FRAGMENT_MARKER_HEADER)) {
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
