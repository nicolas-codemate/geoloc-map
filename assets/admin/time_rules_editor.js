import {
    cloneFromPrototype,
    focusFirstField,
    removeItemAndFocusNeighbour,
    rewriteIndexedAttributes,
} from './indexed_collection.js';
import {
    applyWeekdayShortcut,
    areEveryFrenchHolidayChecked,
    checkEveryFrenchHoliday,
    checkWeekdays,
    FRENCH_HOLIDAY_CHECKBOX_SELECTOR,
    refreshWeekdayShortcutStates,
    showDayChoicesStates,
    synchronizeFrenchHolidayCheckboxes,
    WEEKDAY_CHECKBOX_SELECTOR,
} from './time_rule_day_choices.js';
import { addTypedDate, DATES_FIELD_SELECTOR, hasDateLeftInEntry, initializeDateTags } from './time_rule_dates.js';
import { formatPivotTimeInFrench, normalizeTimeInput, splitTypedDates, summarizeRule } from './time_rule_summary.js';
import { FORM_ERROR_SUMMARY_REVEAL_EVENT } from './form_error_summary_reveal_event.js';
import { announceFormEdited } from './form_edited_event.js';

const TIME_SLOTS_MODE_VALUE = 'time_slots';
const RULE_INDEX_PATTERN = /(\[timeRules\]\[|_timeRules_)(\d+|__rule__)(?=\]|_|$)/g;
const SLOT_INDEX_PATTERN = /(\[timeSlots\]\[|_timeSlots_)(\d+|__slot__)(?=\]|_|$)/g;
const EXPANDED_TOGGLE_LABEL = 'Replier';
const COLLAPSED_TOGGLE_LABEL = 'Modifier';
const TIME_FIELD_SELECTOR = 'input[name$="[startTime]"], input[name$="[endTime]"]';

const removedRuleByPlaceholder = new WeakMap();

const ALL_WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const RULE_PRESETS = {
    'closed-on-french-holidays': {
        isPlacedFirst: true,
        weekdays: [],
        allFrenchHolidays: true,
        mode: 'closed_all_day',
        timeSlots: [],
    },
    'office-hours': {
        isPlacedFirst: false,
        weekdays: ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
        allFrenchHolidays: false,
        mode: TIME_SLOTS_MODE_VALUE,
        timeSlots: [['09:00', '12:00'], ['14:00', '18:00']],
    },
    'open-every-day': {
        isPlacedFirst: false,
        weekdays: ALL_WEEKDAYS,
        allFrenchHolidays: false,
        mode: 'open_all_day',
        timeSlots: [],
    },
};

function findRuleList() {
    return document.querySelector('[data-time-rule-list]');
}

function listRules() {
    return Array.from(findRuleList().querySelectorAll(':scope > [data-time-rule]'));
}

function listSlots(ruleItem) {
    return Array.from(ruleItem.querySelectorAll('[data-time-slot-list] > [data-time-slot]'));
}

function renumberRulesAndSlots() {
    const ruleList = findRuleList();
    const radioButtons = Array.from(ruleList.querySelectorAll('input[type="radio"]'));
    const radioButtonsCheckedStates = radioButtons.map((radioButton) => radioButton.checked);

    const rules = listRules();
    rules.forEach((ruleItem, ruleIndex) => {
        rewriteIndexedAttributes(ruleItem, RULE_INDEX_PATTERN, ruleIndex);

        listSlots(ruleItem).forEach((slotItem, slotIndex) => {
            rewriteIndexedAttributes(slotItem, SLOT_INDEX_PATTERN, slotIndex);
        });

        const priority = String(ruleIndex + 1);
        ruleItem.querySelectorAll('[data-time-rule-priority]').forEach((priorityElement) => {
            priorityElement.textContent = priority;
        });

        const moveUpButton = ruleItem.querySelector('[data-time-rule-action="move-up"]');
        moveUpButton.disabled = ruleIndex === 0;
        const moveDownButton = ruleItem.querySelector('[data-time-rule-action="move-down"]');
        moveDownButton.disabled = ruleIndex === rules.length - 1;
    });

    // Renaming a checked radio button unchecks the buttons that already carry the new name.
    radioButtons.forEach((radioButton, radioIndex) => {
        radioButton.checked = radioButtonsCheckedStates[radioIndex];
    });

    const emptyMessage = document.querySelector('[data-empty-time-rules]');
    emptyMessage.hidden = rules.length > 0;
}

function hideOutdatedSavedFeedback() {
    document.querySelectorAll('[data-saved-rules-feedback]').forEach((feedbackElement) => {
        feedbackElement.hidden = true;
    });
}

function readCheckboxLabelsAndStates(ruleItem, checkboxSelector) {
    return Array.from(ruleItem.querySelectorAll(checkboxSelector)).map((checkbox) => ({
        label: ruleItem.querySelector(`label[for="${checkbox.id}"]`).textContent.trim(),
        isChecked: checkbox.checked,
    }));
}

function describeRuleFromFields(ruleItem) {
    const checkedModeRadioButton = ruleItem.querySelector('input[type="radio"][name$="[mode]"]:checked');
    const timeSlots = listSlots(ruleItem).map((slotItem) => ({
        startTime: normalizeTimeInput(slotItem.querySelector('input[name$="[startTime]"]').value),
        endTime: normalizeTimeInput(slotItem.querySelector('input[name$="[endTime]"]').value),
    }));

    const includesAllFrenchHolidays = areEveryFrenchHolidayChecked(ruleItem);
    const checkedHolidayNames = readCheckboxLabelsAndStates(ruleItem, FRENCH_HOLIDAY_CHECKBOX_SELECTOR)
        .filter((holiday) => holiday.isChecked)
        .map((holiday) => holiday.label);

    return {
        weekdays: readCheckboxLabelsAndStates(ruleItem, WEEKDAY_CHECKBOX_SELECTOR),
        includesAllFrenchHolidays,
        holidayNames: includesAllFrenchHolidays ? [] : checkedHolidayNames,
        dates: splitTypedDates(ruleItem.querySelector(DATES_FIELD_SELECTOR).value),
        mode: checkedModeRadioButton?.value ?? null,
        timeSlots,
    };
}

function refreshRuleSummary(ruleItem) {
    const summaryElement = ruleItem.querySelector('[data-time-rule-summary]');
    const untitledElement = ruleItem.querySelector('[data-time-rule-untitled]');
    const summary = summarizeRule(describeRuleFromFields(ruleItem));

    summaryElement.textContent = summary ?? '';
    summaryElement.hidden = summary === null;
    untitledElement.hidden = summary !== null;
}

function markRuleAsModified(ruleItem) {
    ruleItem.querySelector('[data-time-rule-modified]').hidden = false;
    refreshRuleSummary(ruleItem);
}

function refreshRuleAfterAnEdit(ruleItem) {
    hideOutdatedSavedFeedback();
    markRuleAsModified(ruleItem);
    refreshParticularDaysMarker(ruleItem);
}

function refreshRulesAfterPageDisplay() {
    if (!findRuleList()) {
        return;
    }

    const rules = listRules();
    rules.forEach((ruleItem) => {
        showDayChoicesStates(ruleItem);
        initializeDateTags(ruleItem);
    });
    rules
        .filter((ruleItem) => ruleItem.querySelector('[data-time-rule-summary]').textContent.trim() === '')
        .forEach(refreshRuleSummary);
}

function setEditorExpanded(ruleItem, isExpanded) {
    const toggleButton = ruleItem.querySelector('[data-time-rule-action="toggle-editor"]');
    ruleItem.querySelector('[data-time-rule-editor]').hidden = !isExpanded;
    toggleButton.setAttribute('aria-expanded', String(isExpanded));
    toggleButton.querySelector('[data-toggle-editor-label]').textContent = isExpanded ? EXPANDED_TOGGLE_LABEL : COLLAPSED_TOGGLE_LABEL;
}

function refreshParticularDaysMarker(ruleItem) {
    const particularDaysDetails = ruleItem.querySelector('.time-rule-details');
    const hasCheckedDay = particularDaysDetails.querySelector('input[type="checkbox"]:checked') !== null;
    const hasTypedDate = particularDaysDetails.querySelector(DATES_FIELD_SELECTOR).value.trim() !== '';

    particularDaysDetails.querySelector('[data-no-particular-days]').hidden = hasCheckedDay || hasTypedDate;
}

function showTimeSlotsSectionForMode(ruleItem, modeValue) {
    ruleItem.querySelector('[data-time-slots-section]').hidden = modeValue !== TIME_SLOTS_MODE_VALUE;
}

function addSlot(ruleItem) {
    const slotPrototype = ruleItem.querySelector('[data-time-slot-prototype]');
    const slotItem = cloneFromPrototype(slotPrototype, '[data-time-slot]');
    rewriteIndexedAttributes(slotItem, RULE_INDEX_PATTERN, listRules().indexOf(ruleItem));

    ruleItem.querySelector('[data-time-slot-list]').append(slotItem);
    renumberRulesAndSlots();

    return slotItem;
}

function insertRule(isPlacedFirst) {
    const rulePrototype = document.querySelector('[data-time-rule-prototype]');
    const ruleItem = cloneFromPrototype(rulePrototype, '[data-time-rule]');

    if (isPlacedFirst) {
        findRuleList().prepend(ruleItem);
    } else {
        findRuleList().append(ruleItem);
    }
    renumberRulesAndSlots();
    initializeDateTags(ruleItem);

    return ruleItem;
}

function addRule() {
    const ruleItem = insertRule(false);
    addSlot(ruleItem);
    focusFirstField(ruleItem);
}

function addRuleFromPreset(presetName) {
    const preset = RULE_PRESETS[presetName];
    if (!preset) {
        return;
    }

    const ruleItem = insertRule(preset.isPlacedFirst);

    checkWeekdays(ruleItem, preset.weekdays);
    if (preset.allFrenchHolidays) {
        checkEveryFrenchHoliday(ruleItem);
        ruleItem.querySelector('.time-rule-details').open = true;
    }
    refreshWeekdayShortcutStates(ruleItem);
    refreshParticularDaysMarker(ruleItem);

    ruleItem.querySelectorAll('input[type="radio"][name$="[mode]"]').forEach((modeRadioButton) => {
        modeRadioButton.checked = modeRadioButton.value === preset.mode;
    });
    showTimeSlotsSectionForMode(ruleItem, preset.mode);

    for (const [startTime, endTime] of preset.timeSlots) {
        const slotItem = addSlot(ruleItem);
        slotItem.querySelector('input[name$="[startTime]"]').value = formatPivotTimeInFrench(startTime);
        slotItem.querySelector('input[name$="[endTime]"]').value = formatPivotTimeInFrench(endTime);
    }
    refreshRuleSummary(ruleItem);

    ruleItem.scrollIntoView({ block: 'nearest' });
    ruleItem.querySelector('[data-time-rule-action="toggle-editor"]').focus();
}

function removeRule(ruleItem) {
    const placeholderPrototype = document.querySelector('[data-removed-time-rule-prototype]');
    const placeholder = cloneFromPrototype(placeholderPrototype, '[data-removed-time-rule]');

    ruleItem.replaceWith(placeholder);
    removedRuleByPlaceholder.set(placeholder, ruleItem);
    renumberRulesAndSlots();

    placeholder.querySelector('[data-time-rule-action="restore-rule"]').focus();
}

function restoreRule(placeholder) {
    const ruleItem = removedRuleByPlaceholder.get(placeholder);

    // A checked radio button inserted with the name of another rule would uncheck the mode of that rule.
    rewriteIndexedAttributes(ruleItem, RULE_INDEX_PATTERN, listRules().length);

    placeholder.replaceWith(ruleItem);
    removedRuleByPlaceholder.delete(placeholder);
    renumberRulesAndSlots();

    ruleItem.querySelector('[data-time-rule-action="toggle-editor"]').focus();
}

function moveRule(ruleItem, direction) {
    const rules = listRules();
    const ruleIndex = rules.indexOf(ruleItem);
    const siblingRule = direction === 'up' ? rules[ruleIndex - 1] : rules[ruleIndex + 1];
    if (!siblingRule) {
        return;
    }

    if (direction === 'up') {
        siblingRule.before(ruleItem);
    } else {
        siblingRule.after(ruleItem);
    }
    renumberRulesAndSlots();
}

function removeSlot(slotItem) {
    const ruleItem = slotItem.closest('[data-time-rule]');

    removeItemAndFocusNeighbour(
        slotItem,
        listSlots(ruleItem),
        renumberRulesAndSlots,
        ruleItem.querySelector('[data-time-rule-action="add-slot"]'),
    );
}

function focusMovedRuleButton(actionButton) {
    if (!actionButton.disabled) {
        actionButton.focus();
        return;
    }

    const buttonGroup = actionButton.parentElement;
    const oppositeAction = actionButton.dataset.timeRuleAction === 'move-up' ? 'move-down' : 'move-up';
    buttonGroup.querySelector(`[data-time-rule-action="${oppositeAction}"]`).focus();
}

function runRuleAction(actionButton) {
    const ruleItem = actionButton.closest('[data-time-rule]');

    switch (actionButton.dataset.timeRuleAction) {
        case 'toggle-editor':
            setEditorExpanded(ruleItem, actionButton.getAttribute('aria-expanded') !== 'true');
            return;
        case 'collapse-editor':
            setEditorExpanded(ruleItem, false);
            ruleItem.querySelector('[data-time-rule-action="toggle-editor"]').focus();
            return;
        case 'add-rule':
            addRule();
            break;
        case 'remove-rule':
            removeRule(ruleItem);
            break;
        case 'restore-rule':
            restoreRule(actionButton.closest('[data-removed-time-rule]'));
            break;
        case 'move-up':
            moveRule(ruleItem, 'up');
            focusMovedRuleButton(actionButton);
            break;
        case 'move-down':
            moveRule(ruleItem, 'down');
            focusMovedRuleButton(actionButton);
            break;
        case 'apply-weekday-shortcut':
            applyWeekdayShortcut(ruleItem, actionButton);
            refreshRuleAfterAnEdit(ruleItem);
            break;
        case 'add-slot':
            markRuleAsModified(ruleItem);
            focusFirstField(addSlot(ruleItem));
            break;
        case 'remove-slot':
            removeSlot(actionButton.closest('[data-time-slot]'));
            markRuleAsModified(ruleItem);
            break;
        default:
            return;
    }

    hideOutdatedSavedFeedback();
    announceFormEdited(actionButton.form ?? findRuleList().closest('form'));
}

document.addEventListener('click', (clickEvent) => {
    const presetButton = clickEvent.target.closest('button[data-time-rule-preset]');
    if (presetButton) {
        addRuleFromPreset(presetButton.dataset.timeRulePreset);
        hideOutdatedSavedFeedback();
        announceFormEdited(presetButton.form);

        return;
    }

    const actionButton = clickEvent.target.closest('button[data-time-rule-action]');
    if (actionButton) {
        runRuleAction(actionButton);
    }
});

// A text field fires `change` on the mousedown of the next click: refreshing the summary at each key press keeps the
// header from growing at that moment, which would move the clicked control away before the mouseup.
document.addEventListener('input', (inputEvent) => {
    const ruleItem = inputEvent.target.closest('[data-time-rule]');
    if (!ruleItem) {
        return;
    }

    refreshRuleAfterAnEdit(ruleItem);
});

document.addEventListener('change', (changeEvent) => {
    const changedField = changeEvent.target;
    const ruleItem = changedField.closest('[data-time-rule]');
    if (!ruleItem) {
        return;
    }

    if (changedField.matches(TIME_FIELD_SELECTOR)) {
        changedField.value = formatPivotTimeInFrench(normalizeTimeInput(changedField.value));
    }

    synchronizeFrenchHolidayCheckboxes(ruleItem, changedField);
    refreshWeekdayShortcutStates(ruleItem);
    refreshRuleAfterAnEdit(ruleItem);

    const isModeRadioButton = changedField.matches('input[type="radio"][name$="[mode]"]');
    if (isModeRadioButton) {
        showTimeSlotsSectionForMode(ruleItem, changedField.value);
    }
});

function revealDateEntry(ruleItem) {
    setEditorExpanded(ruleItem, true);
    ruleItem.querySelector('.time-rule-details').open = true;
    ruleItem.querySelector('[data-date-entry-input]').focus();
}

// A date typed but not added yet is saved as if `Ajouter` had been clicked; a date `Ajouter` refuses stops the save.
// Turbo listens to submit after this listener, and sends nothing when the event is cancelled.
document.addEventListener('submit', (submitEvent) => {
    const rulesWithDateLeftInEntry = Array.from(submitEvent.target.querySelectorAll('[data-time-rule]')).filter(hasDateLeftInEntry);

    for (const ruleItem of rulesWithDateLeftInEntry) {
        const isDateAdded = addTypedDate(ruleItem);
        if (!isDateAdded) {
            submitEvent.preventDefault();
            revealDateEntry(ruleItem);
            return;
        }
    }
});

document.addEventListener(FORM_ERROR_SUMMARY_REVEAL_EVENT, (revealEvent) => {
    const foldedEditor = revealEvent.target.closest('[data-time-rule-editor][hidden]');
    if (foldedEditor) {
        setEditorExpanded(foldedEditor.closest('[data-time-rule]'), true);
    }
});

// Turbo fires turbo:load after a visit, but only turbo:render when it shows a form refused by the server (422).
document.addEventListener('turbo:load', refreshRulesAfterPageDisplay);
document.addEventListener('turbo:render', refreshRulesAfterPageDisplay);
