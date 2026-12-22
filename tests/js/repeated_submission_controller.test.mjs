import assert from 'node:assert/strict';
import { before, beforeEach, test } from 'node:test';

import { replaceStimulusWithAStub } from './support/stimulus_stub.mjs';

const SUBMISSION_ANSWERED = { success: true, fetchResponse: {} };
const SUBMISSION_REFUSED = { success: false, fetchResponse: {} };
const NETWORK_FAILURE = { success: false, error: new TypeError('Failed to fetch') };

let RepeatedSubmissionController;
let controller;

before(async () => {
    replaceStimulusWithAStub();
    ({ default: RepeatedSubmissionController } = await import('../../assets/admin/repeated_submission_controller.js'));
});

beforeEach((testContext) => {
    testContext.mock.timers.enable({ apis: ['setTimeout'] });
    globalThis.window = { setTimeout: globalThis.setTimeout };
    controller = new RepeatedSubmissionController();
});

function createForm({ isBeingSent = false } = {}) {
    return { getAttribute: (name) => (name === 'aria-busy' && isBeingSent ? 'true' : null) };
}

function isSubmissionRefused(form) {
    const calls = [];
    controller.refuse({
        target: form,
        preventDefault: () => calls.push('preventDefault'),
        stopImmediatePropagation: () => calls.push('stopImmediatePropagation'),
    });
    assert.ok(calls.length === 0 || calls.length === 2);

    return calls.length === 2;
}

test('a form is sent when nothing was sent before', () => {
    assert.equal(isSubmissionRefused(createForm()), false);
});

test('a form is not sent again while its request is running', () => {
    assert.equal(isSubmissionRefused(createForm({ isBeingSent: true })), true);
});

for (const [description, detail] of [['accepted', SUBMISSION_ANSWERED], ['refused', SUBMISSION_REFUSED]]) {
    test(`a form the server ${description} is not sent again before the next page, and another form is`, () => {
        const form = createForm();

        controller.waitForTheNextPage({ target: form, detail });

        assert.equal(isSubmissionRefused(form), true);
        assert.equal(isSubmissionRefused(createForm()), false);
    });
}

test('a form whose request failed can be sent again at once', () => {
    const form = createForm();

    controller.waitForTheNextPage({ target: form, detail: NETWORK_FAILURE });

    assert.equal(isSubmissionRefused(form), false);
});

test('a form whose next page never comes can be sent again after two seconds', (testContext) => {
    const form = createForm();
    controller.waitForTheNextPage({ target: form, detail: SUBMISSION_ANSWERED });

    testContext.mock.timers.tick(1999);
    assert.equal(isSubmissionRefused(form), true);

    testContext.mock.timers.tick(1);
    assert.equal(isSubmissionRefused(form), false);
});

test('the end of the wait of a form does not free another one answered later', (testContext) => {
    const firstForm = createForm();
    const secondForm = createForm();
    controller.waitForTheNextPage({ target: firstForm, detail: SUBMISSION_ANSWERED });
    testContext.mock.timers.tick(1500);
    controller.waitForTheNextPage({ target: secondForm, detail: SUBMISSION_ANSWERED });

    testContext.mock.timers.tick(500);

    assert.equal(isSubmissionRefused(firstForm), false);
    assert.equal(isSubmissionRefused(secondForm), true);
});
