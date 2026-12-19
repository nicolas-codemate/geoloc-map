import { Controller } from '@hotwired/stimulus';
import { FORM_ERROR_SUMMARY_REVEAL_EVENT } from './form_error_summary_reveal_event.js';

const FIELD_SELECTOR = 'input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled)';

function revealTarget(target) {
    target.dispatchEvent(new CustomEvent(FORM_ERROR_SUMMARY_REVEAL_EVENT, { bubbles: true }));

    let closedAncestor = target.closest('details:not([open])');
    while (closedAncestor) {
        closedAncestor.open = true;
        closedAncestor = closedAncestor.parentElement?.closest('details:not([open])') ?? null;
    }
}

function focusTarget(target) {
    const isField = target.matches(FIELD_SELECTOR);
    const fieldToFocus = isField ? target : target.querySelector(FIELD_SELECTOR);
    if (fieldToFocus) {
        fieldToFocus.focus({ preventScroll: true });

        return fieldToFocus;
    }

    target.tabIndex = -1;
    target.focus({ preventScroll: true });

    return target;
}

export default class extends Controller {
    // Moving or removing a row rewrites the ids of every row, so each link keeps the element its id named when the page was shown.
    targetsBySummaryLink = new Map();

    connect() {
        this.element.querySelectorAll('a[href^="#"]').forEach((summaryLink) => {
            // The summary sits outside the form: the element a link names is found by its id in the whole page content.
            const targetId = decodeURIComponent(summaryLink.hash.slice(1));
            const target = this.element.closest('main').querySelector(`#${CSS.escape(targetId)}`);
            if (target) {
                this.targetsBySummaryLink.set(summaryLink, target);
            }
        });
    }

    reveal(clickEvent) {
        clickEvent.preventDefault();

        const summaryLink = clickEvent.currentTarget;
        const target = this.targetsBySummaryLink.get(summaryLink);
        if (!target?.isConnected) {
            summaryLink.setAttribute('aria-disabled', 'true');

            return;
        }

        revealTarget(target);
        focusTarget(target).scrollIntoView({ block: 'center' });
    }
}
