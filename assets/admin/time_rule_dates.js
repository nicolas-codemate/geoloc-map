import { normalizeTypedDates, parseTypedDate, splitTypedDates } from './time_rule_summary.js';
import { announceFormEdited } from './form_edited_event.js';

export const DATES_FIELD_SELECTOR = 'input[name$="[dates]"]';
const DATE_LIST_ROW_SELECTOR = '[data-date-list-field]';
const LEAP_YEAR = 2000;
const ANNUAL_TAG_SUFFIX = ' · chaque année';
const PAST_TAG_SUFFIX = ' · passée';

const FORMAT_REFUSED_MESSAGE = 'Saisissez une date comme 24/12 ou 24/12/2025.';

function findTagsArea(ruleItem) {
    return ruleItem.querySelector('[data-date-tags-area]');
}

function findDatesField(ruleItem) {
    return ruleItem.querySelector(DATES_FIELD_SELECTOR);
}

function readDatesOfRule(ruleItem) {
    return normalizeTypedDates(splitTypedDates(findDatesField(ruleItem).value));
}

function doesDateExist({ day, month, year }) {
    const yearToCheck = year === null ? LEAP_YEAR : Number(year);
    const dayNumber = Number(day);
    const monthIndex = Number(month) - 1;

    const candidate = new Date(0);
    candidate.setFullYear(yearToCheck, monthIndex, dayNumber);

    return candidate.getFullYear() === yearToCheck && candidate.getMonth() === monthIndex && candidate.getDate() === dayNumber;
}

function isPreciseDateInThePast(date) {
    const today = new Date();
    today.setHours(0, 0, 0, 0);

    const preciseDate = new Date(0);
    preciseDate.setFullYear(Number(date.year), Number(date.month) - 1, Number(date.day));

    return preciseDate < today;
}

function describeTag(dateText) {
    const date = parseTypedDate(dateText);
    if (date.year === null) {
        return `${dateText}${ANNUAL_TAG_SUFFIX}`;
    }

    return isPreciseDateInThePast(date) ? `${dateText}${PAST_TAG_SUFFIX}` : dateText;
}

function buildTag(dateText) {
    const tag = document.createElement('li');
    tag.className = 'tag date-tag';

    const tagText = document.createElement('span');
    tagText.textContent = describeTag(dateText);

    const removeButton = document.createElement('button');
    removeButton.type = 'button';
    removeButton.className = 'quiet icon';
    removeButton.dataset.dateTagRemove = dateText;

    const visibleCross = document.createElement('span');
    visibleCross.setAttribute('aria-hidden', 'true');
    visibleCross.textContent = '×';
    const hiddenLabel = document.createElement('span');
    hiddenLabel.className = 'visually-hidden';
    hiddenLabel.textContent = `Retirer ${dateText}`;
    removeButton.append(visibleCross, hiddenLabel);

    tag.append(tagText, removeButton);

    return tag;
}

function renderTags(ruleItem) {
    const tags = readDatesOfRule(ruleItem).readableDates.map(buildTag);
    findTagsArea(ruleItem).querySelector('[data-date-tags]').replaceChildren(...tags);
}

function writeDatesToField(ruleItem, dateTexts) {
    findDatesField(ruleItem).value = dateTexts.join(', ');
    renderTags(ruleItem);
    findDatesField(ruleItem).dispatchEvent(new Event('input', { bubbles: true }));
}

function showEntryError(tagsArea, message) {
    const entryInput = tagsArea.querySelector('[data-date-entry-input]');
    tagsArea.querySelector('[data-date-entry-error]').textContent = message;
    if (message === '') {
        entryInput.removeAttribute('aria-invalid');
        return;
    }
    entryInput.setAttribute('aria-invalid', 'true');
}

function setEntryExpanded(tagsArea, isExpanded) {
    const entryInput = tagsArea.querySelector('[data-date-entry-input]');
    tagsArea.querySelector('[data-date-entry]').hidden = !isExpanded;
    tagsArea.querySelector('[data-date-entry-toggle]').setAttribute('aria-expanded', String(isExpanded));
    showEntryError(tagsArea, '');
    if (isExpanded) {
        entryInput.focus();
        return;
    }
    entryInput.value = '';
    tagsArea.querySelector('[data-date-entry-toggle]').focus();
}

function findRefusalMessage(date, currentDateTexts) {
    if (date === null) {
        return FORMAT_REFUSED_MESSAGE;
    }
    if (!doesDateExist(date)) {
        return `Le ${date.text} n'existe pas.`;
    }
    if (currentDateTexts.includes(date.text)) {
        return `Le ${date.text} est déjà dans la liste.`;
    }

    return null;
}

/**
 * Adds the date of the entry field to the list, as the `Ajouter` button does.
 * Returns false when the date is refused, with the message shown under the field.
 */
export function addTypedDate(ruleItem) {
    const tagsArea = findTagsArea(ruleItem);
    const entryInput = tagsArea.querySelector('[data-date-entry-input]');
    const currentDateTexts = readDatesOfRule(ruleItem).readableDates;

    const addedDate = parseTypedDate(entryInput.value.trim());

    const refusalMessage = findRefusalMessage(addedDate, currentDateTexts);
    if (refusalMessage !== null) {
        showEntryError(tagsArea, refusalMessage);
        entryInput.focus();
        return false;
    }

    writeDatesToField(ruleItem, normalizeTypedDates([...currentDateTexts, addedDate.text]).readableDates);
    entryInput.value = '';
    showEntryError(tagsArea, '');
    entryInput.focus();

    return true;
}

export function hasDateLeftInEntry(ruleItem) {
    return ruleItem.querySelector('[data-date-entry-input]').value.trim() !== '';
}

function removeDate(ruleItem, removeButton) {
    const removedDateText = removeButton.dataset.dateTagRemove;
    const dateTexts = readDatesOfRule(ruleItem).readableDates;
    const removedIndex = dateTexts.indexOf(removedDateText);

    writeDatesToField(ruleItem, dateTexts.filter((dateText) => dateText !== removedDateText));

    const tagsArea = findTagsArea(ruleItem);
    const remainingRemoveButtons = tagsArea.querySelectorAll('[data-date-tag-remove]');
    const buttonToFocus = remainingRemoveButtons[Math.min(removedIndex, remainingRemoveButtons.length - 1)];
    (buttonToFocus ?? tagsArea.querySelector('[data-date-entry-toggle]')).focus();
}

export function initializeDateTags(ruleItem) {
    const tagsArea = findTagsArea(ruleItem);
    const { unreadableDates } = readDatesOfRule(ruleItem);
    if (unreadableDates.length > 0) {
        return;
    }

    ruleItem.querySelector(DATE_LIST_ROW_SELECTOR).hidden = true;
    tagsArea.hidden = false;
    renderTags(ruleItem);
}

// What is typed in the entry field does not change the rule until it is added, but saving would add it, so it is a change of the form.
for (const eventName of ['input', 'change']) {
    document.addEventListener(eventName, (event) => {
        const entryInput = event.target.closest('[data-date-entry-input]');
        if (!entryInput) {
            return;
        }

        event.stopPropagation();
        if (event.type === 'input') {
            showEntryError(findTagsArea(entryInput.closest('[data-time-rule]')), '');
        }
        if (entryInput.value.trim() !== '') {
            announceFormEdited(entryInput.form);
        }
    }, true);
}

document.addEventListener('click', (clickEvent) => {
    const ruleItem = clickEvent.target.closest('[data-time-rule]');
    if (!ruleItem) {
        return;
    }

    const removeButton = clickEvent.target.closest('[data-date-tag-remove]');
    if (removeButton) {
        removeDate(ruleItem, removeButton);
        return;
    }

    const toggleButton = clickEvent.target.closest('[data-date-entry-toggle]');
    if (toggleButton) {
        const isExpanded = toggleButton.getAttribute('aria-expanded') === 'true';
        setEntryExpanded(findTagsArea(ruleItem), !isExpanded);
        return;
    }

    if (clickEvent.target.closest('[data-date-entry-confirm]')) {
        addTypedDate(ruleItem);
    }
});

document.addEventListener('keydown', (keydownEvent) => {
    const entryInput = keydownEvent.target.closest('[data-date-entry-input]');
    if (!entryInput) {
        return;
    }

    const ruleItem = entryInput.closest('[data-time-rule]');
    if (keydownEvent.key === 'Enter') {
        keydownEvent.preventDefault();
        addTypedDate(ruleItem);
        return;
    }

    if (keydownEvent.key === 'Escape') {
        keydownEvent.preventDefault();
        setEntryExpanded(findTagsArea(ruleItem), false);
    }
});
