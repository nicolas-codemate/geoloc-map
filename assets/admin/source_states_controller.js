import { Controller } from '@hotwired/stimulus';

const REFRESH_INTERVAL_MILLISECONDS = 30000;
const FRAGMENT_MARKER_HEADER = 'X-Source-States-Fragment';
const SECONDS_PER_MINUTE = 60;
const SECONDS_PER_HOUR = 3600;
const SECONDS_PER_DAY = 86400;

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

export default class extends Controller {
    isRequestRunning = false;
    refreshTimer = null;

    connect() {
        this.refreshElapsedTimes();
        this.refreshTimer = window.setInterval(() => this.refreshElapsedTimesAndSourceStates(), REFRESH_INTERVAL_MILLISECONDS);
    }

    disconnect() {
        window.clearInterval(this.refreshTimer);
    }

    refreshWhenPageBecomesVisible() {
        if (document.visibilityState === 'visible') {
            this.refreshElapsedTimesAndSourceStates();
        }
    }

    refreshElapsedTimesAndSourceStates() {
        this.refreshElapsedTimes();
        this.refreshSourceStates();
    }

    refreshElapsedTimes() {
        const nowMilliseconds = Date.now();

        for (const timeElement of this.element.querySelectorAll('time[data-elapsed-time]')) {
            const sinceMilliseconds = Date.parse(timeElement.dateTime);
            if (Number.isNaN(sinceMilliseconds)) {
                continue;
            }

            const elapsedSeconds = Math.max(0, Math.floor((nowMilliseconds - sinceMilliseconds) / 1000));
            timeElement.textContent = describeElapsedTimeInFrench(elapsedSeconds);
        }
    }

    replaceSourceStates(fragmentHtml) {
        const fragmentTemplate = document.createElement('template');
        fragmentTemplate.innerHTML = fragmentHtml;

        const freshElementsByKey = new Map();
        for (const freshElement of fragmentTemplate.content.querySelectorAll('[data-source-state-key]')) {
            freshElementsByKey.set(freshElement.dataset.sourceStateKey, freshElement);
        }

        for (const displayedElement of this.element.querySelectorAll('[data-source-state-key]')) {
            const freshElement = freshElementsByKey.get(displayedElement.dataset.sourceStateKey);
            if (freshElement) {
                displayedElement.replaceWith(freshElement);
            }
        }
    }

    async refreshSourceStates() {
        if (this.isRequestRunning || document.visibilityState !== 'visible') {
            return;
        }

        this.isRequestRunning = true;

        try {
            // Following the redirect of a lost session would load the login page unseen, and use up the message it holds for the administrator.
            // The header keeps this background request from becoming the page shown after the next login.
            const response = await fetch(this.element.dataset.sourceStatesUrl, { redirect: 'manual', headers: { 'X-Requested-With': 'XMLHttpRequest' } });

            // A lost session answers with a redirect: the next tick asks again, in case the administrator signed in from another tab.
            if (response.type === 'opaqueredirect' || !response.ok || !response.headers.has(FRAGMENT_MARKER_HEADER)) {
                return;
            }

            const fragmentHtml = await response.text();
            if (!this.element.isConnected) {
                return;
            }

            this.replaceSourceStates(fragmentHtml);
            this.refreshElapsedTimes();
        } catch {
            // The next tick tries again.
        } finally {
            this.isRequestRunning = false;
        }
    }
}
