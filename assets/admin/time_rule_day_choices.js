export const WEEKDAY_CHECKBOX_SELECTOR = 'input[type="checkbox"][name$="[weekdays][]"]';
export const FRENCH_HOLIDAY_CHECKBOX_SELECTOR = 'input[type="checkbox"][name$="[holidays][]"]';
const WEEKDAY_SHORTCUT_SELECTOR = '[data-weekday-shortcut-days]';
const ALL_FRENCH_HOLIDAYS_CHECKBOX_SELECTOR = 'input[type="checkbox"][name$="[allFrenchHolidays]"]';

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

export function checkWeekdays(ruleItem, weekdays) {
    ruleItem.querySelectorAll(WEEKDAY_CHECKBOX_SELECTOR).forEach((weekdayCheckbox) => {
        weekdayCheckbox.checked = weekdays.includes(weekdayCheckbox.value);
    });
}

export function applyWeekdayShortcut(ruleItem, shortcutButton) {
    const isActiveShortcut = isShortcutActive(ruleItem, shortcutButton);
    checkWeekdays(ruleItem, isActiveShortcut ? [] : readShortcutWeekdays(shortcutButton));
    refreshWeekdayShortcutStates(ruleItem);
}

function listFrenchHolidayCheckboxes(ruleItem) {
    return Array.from(ruleItem.querySelectorAll(FRENCH_HOLIDAY_CHECKBOX_SELECTOR));
}

export function areEveryFrenchHolidayChecked(ruleItem) {
    return listFrenchHolidayCheckboxes(ruleItem).every((holidayCheckbox) => holidayCheckbox.checked);
}

function refreshAllFrenchHolidaysCheckbox(ruleItem) {
    const allFrenchHolidaysCheckbox = ruleItem.querySelector(ALL_FRENCH_HOLIDAYS_CHECKBOX_SELECTOR);
    const holidayCheckboxes = listFrenchHolidayCheckboxes(ruleItem);
    const checkedHolidaysCount = holidayCheckboxes.filter((holidayCheckbox) => holidayCheckbox.checked).length;

    allFrenchHolidaysCheckbox.checked = checkedHolidaysCount === holidayCheckboxes.length;
    allFrenchHolidaysCheckbox.indeterminate = checkedHolidaysCount > 0 && checkedHolidaysCount < holidayCheckboxes.length;
}

function setEveryFrenchHoliday(ruleItem, isChecked) {
    listFrenchHolidayCheckboxes(ruleItem).forEach((holidayCheckbox) => {
        holidayCheckbox.checked = isChecked;
    });
}

export function checkEveryFrenchHoliday(ruleItem) {
    setEveryFrenchHoliday(ruleItem, true);
    refreshAllFrenchHolidaysCheckbox(ruleItem);
}

export function synchronizeFrenchHolidayCheckboxes(ruleItem, changedCheckbox) {
    if (changedCheckbox.matches(ALL_FRENCH_HOLIDAYS_CHECKBOX_SELECTOR)) {
        setEveryFrenchHoliday(ruleItem, changedCheckbox.checked);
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
        setEveryFrenchHoliday(ruleItem, true);
    }
    refreshAllFrenchHolidaysCheckbox(ruleItem);
    refreshWeekdayShortcutStates(ruleItem);
}
