import { Controller } from '@hotwired/stimulus';

const LONGEST_WAIT_FOR_THE_NEXT_PAGE_IN_MILLISECONDS = 2000;

/**
 * Sends a form once until the page of its answer is shown. Placed on the body, which Turbo replaces with that page: the next page
 * starts with a new controller.
 */
export default class extends Controller {
    formsWaitingForTheNextPage = new Set();

    // Turbo sends a form from its own submit listener, which skips a cancelled event.
    refuse(submitEvent) {
        const form = submitEvent.target;
        if (form.getAttribute('aria-busy') !== 'true' && !this.formsWaitingForTheNextPage.has(form)) {
            return;
        }

        submitEvent.preventDefault();
        submitEvent.stopImmediatePropagation();
    }

    // Turbo enables the button again as soon as the answer arrives, a few milliseconds before it shows its page. The page may also
    // never come (connection lost in the middle of the answer, other form sent meanwhile): the form must not stay blocked.
    waitForTheNextPage(submitEndEvent) {
        const isRequestAnswered = Boolean(submitEndEvent.detail.fetchResponse);
        if (!isRequestAnswered) {
            return;
        }

        const form = submitEndEvent.target;
        this.formsWaitingForTheNextPage.add(form);
        window.setTimeout(() => this.formsWaitingForTheNextPage.delete(form), LONGEST_WAIT_FOR_THE_NEXT_PAGE_IN_MILLISECONDS);
    }
}
