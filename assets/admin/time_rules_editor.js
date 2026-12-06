const TIME_SLOTS_MODE_VALUE = 'time_slots';
const RULE_INDEX_PATTERN = /(\[timeRules\]\[|_timeRules_)(\d+|__rule__)(?=\]|_|$)/g;
const SLOT_INDEX_PATTERN = /(\[timeSlots\]\[|_timeSlots_)(\d+|__slot__)(?=\]|_|$)/g;
const INDEXED_ATTRIBUTE_NAMES = ['name', 'id', 'for', 'aria-describedby', 'aria-labelledby'];
const FIRST_FIELD_SELECTOR = 'input:not([type="hidden"]):not(:disabled)';

function findRuleList() {
    return document.querySelector('[data-time-rule-list]');
}

function listRules() {
    return Array.from(findRuleList().querySelectorAll(':scope > [data-time-rule]'));
}

function listSlots(ruleItem) {
    return Array.from(ruleItem.querySelectorAll('[data-time-slot-list] > [data-time-slot]'));
}

function rewriteIndexedAttributes(rootElement, indexPattern, newIndex) {
    const elements = [rootElement, ...rootElement.querySelectorAll('*')];

    for (const element of elements) {
        for (const attributeName of INDEXED_ATTRIBUTE_NAMES) {
            const attributeValue = element.getAttribute(attributeName);
            if (attributeValue === null) {
                continue;
            }

            const rewrittenValue = attributeValue.replace(indexPattern, `$1${newIndex}`);
            if (rewrittenValue !== attributeValue) {
                element.setAttribute(attributeName, rewrittenValue);
            }
        }
    }
}

function cloneFromPrototype(prototypeTemplate, itemSelector) {
    const prototypeContent = document.importNode(prototypeTemplate.content, true);

    return prototypeContent.querySelector(itemSelector);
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

function focusFirstField(containerElement) {
    containerElement.querySelector(FIRST_FIELD_SELECTOR)?.focus();
}

function addSlot(ruleItem) {
    const slotPrototype = ruleItem.querySelector('[data-time-slot-prototype]');
    const slotItem = cloneFromPrototype(slotPrototype, '[data-time-slot]');
    rewriteIndexedAttributes(slotItem, RULE_INDEX_PATTERN, listRules().indexOf(ruleItem));

    ruleItem.querySelector('[data-time-slot-list]').append(slotItem);
    renumberRulesAndSlots();
    focusFirstField(slotItem);
}

function addRule() {
    const rulePrototype = document.querySelector('[data-time-rule-prototype]');
    const ruleItem = cloneFromPrototype(rulePrototype, '[data-time-rule]');

    findRuleList().append(ruleItem);
    renumberRulesAndSlots();
    addSlot(ruleItem);
    focusFirstField(ruleItem);
}

function removeRule(ruleItem) {
    const rules = listRules();
    const removedRuleIndex = rules.indexOf(ruleItem);
    const neighbourRule = rules[removedRuleIndex + 1] ?? rules[removedRuleIndex - 1];

    ruleItem.remove();
    renumberRulesAndSlots();

    if (neighbourRule) {
        focusFirstField(neighbourRule);
        return;
    }
    document.querySelector('[data-time-rule-action="add-rule"]').focus();
}

function moveRule(ruleItem, direction) {
    const siblingRule = direction === 'up' ? ruleItem.previousElementSibling : ruleItem.nextElementSibling;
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
    const slots = listSlots(ruleItem);
    const removedSlotIndex = slots.indexOf(slotItem);
    const neighbourSlot = slots[removedSlotIndex + 1] ?? slots[removedSlotIndex - 1];

    slotItem.remove();
    renumberRulesAndSlots();

    if (neighbourSlot) {
        focusFirstField(neighbourSlot);
        return;
    }
    ruleItem.querySelector('[data-time-rule-action="add-slot"]').focus();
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

document.addEventListener('click', (clickEvent) => {
    const actionButton = clickEvent.target.closest('button[data-time-rule-action]');
    if (!actionButton) {
        return;
    }

    const ruleItem = actionButton.closest('[data-time-rule]');

    switch (actionButton.dataset.timeRuleAction) {
        case 'add-rule':
            addRule();
            break;
        case 'remove-rule':
            removeRule(ruleItem);
            break;
        case 'move-up':
            moveRule(ruleItem, 'up');
            focusMovedRuleButton(actionButton);
            break;
        case 'move-down':
            moveRule(ruleItem, 'down');
            focusMovedRuleButton(actionButton);
            break;
        case 'add-slot':
            addSlot(ruleItem);
            break;
        case 'remove-slot':
            removeSlot(actionButton.closest('[data-time-slot]'));
            break;
        default:
            return;
    }

    hideOutdatedSavedFeedback();
});

document.addEventListener('change', (changeEvent) => {
    const changedField = changeEvent.target;
    const ruleItem = changedField.closest('[data-time-rule]');
    if (!ruleItem) {
        return;
    }

    hideOutdatedSavedFeedback();

    const isModeRadioButton = changedField.matches('input[type="radio"][name$="[mode]"]');
    if (!isModeRadioButton) {
        return;
    }

    ruleItem.querySelector('[data-time-slots-section]').hidden = changedField.value !== TIME_SLOTS_MODE_VALUE;
});
