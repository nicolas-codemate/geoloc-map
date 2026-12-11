import { setEditorExpanded } from './time_rules_editor.js';

const FIELD_SELECTOR = 'input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled)';

function revealTarget(target) {
    const foldedRuleEditor = target.closest('[data-time-rule-editor][hidden]');
    if (foldedRuleEditor) {
        setEditorExpanded(foldedRuleEditor.closest('[data-time-rule]'), true);
    }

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

// Moving or removing a row rewrites the ids of every row, so each link keeps the element its id named when the page was shown.
const targetsBySummaryLink = new WeakMap();

function resolveSummaryLinkTargets() {
    document.querySelectorAll('[data-form-error-summary] a[href^="#"]').forEach((summaryLink) => {
        if (targetsBySummaryLink.has(summaryLink)) {
            return;
        }

        const target = document.getElementById(decodeURIComponent(summaryLink.hash.slice(1)));
        if (target) {
            targetsBySummaryLink.set(summaryLink, target);
        }
    });
}

document.addEventListener('turbo:load', resolveSummaryLinkTargets);
document.addEventListener('turbo:render', resolveSummaryLinkTargets);

document.addEventListener('click', (clickEvent) => {
    const summaryLink = clickEvent.target.closest('[data-form-error-summary] a[href^="#"]');
    if (!summaryLink) {
        return;
    }

    clickEvent.preventDefault();
    const target = targetsBySummaryLink.get(summaryLink);
    if (!target?.isConnected) {
        summaryLink.setAttribute('aria-disabled', 'true');

        return;
    }

    revealTarget(target);
    focusTarget(target).scrollIntoView({ block: 'center' });
});
