import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

import { doesDateExist } from '../../assets/admin/time_rule_dates.js';
import { normalizeTimeInput, parseTypedDate, summarizeRule } from '../../assets/admin/time_rule_summary.js';

const fixture = JSON.parse(readFileSync(new URL('../Fixtures/time_rule_summaries.json', import.meta.url), 'utf8'));

for (const rule of fixture.summaries) {
    test(`summary of: ${rule.name}`, () => {
        const weekdays = fixture.weekdayLabels.map((label) => ({
            label,
            isChecked: rule.form.checkedWeekdays.includes(label),
        }));
        const timeSlots = rule.form.timeSlots.map((timeSlot) => ({
            startTime: normalizeTimeInput(timeSlot.startTime),
            endTime: normalizeTimeInput(timeSlot.endTime),
        }));

        const summary = summarizeRule({
            weekdays,
            includesAllFrenchHolidays: rule.form.includesAllFrenchHolidays,
            holidayNames: rule.form.holidayNames,
            dates: rule.form.dates,
            mode: rule.mode,
            timeSlots,
        }, fixture.timeRuleModes);

        assert.equal(summary, rule.summary);
        assert.deepEqual(timeSlots, rule.timeSlots);
    });
}

test('a rule with a checked day and no checked mode has no summary yet', () => {
    const weekdays = fixture.weekdayLabels.map((label) => ({ label, isChecked: label === 'Lundi' }));

    const summary = summarizeRule({
        weekdays,
        includesAllFrenchHolidays: false,
        holidayNames: [],
        dates: [],
        mode: null,
        timeSlots: [],
    }, fixture.timeRuleModes);

    assert.equal(summary, null);
});

for (const timeInput of fixture.timeInputs) {
    test(`time typed as "${timeInput.typed}"`, () => {
        assert.equal(normalizeTimeInput(timeInput.typed), timeInput.normalized);
    });
}

for (const typedDate of fixture.typedDates) {
    test(`date typed as "${typedDate.typed}" ${typedDate.exists ? 'exists' : 'does not exist'}`, () => {
        assert.equal(doesDateExist(parseTypedDate(typedDate.typed)), typedDate.exists);
    });
}

test('a day skipped by the time zone of the browser still exists, as on the server', () => {
    const timeZoneBeforeTest = process.env.TZ;
    process.env.TZ = 'Pacific/Apia';
    try {
        assert.equal(doesDateExist(parseTypedDate('30/12/2011')), true);
    } finally {
        if (timeZoneBeforeTest === undefined) {
            delete process.env.TZ;
        } else {
            process.env.TZ = timeZoneBeforeTest;
        }
    }
});
