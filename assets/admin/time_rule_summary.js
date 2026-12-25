// `\s` holds U+FEFF in JavaScript and U+0085 and U+180E in PCRE: all three are listed, here and on the server.
export const SPACE_CHARACTERS = '\\s\\u0085\\u180E\\uFEFF';
const OPTIONAL_SPACES = `[${SPACE_CHARACTERS}]*`;
const HOURS_WITH_SEPARATOR_PATTERN = new RegExp(`^${OPTIONAL_SPACES}([0-9]{1,2})(?:${OPTIONAL_SPACES}[hH:]${OPTIONAL_SPACES}([0-9]{2})?)?${OPTIONAL_SPACES}$`);
const HOURS_AND_MINUTES_WITHOUT_SEPARATOR_PATTERN = new RegExp(`^${OPTIONAL_SPACES}([0-9]{1,2})([0-9]{2})${OPTIONAL_SPACES}$`);
const LAST_HOUR = 23;
const LAST_MINUTE = 59;

const ANNUAL_DATE_PATTERN = /^(\d{1,2})\/(\d{1,2})$/;
const FULL_DATE_PATTERN = /^(\d{1,2})\/(\d{1,2})\/(\d{4})$/;

const MINIMUM_CONSECUTIVE_WEEKDAYS_FOR_A_RANGE = 3;

const DAY_LIST_SEPARATOR_PATTERN = new RegExp(`[${SPACE_CHARACTERS},]+`);

const PIVOT_TIME_PATTERN = /^(\d{2}):(\d{2})$/;

export function normalizeTimeInput(time) {
    const matches = time.match(HOURS_WITH_SEPARATOR_PATTERN) ?? time.match(HOURS_AND_MINUTES_WITHOUT_SEPARATOR_PATTERN);
    if (matches === null) {
        return time;
    }

    const hours = Number(matches[1]);
    const minutes = Number(matches[2] ?? 0);
    if (hours > LAST_HOUR || minutes > LAST_MINUTE) {
        return time;
    }

    return `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
}

/**
 * Rewrites `08:30` as `8h30`, `08:00` as `8h` and `00:00` as `0h`, and returns any other value as given.
 * Same rule as FrenchHourFormatter::formatPivotTime().
 */
export function formatPivotTimeInFrench(pivotTime) {
    const matches = pivotTime.match(PIVOT_TIME_PATTERN);
    if (matches === null) {
        return pivotTime;
    }

    const hours = Number(matches[1]);
    const minutes = matches[2] === '00' ? '' : matches[2];

    return `${hours}h${minutes}`;
}

function joinWithCommasAndAnd(parts) {
    if (parts.length <= 1) {
        return parts.join('');
    }

    const allPartsButLast = parts.slice(0, -1);
    const lastPart = parts[parts.length - 1];

    return `${allPartsButLast.join(', ')} et ${lastPart}`;
}

function describeMode(mode, timeRuleModes, completeTimeSlots) {
    switch (mode) {
        case timeRuleModes.timeSlots:
            return joinWithCommasAndAnd(completeTimeSlots.map((timeSlot) => `${formatPivotTimeInFrench(timeSlot.startTime)} à ${formatPivotTimeInFrench(timeSlot.endTime)}`));
        case timeRuleModes.openAllDay:
            return 'ouvert toute la journée';
        case timeRuleModes.closedAllDay:
            return 'fermé';
        default:
            throw new Error(`Unknown time rule mode "${mode}"`);
    }
}

function groupConsecutiveCheckedWeekdays(weekdays) {
    const groups = [];
    let currentGroup = [];

    for (const weekday of weekdays) {
        if (weekday.isChecked) {
            currentGroup.push(weekday);
            continue;
        }

        if (currentGroup.length > 0) {
            groups.push(currentGroup);
            currentGroup = [];
        }
    }

    if (currentGroup.length > 0) {
        groups.push(currentGroup);
    }

    return groups;
}

function describeWeekdays(weekdays) {
    const checkedWeekdaysCount = weekdays.filter((weekday) => weekday.isChecked).length;
    if (checkedWeekdaysCount === 0) {
        return [];
    }

    if (checkedWeekdaysCount === weekdays.length) {
        return ['tous les jours'];
    }

    const descriptions = [];
    for (const consecutiveWeekdays of groupConsecutiveCheckedWeekdays(weekdays)) {
        const firstWeekdayLabel = consecutiveWeekdays[0].label.toLowerCase();
        const lastWeekdayLabel = consecutiveWeekdays[consecutiveWeekdays.length - 1].label.toLowerCase();

        if (consecutiveWeekdays.length >= MINIMUM_CONSECUTIVE_WEEKDAYS_FOR_A_RANGE) {
            descriptions.push(`du ${firstWeekdayLabel} au ${lastWeekdayLabel}`);
            continue;
        }

        for (const weekday of consecutiveWeekdays) {
            descriptions.push(weekday.label.toLowerCase());
        }
    }

    return descriptions;
}

function compareSortKeys([, firstSortKey], [, secondSortKey]) {
    if (firstSortKey === secondSortKey) {
        return 0;
    }

    return firstSortKey < secondSortKey ? -1 : 1;
}

function listDatesInChronologicalOrder(sortKeyByDate) {
    return Array.from(sortKeyByDate.entries()).sort(compareSortKeys).map(([date]) => date);
}

export function splitTypedDates(typedDates) {
    return typedDates.split(DAY_LIST_SEPARATOR_PATTERN).filter((typedDate) => typedDate !== '');
}

/**
 * Reads `1/5` as the annual date `01/05` and `4/1/2026` as the precise date `04/01/2026`.
 * `year` is null for an annual date. Returns null for any other text.
 */
export function parseTypedDate(typedDate) {
    const fullDateMatches = typedDate.match(FULL_DATE_PATTERN);
    if (fullDateMatches !== null) {
        const [day, month, year] = fullDateMatches.slice(1).map((datePart) => datePart.padStart(2, '0'));

        return { day, month, year, text: `${day}/${month}/${year}`, sortKey: `${year}-${month}-${day}` };
    }

    const annualDateMatches = typedDate.match(ANNUAL_DATE_PATTERN);
    if (annualDateMatches !== null) {
        const [day, month] = annualDateMatches.slice(1).map((datePart) => datePart.padStart(2, '0'));

        return { day, month, year: null, text: `${day}/${month}`, sortKey: `${month}-${day}` };
    }

    return null;
}

/**
 * Same order as the server saves the dates: the annual dates, then the precise dates, each chronological, no duplicate.
 */
export function normalizeTypedDates(typedDates) {
    const annualSortKeys = new Map();
    const preciseSortKeys = new Map();
    const unreadableDates = new Set();

    for (const typedDate of typedDates) {
        const date = parseTypedDate(typedDate);
        if (date === null) {
            unreadableDates.add(typedDate);
            continue;
        }

        const sortKeysOfItsKind = date.year === null ? annualSortKeys : preciseSortKeys;
        sortKeysOfItsKind.set(date.text, date.sortKey);
    }

    return {
        readableDates: [...listDatesInChronologicalOrder(annualSortKeys), ...listDatesInChronologicalOrder(preciseSortKeys)],
        unreadableDates: Array.from(unreadableDates),
    };
}

function describeDates(typedDates) {
    const { readableDates, unreadableDates } = normalizeTypedDates(typedDates);

    return [...readableDates, ...unreadableDates];
}

/**
 * Port of TimeRuleSummaryFormatter::summarize() for a rule read from the form fields.
 * Returns null when there is nothing to summarize yet.
 *
 * `weekdays` lists the seven weekdays in week order, `{ label, isChecked }`.
 * `dates` are the typed tokens of the one dates field. `mode` is the checked mode value or null.
 * `timeSlots` lists `{ startTime, endTime }`.
 * `timeRuleModes` gives the value of each mode, `{ timeSlots, openAllDay, closedAllDay }`, as the server defines them.
 */
export function summarizeRule({ weekdays, includesAllFrenchHolidays, holidayNames, dates, mode, timeSlots }, timeRuleModes) {
    const dayDescriptions = [
        ...describeWeekdays(weekdays),
        ...(includesAllFrenchHolidays ? ['jours fériés'] : []),
        ...holidayNames,
        ...describeDates(dates),
    ];
    if (dayDescriptions.length === 0 || mode === null) {
        return null;
    }

    const completeTimeSlots = timeSlots.filter((timeSlot) => timeSlot.startTime !== '' && timeSlot.endTime !== '');
    if (mode === timeRuleModes.timeSlots && completeTimeSlots.length === 0) {
        return null;
    }

    const summary = `${joinWithCommasAndAnd(dayDescriptions)} : ${describeMode(mode, timeRuleModes, completeTimeSlots)}`;

    return summary.charAt(0).toUpperCase() + summary.slice(1);
}
