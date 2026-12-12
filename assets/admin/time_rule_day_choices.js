const WEEKDAY_CHECKBOX_SELECTOR = 'input[type="checkbox"][name$="[weekdays][]"]';
const WEEKDAY_SHORTCUT_SELECTOR = '[data-weekday-shortcut-days]';
const ALL_FRENCH_HOLIDAYS_CHECKBOX_SELECTOR = 'input[type="checkbox"][name$="[allFrenchHolidays]"]';
const FRENCH_HOLIDAY_CHECKBOX_SELECTOR = 'input[type="checkbox"][name$="[holidays][]"]';

function listCheckedWeekdays(ruleItem) {
    return Array.from(ruleItem.querySelectorAll(WEEKDAY_CHECKBOX_SELECTOR))
        .filter((weekdayCheckbox) => weekdayCheckbox.checked)
        .map((weekdayCheckbox) => weekdayCheckbox.value);
}

function readShortcutWeekdays(shortcutButton) {
    return shortcutButton.dataset.weekdayShortcutDays.split(',');
}

function isShortcutActive(ruleItem, shortcutButton) {
    const shortcutWeekdays = readShortcutWeekdays(shortcutButton);
    const checkedWeekdays = listCheckedWeekdays(ruleItem);

    return checkedWeekdays.length === shortcutWeekdays.length
        && shortcutWeekdays.every((weekday) => checkedWeekdays.includes(weekday));
}

export function refreshWeekdayShortcutStates(ruleItem) {
    ruleItem.querySelectorAll(WEEKDAY_SHORTCUT_SELECTOR).forEach((shortcutButton) => {
        shortcutButton.setAttribute('aria-pressed', String(isShortcutActive(ruleItem, shortcutButton)));
    });
}

export function applyWeekdayShortcut(ruleItem, shortcutButton) {
    const isActiveShortcut = isShortcutActive(ruleItem, shortcutButton);
    const shortcutWeekdays = readShortcutWeekdays(shortcutButton);

    ruleItem.querySelectorAll(WEEKDAY_CHECKBOX_SELECTOR).forEach((weekdayCheckbox) => {
        weekdayCheckbox.checked = !isActiveShortcut && shortcutWeekdays.includes(weekdayCheckbox.value);
    });
    refreshWeekdayShortcutStates(ruleItem);
}

function listFrenchHolidayCheckboxes(ruleItem) {
    return Array.from(ruleItem.querySelectorAll(FRENCH_HOLIDAY_CHECKBOX_SELECTOR));
}

export function areEveryFrenchHolidayChecked(ruleItem) {
    return listFrenchHolidayCheckboxes(ruleItem).every((holidayCheckbox) => holidayCheckbox.checked);
}

export function refreshAllFrenchHolidaysCheckbox(ruleItem) {
    const allFrenchHolidaysCheckbox = ruleItem.querySelector(ALL_FRENCH_HOLIDAYS_CHECKBOX_SELECTOR);
    const holidayCheckboxes = listFrenchHolidayCheckboxes(ruleItem);
    const checkedHolidaysCount = holidayCheckboxes.filter((holidayCheckbox) => holidayCheckbox.checked).length;

    allFrenchHolidaysCheckbox.checked = checkedHolidaysCount === holidayCheckboxes.length;
    allFrenchHolidaysCheckbox.indeterminate = checkedHolidaysCount > 0 && checkedHolidaysCount < holidayCheckboxes.length;
}

export function checkEveryFrenchHoliday(ruleItem) {
    listFrenchHolidayCheckboxes(ruleItem).forEach((holidayCheckbox) => {
        holidayCheckbox.checked = true;
    });
    refreshAllFrenchHolidaysCheckbox(ruleItem);
}

export function synchronizeFrenchHolidayCheckboxes(ruleItem, changedCheckbox) {
    if (changedCheckbox.matches(ALL_FRENCH_HOLIDAYS_CHECKBOX_SELECTOR)) {
        listFrenchHolidayCheckboxes(ruleItem).forEach((holidayCheckbox) => {
            holidayCheckbox.checked = changedCheckbox.checked;
        });
        refreshAllFrenchHolidaysCheckbox(ruleItem);

        return;
    }

    if (changedCheckbox.matches(FRENCH_HOLIDAY_CHECKBOX_SELECTOR)) {
        refreshAllFrenchHolidaysCheckbox(ruleItem);
    }
}

export function showDayChoicesStates(ruleItem) {
    const allFrenchHolidaysCheckbox = ruleItem.querySelector(ALL_FRENCH_HOLIDAYS_CHECKBOX_SELECTOR);

    if (allFrenchHolidaysCheckbox.checked) {
        checkEveryFrenchHoliday(ruleItem);
    } else {
        refreshAllFrenchHolidaysCheckbox(ruleItem);
    }
    refreshWeekdayShortcutStates(ruleItem);
}
