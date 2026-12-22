import { Controller } from '@hotwired/stimulus';

/**
 * Sends a form once until the page of its answer is shown. Placed on the body, which Turbo replaces with that page: the next page
 * starts with a new controller.
 */
export default class extends Controller {
    formWaitingForTheNextPage = null;

    // Turbo sends a form from its own submit listener, which skips a cancelled event.
    refuse(submitEvent) {
        const form = submitEvent.target;
        if (form.getAttribute('aria-busy') !== 'true' && form !== this.formWaitingForTheNextPage) {
            return;
        }

        submitEvent.preventDefault();
        submitEvent.stopImmediatePropagation();
    }

    // Turbo enables the button again as soon as the answer arrives, then reads its body and shows its page. A failed request has no
    // answer, and Turbo leaves the current page as it is when the body cannot be read or is not a page.
    async waitForTheNextPage(submitEndEvent) {
        const { fetchResponse } = submitEndEvent.detail;
        if (!fetchResponse) {
            return;
        }

        this.formWaitingForTheNextPage = submitEndEvent.target;
        const nextPage = await fetchResponse.responseHTML.catch(() => null);
        if (!nextPage) {
            this.acceptAgain();
        }
    }

    acceptAgainWhenVisitIsCancelled(beforeVisitEvent) {
        if (beforeVisitEvent.defaultPrevented) {
            this.acceptAgain();
        }
    }

    acceptAgain() {
        this.formWaitingForTheNextPage = null;
    }
}
