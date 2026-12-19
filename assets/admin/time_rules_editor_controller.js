import { Controller } from '@hotwired/stimulus';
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
import {
    addTypedDate,
    clearDateEntryError,
    collapseDateEntry,
    DATES_FIELD_SELECTOR,
    hasDateLeftInEntry,
    initializeDateTags,
    removeDate,
    toggleDateEntry,
} from './time_rule_dates.js';
import { formatPivotTimeInFrench, normalizeTimeInput, splitTypedDates, summarizeRule } from './time_rule_summary.js';
import { announceFormEdited } from './form_edited_event.js';
import { listFieldsRestoredWithAnotherValue } from './restored_fields.js';

const RULE_INDEX_PATTERN = /(\[timeRules\]\[|_timeRules_)(\d+|__rule__)(?=\]|_|$)/g;
const SLOT_INDEX_PATTERN = /(\[timeSlots\]\[|_timeSlots_)(\d+|__slot__)(?=\]|_|$)/g;
const EXPANDED_TOGGLE_LABEL = 'Replier';
const COLLAPSED_TOGGLE_LABEL = 'Modifier';
const TIME_FIELD_SELECTOR = 'input[name$="[startTime]"], input[name$="[endTime]"]';
const OFFICE_HOURS_WEEKDAY_COUNT = 5;

const removedRuleByPlaceholder = new WeakMap();

function findRuleItem(element) {
    return element.closest('[data-time-rule]');
}

function listSlots(ruleItem) {
    return Array.from(ruleItem.querySelectorAll('[data-time-slot-list] > [data-time-slot]'));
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

function revealDateEntry(ruleItem) {
    setEditorExpanded(ruleItem, true);
    ruleItem.querySelector('.time-rule-details').open = true;
    ruleItem.querySelector('[data-date-entry-input]').focus();
}

function focusMovedRuleButton(actionButton, oppositeAction) {
    if (!actionButton.disabled) {
        actionButton.focus();
        return;
    }

    actionButton.parentElement.querySelector(`[data-time-rule-action="${oppositeAction}"]`).focus();
}

export default class extends Controller {
    static values = {
        modes: Object,
        weekdays: Array,
    };

    connect() {
        this.refreshRulesAfterPageDisplay();
        this.refreshRulesOfRestoredFields();
    }

    get ruleList() {
        return this.element.querySelector('[data-time-rule-list]');
    }

    get formElement() {
        return this.ruleList.closest('form');
    }

    listRules() {
        return Array.from(this.ruleList.querySelectorAll(':scope > [data-time-rule]'));
    }

    renumberRulesAndSlots() {
        const radioButtons = Array.from(this.ruleList.querySelectorAll('input[type="radio"]'));
        const radioButtonsCheckedStates = radioButtons.map((radioButton) => radioButton.checked);

        const rules = this.listRules();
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

        this.element.querySelector('[data-empty-time-rules]').hidden = rules.length > 0;
    }

    hideOutdatedSavedFeedback() {
        this.element.querySelectorAll('[data-saved-rules-feedback]').forEach((feedbackElement) => {
            feedbackElement.hidden = true;
        });
    }

    finishEdit() {
        this.hideOutdatedSavedFeedback();
        announceFormEdited(this.formElement);
    }

    refreshRuleSummary(ruleItem) {
        const summaryElement = ruleItem.querySelector('[data-time-rule-summary]');
        const untitledElement = ruleItem.querySelector('[data-time-rule-untitled]');
        const summary = summarizeRule(describeRuleFromFields(ruleItem), this.modesValue);

        summaryElement.textContent = summary ?? '';
        summaryElement.hidden = summary === null;
        untitledElement.hidden = summary !== null;
    }

    markRuleAsModified(ruleItem) {
        ruleItem.querySelector('[data-time-rule-modified]').hidden = false;
        this.refreshRuleSummary(ruleItem);
    }

    refreshRuleAfterAnEdit(ruleItem) {
        this.hideOutdatedSavedFeedback();
        this.markRuleAsModified(ruleItem);
        refreshParticularDaysMarker(ruleItem);
    }

    refreshRulesAfterPageDisplay() {
        const rules = this.listRules();
        rules.forEach((ruleItem) => {
            showDayChoicesStates(ruleItem);
            initializeDateTags(ruleItem);
        });
        rules
            .filter((ruleItem) => ruleItem.querySelector('[data-time-rule-summary]').textContent.trim() === '')
            .forEach((ruleItem) => this.refreshRuleSummary(ruleItem));
    }

    refreshRulesOfRestoredFields() {
        listFieldsRestoredWithAnotherValue(this.formElement).forEach((restoredField) => this.refreshRuleOfChangedField(restoredField));
    }

    showTimeSlotsSectionForMode(ruleItem, modeValue) {
        ruleItem.querySelector('[data-time-slots-section]').hidden = modeValue !== this.modesValue.timeSlots;
    }

    addSlot(ruleItem) {
        const slotPrototype = ruleItem.querySelector('[data-time-slot-prototype]');
        const slotItem = cloneFromPrototype(slotPrototype, '[data-time-slot]');
        rewriteIndexedAttributes(slotItem, RULE_INDEX_PATTERN, this.listRules().indexOf(ruleItem));

        ruleItem.querySelector('[data-time-slot-list]').append(slotItem);
        this.renumberRulesAndSlots();

        return slotItem;
    }

    insertRule(isPlacedFirst) {
        const rulePrototype = this.element.querySelector('[data-time-rule-prototype]');
        const ruleItem = cloneFromPrototype(rulePrototype, '[data-time-rule]');

        if (isPlacedFirst) {
            this.ruleList.prepend(ruleItem);
        } else {
            this.ruleList.append(ruleItem);
        }
        this.renumberRulesAndSlots();
        initializeDateTags(ruleItem);

        return ruleItem;
    }

    buildPreset(presetName) {
        const { timeSlots, openAllDay, closedAllDay } = this.modesValue;

        switch (presetName) {
            case 'closed-on-french-holidays':
                return {
                    isPlacedFirst: true,
                    weekdays: [],
                    allFrenchHolidays: true,
                    mode: closedAllDay,
                    timeSlots: [],
                };
            case 'office-hours':
                return {
                    isPlacedFirst: false,
                    weekdays: this.weekdaysValue.slice(0, OFFICE_HOURS_WEEKDAY_COUNT),
                    allFrenchHolidays: false,
                    mode: timeSlots,
                    timeSlots: [['09:00', '12:00'], ['14:00', '18:00']],
                };
            case 'open-every-day':
                return {
                    isPlacedFirst: false,
                    weekdays: this.weekdaysValue,
                    allFrenchHolidays: false,
                    mode: openAllDay,
                    timeSlots: [],
                };
            default:
                throw new Error(`Unknown time rule preset "${presetName}"`);
        }
    }

    toggleEditor(clickEvent) {
        const toggleButton = clickEvent.currentTarget;
        setEditorExpanded(findRuleItem(toggleButton), toggleButton.getAttribute('aria-expanded') !== 'true');
    }

    collapseEditor(clickEvent) {
        const ruleItem = findRuleItem(clickEvent.currentTarget);
        setEditorExpanded(ruleItem, false);
        ruleItem.querySelector('[data-time-rule-action="toggle-editor"]').focus();
    }

    addRule() {
        const ruleItem = this.insertRule(false);
        this.addSlot(ruleItem);
        focusFirstField(ruleItem);
        this.finishEdit();
    }

    addRuleFromPreset(clickEvent) {
        const preset = this.buildPreset(clickEvent.params.preset);
        const ruleItem = this.insertRule(preset.isPlacedFirst);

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
        this.showTimeSlotsSectionForMode(ruleItem, preset.mode);

        for (const [startTime, endTime] of preset.timeSlots) {
            const slotItem = this.addSlot(ruleItem);
            slotItem.querySelector('input[name$="[startTime]"]').value = formatPivotTimeInFrench(startTime);
            slotItem.querySelector('input[name$="[endTime]"]').value = formatPivotTimeInFrench(endTime);
        }
        this.refreshRuleSummary(ruleItem);

        ruleItem.scrollIntoView({ block: 'nearest' });
        ruleItem.querySelector('[data-time-rule-action="toggle-editor"]').focus();
        this.finishEdit();
    }

    removeRule(clickEvent) {
        const ruleItem = findRuleItem(clickEvent.currentTarget);
        const placeholderPrototype = this.element.querySelector('[data-removed-time-rule-prototype]');
        const placeholder = cloneFromPrototype(placeholderPrototype, '[data-removed-time-rule]');

        ruleItem.replaceWith(placeholder);
        removedRuleByPlaceholder.set(placeholder, ruleItem);
        this.renumberRulesAndSlots();

        placeholder.querySelector('[data-time-rule-action="restore-rule"]').focus();
        this.finishEdit();
    }

    restoreRule(clickEvent) {
        const placeholder = clickEvent.currentTarget.closest('[data-removed-time-rule]');
        const ruleItem = removedRuleByPlaceholder.get(placeholder);

        // A checked radio button inserted with the name of another rule would uncheck the mode of that rule.
        rewriteIndexedAttributes(ruleItem, RULE_INDEX_PATTERN, this.listRules().length);

        placeholder.replaceWith(ruleItem);
        removedRuleByPlaceholder.delete(placeholder);
        this.renumberRulesAndSlots();

        ruleItem.querySelector('[data-time-rule-action="toggle-editor"]').focus();
        this.finishEdit();
    }

    moveRule(clickEvent) {
        const moveButton = clickEvent.currentTarget;
        const ruleItem = findRuleItem(moveButton);
        const rules = this.listRules();
        const ruleIndex = rules.indexOf(ruleItem);

        let neighbourRule;
        let oppositeAction;
        switch (clickEvent.params.direction) {
            case 'up':
                neighbourRule = rules[ruleIndex - 1];
                neighbourRule?.before(ruleItem);
                oppositeAction = 'move-down';
                break;
            case 'down':
                neighbourRule = rules[ruleIndex + 1];
                neighbourRule?.after(ruleItem);
                oppositeAction = 'move-up';
                break;
            default:
                throw new Error(`Unknown time rule move direction "${clickEvent.params.direction}"`);
        }

        if (neighbourRule) {
            this.renumberRulesAndSlots();
        }
        focusMovedRuleButton(moveButton, oppositeAction);
        this.finishEdit();
    }

    applyWeekdayShortcut(clickEvent) {
        const ruleItem = findRuleItem(clickEvent.currentTarget);

        applyWeekdayShortcut(ruleItem, clickEvent.currentTarget);
        this.refreshRuleAfterAnEdit(ruleItem);
        this.finishEdit();
    }

    addTimeSlot(clickEvent) {
        const ruleItem = findRuleItem(clickEvent.currentTarget);

        this.markRuleAsModified(ruleItem);
        focusFirstField(this.addSlot(ruleItem));
        this.finishEdit();
    }

    removeTimeSlot(clickEvent) {
        const slotItem = clickEvent.currentTarget.closest('[data-time-slot]');
        const ruleItem = findRuleItem(slotItem);

        removeItemAndFocusNeighbour(
            slotItem,
            listSlots(ruleItem),
            () => this.renumberRulesAndSlots(),
            ruleItem.querySelector('[data-time-rule-action="add-slot"]'),
        );
        this.markRuleAsModified(ruleItem);
        this.finishEdit();
    }

    // A text field fires `change` on the mousedown of the next click: refreshing the summary at each key press keeps the
    // header from growing at that moment, which would move the clicked control away before the mouseup.
    refreshRuleAfterInput(inputEvent) {
        const ruleItem = findRuleItem(inputEvent.target);
        if (!ruleItem) {
            return;
        }

        this.refreshRuleAfterAnEdit(ruleItem);
    }

    refreshRuleAfterChange(changeEvent) {
        this.refreshRuleOfChangedField(changeEvent.target);
    }

    refreshRuleOfChangedField(changedField) {
        const ruleItem = findRuleItem(changedField);
        if (!ruleItem) {
            return;
        }

        if (changedField.matches(TIME_FIELD_SELECTOR)) {
            changedField.value = formatPivotTimeInFrench(normalizeTimeInput(changedField.value));
        }

        synchronizeFrenchHolidayCheckboxes(ruleItem, changedField);
        refreshWeekdayShortcutStates(ruleItem);
        this.refreshRuleAfterAnEdit(ruleItem);

        const isModeRadioButton = changedField.matches('input[type="radio"][name$="[mode]"]');
        if (isModeRadioButton) {
            this.showTimeSlotsSectionForMode(ruleItem, changedField.value);
        }
    }

    // What is typed in the entry field does not change the rule until it is added, but saving would add it, so it is a change of the form.
    keepDateEntryEditsAside(editEvent) {
        const entryInput = editEvent.target.closest('[data-date-entry-input]');
        if (!entryInput) {
            return;
        }

        editEvent.stopPropagation();
        if (editEvent.type === 'input') {
            clearDateEntryError(findRuleItem(entryInput));
        }
        if (entryInput.value.trim() !== '') {
            announceFormEdited(entryInput.form);
        }
    }

    removeDateTag(clickEvent) {
        const removeButton = clickEvent.target.closest('[data-date-tag-remove]');
        if (!removeButton) {
            return;
        }

        removeDate(findRuleItem(removeButton), removeButton);
    }

    toggleDateEntry(clickEvent) {
        const toggleButton = clickEvent.currentTarget;

        toggleDateEntry(findRuleItem(toggleButton), toggleButton);
    }

    confirmDateEntry(clickEvent) {
        addTypedDate(findRuleItem(clickEvent.currentTarget));
    }

    handleDateEntryKeydown(keydownEvent) {
        const ruleItem = findRuleItem(keydownEvent.currentTarget);

        if (keydownEvent.key === 'Enter') {
            keydownEvent.preventDefault();
            addTypedDate(ruleItem);
            return;
        }

        if (keydownEvent.key === 'Escape') {
            keydownEvent.preventDefault();
            collapseDateEntry(ruleItem);
        }
    }

    // A date typed but not added yet is saved as if `Ajouter` had been clicked; a date `Ajouter` refuses stops the save.
    // Turbo listens to submit after this action, and sends nothing when the event is cancelled.
    addDatesLeftInEntryBeforeSubmit(submitEvent) {
        const rulesWithDateLeftInEntry = Array.from(submitEvent.target.querySelectorAll('[data-time-rule]')).filter(hasDateLeftInEntry);

        for (const ruleItem of rulesWithDateLeftInEntry) {
            const isDateAdded = addTypedDate(ruleItem);
            if (!isDateAdded) {
                submitEvent.preventDefault();
                revealDateEntry(ruleItem);
                return;
            }
        }
    }

    revealFoldedEditor(revealEvent) {
        const foldedEditor = revealEvent.target.closest('[data-time-rule-editor][hidden]');
        if (foldedEditor) {
            setEditorExpanded(findRuleItem(foldedEditor), true);
        }
    }
}
