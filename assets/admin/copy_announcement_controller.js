import { Controller } from '@hotwired/stimulus';

const COPY_ANNOUNCEMENT = "Code d'intégration copié";
const ANNOUNCEMENT_DURATION_IN_MILLISECONDS = 2000;

export default class extends Controller {
    pendingResetTimeout = null;

    disconnect() {
        window.clearTimeout(this.pendingResetTimeout);
    }

    announce() {
        window.clearTimeout(this.pendingResetTimeout);
        this.element.textContent = COPY_ANNOUNCEMENT;
        this.pendingResetTimeout = window.setTimeout(() => {
            this.element.textContent = '';
        }, ANNOUNCEMENT_DURATION_IN_MILLISECONDS);
    }
}
