import { Controller } from '@hotwired/stimulus';
import { isSaveCombination } from './save_combination.js';

export const SAVE_BAR_SUBMIT_BUTTON_SELECTOR = '.save-bar button.primary[type="submit"]';

export default class extends Controller {
    save(keyboardEvent) {
        if (!isSaveCombination(keyboardEvent)) {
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
