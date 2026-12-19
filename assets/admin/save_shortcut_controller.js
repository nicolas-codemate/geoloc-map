import { Controller } from '@hotwired/stimulus';

export const SAVE_BAR_SUBMIT_BUTTON_SELECTOR = '.save-bar button.primary[type="submit"]';

export default class extends Controller {
    save(keyboardEvent) {
        const isSaveCombination =
            (keyboardEvent.ctrlKey || keyboardEvent.metaKey) &&
            !keyboardEvent.altKey &&
            !keyboardEvent.shiftKey &&
            keyboardEvent.key.toLowerCase() === 's';
        if (!isSaveCombination) {
            return;
        }

        const saveButtons = this.element.querySelectorAll(SAVE_BAR_SUBMIT_BUTTON_SELECTOR);
        if (saveButtons.length !== 1) {
            return;
        }

        keyboardEvent.preventDefault();

        if (keyboardEvent.repeat || this.element.getAttribute('aria-busy') === 'true') {
            return;
        }

        this.element.requestSubmit(saveButtons[0]);
    }
}
