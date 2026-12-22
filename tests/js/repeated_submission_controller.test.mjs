import assert from 'node:assert/strict';
import { before, beforeEach, test } from 'node:test';

import { runPendingPromises } from './support/fake_browser.mjs';
import { replaceStimulusWithAStub } from './support/stimulus_stub.mjs';

let RepeatedSubmissionController;
let controller;

before(async () => {
    replaceStimulusWithAStub();
    ({ default: RepeatedSubmissionController } = await import('../../assets/admin/repeated_submission_controller.js'));
});

beforeEach(() => {
    controller = new RepeatedSubmissionController();
});

function createForm({ isBeingSent = false } = {}) {
    return { getAttribute: (name) => (name === 'aria-busy' && isBeingSent ? 'true' : null) };
}

function isSubmissionRefused(form) {
    let isDefaultPrevented = false;
    let isPropagationStopped = false;
    controller.refuse({
        target: form,
        preventDefault: () => {
            isDefaultPrevented = true;
        },
        stopImmediatePropagation: () => {
            isPropagationStopped = true;
        },
    });
    assert.equal(isPropagationStopped, isDefaultPrevented);

    return isDefaultPrevented;
}

async function receiveAnswer(form, responseHTML) {
    controller.waitForTheNextPage({ target: form, detail: { fetchResponse: { responseHTML } } });
    await runPendingPromises();
}

test('a form is sent when nothing was sent before', () => {
    assert.equal(isSubmissionRefused(createForm()), false);
});

test('a form is not sent again while its request is running', () => {
    assert.equal(isSubmissionRefused(createForm({ isBeingSent: true })), true);
});

test('a form is not sent again between its answer and the page of that answer, and another form is', async () => {
    const form = createForm();

    controller.waitForTheNextPage({ target: form, detail: { fetchResponse: { responseHTML: new Promise(() => {}) } } });
    assert.equal(isSubmissionRefused(form), true);
    assert.equal(isSubmissionRefused(createForm()), false);

    await receiveAnswer(form, Promise.resolve('<html></html>'));
    assert.equal(isSubmissionRefused(form), true);
});

test('a form whose request failed can be sent again', () => {
    const form = createForm();

    controller.waitForTheNextPage({ target: form, detail: { success: false, error: new TypeError('Failed to fetch') } });

    assert.equal(isSubmissionRefused(form), false);
});

test('a form whose answer shows no page can be sent again', async () => {
    const form = createForm();

    await receiveAnswer(form, Promise.resolve(undefined));
    assert.equal(isSubmissionRefused(form), false);

    await receiveAnswer(form, Promise.reject(new TypeError('network error')));
    assert.equal(isSubmissionRefused(form), false);
});

test('a form can be sent again once the user refused to leave the page, not when the visit goes on', async () => {
    const form = createForm();
    await receiveAnswer(form, Promise.resolve('<html></html>'));

    controller.acceptAgainWhenVisitIsCancelled({ defaultPrevented: false });
    assert.equal(isSubmissionRefused(form), true);

    controller.acceptAgainWhenVisitIsCancelled({ defaultPrevented: true });
    assert.equal(isSubmissionRefused(form), false);
});
