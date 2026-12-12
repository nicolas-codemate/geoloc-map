const REFRESH_INTERVAL_MILLISECONDS = 30000;
const FRAGMENT_MARKER_HEADER = 'X-Source-States-Fragment';
const SECONDS_PER_MINUTE = 60;
const SECONDS_PER_HOUR = 3600;
const SECONDS_PER_DAY = 86400;

let isRequestRunning = false;

function describeElapsedTimeInFrench(elapsedSeconds) {
    if (elapsedSeconds < SECONDS_PER_MINUTE) {
        return "moins d'une minute";
    }

    if (elapsedSeconds < SECONDS_PER_HOUR) {
        return `${Math.floor(elapsedSeconds / SECONDS_PER_MINUTE)} min`;
    }

    if (elapsedSeconds < SECONDS_PER_DAY) {
        return `${Math.floor(elapsedSeconds / SECONDS_PER_HOUR)} h`;
    }

    return `${Math.floor(elapsedSeconds / SECONDS_PER_DAY)} j`;
}

function refreshElapsedTimes() {
    const nowMilliseconds = Date.now();

    for (const timeElement of document.querySelectorAll('time[data-elapsed-time]')) {
        const sinceMilliseconds = Date.parse(timeElement.dateTime);
        if (Number.isNaN(sinceMilliseconds)) {
            continue;
        }

        const elapsedSeconds = Math.max(0, Math.floor((nowMilliseconds - sinceMilliseconds) / 1000));
        timeElement.textContent = describeElapsedTimeInFrench(elapsedSeconds);
    }
}

function replaceSourceStates(fragmentHtml) {
    const fragmentTemplate = document.createElement('template');
    fragmentTemplate.innerHTML = fragmentHtml;

    const freshElementsByKey = new Map();
    for (const freshElement of fragmentTemplate.content.querySelectorAll('[data-source-state-key]')) {
        freshElementsByKey.set(freshElement.dataset.sourceStateKey, freshElement);
    }

    for (const displayedElement of document.querySelectorAll('[data-source-state-key]')) {
        const freshElement = freshElementsByKey.get(displayedElement.dataset.sourceStateKey);
        if (freshElement) {
            displayedElement.replaceWith(freshElement);
        }
    }
}

async function refreshSourceStates() {
    const urlHolder = document.querySelector('[data-source-states-url]');
    if (!urlHolder || isRequestRunning || document.visibilityState !== 'visible') {
        return;
    }

    const requestedUrl = urlHolder.dataset.sourceStatesUrl;
    isRequestRunning = true;

    try {
        // Following the redirect of a lost session would load the login page unseen, and use up the message it holds for the administrator.
        // The header keeps this background request from becoming the page shown after the next login.
        const response = await fetch(requestedUrl, { redirect: 'manual', headers: { 'X-Requested-With': 'XMLHttpRequest' } });

        // A lost session answers with a redirect: the next tick asks again, in case the administrator signed in from another tab.
        if (response.type === 'opaqueredirect' || !response.ok || !response.headers.has(FRAGMENT_MARKER_HEADER)) {
            return;
        }

        const fragmentHtml = await response.text();
        const urlHolderNow = document.querySelector('[data-source-states-url]');
        if (urlHolderNow?.dataset.sourceStatesUrl !== requestedUrl) {
            return;
        }

        replaceSourceStates(fragmentHtml);
        refreshElapsedTimes();
    } catch {
        // The next tick tries again.
    } finally {
        isRequestRunning = false;
    }
}

function refreshElapsedTimesAndSourceStates() {
    refreshElapsedTimes();
    refreshSourceStates();
}

setInterval(refreshElapsedTimesAndSourceStates, REFRESH_INTERVAL_MILLISECONDS);

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
        refreshElapsedTimesAndSourceStates();
    }
});

document.addEventListener('turbo:load', refreshElapsedTimes);
