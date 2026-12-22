import assert from 'node:assert/strict';
import { before, test } from 'node:test';

import { replaceStimulusWithAStub } from './support/stimulus_stub.mjs';

let ConfirmationDialogController;

before(async () => {
    replaceStimulusWithAStub();
    ({ default: ConfirmationDialogController } = await import('../../assets/admin/confirmation_dialog_controller.js'));
});

function isKeySwallowed({ isDialogOpen, ...pressedKey }) {
    const controller = new ConfirmationDialogController();
    controller.dialogTarget = { open: isDialogOpen };
    const calls = [];
    controller.swallowSaveShortcut({
        ctrlKey: false,
        metaKey: false,
        altKey: false,
        shiftKey: false,
        ...pressedKey,
        preventDefault: () => calls.push('preventDefault'),
        stopImmediatePropagation: () => calls.push('stopImmediatePropagation'),
    });
    assert.ok(calls.length === 0 || calls.length === 2);

    return calls.length === 2;
}

test('the save shortcut reaches neither the form nor the browser while the window is open', () => {
    assert.equal(isKeySwallowed({ isDialogOpen: true, ctrlKey: true, key: 's' }), true);
    assert.equal(isKeySwallowed({ isDialogOpen: true, metaKey: true, key: 'S' }), true);
});

test('the save shortcut works when the window is closed', () => {
    assert.equal(isKeySwallowed({ isDialogOpen: false, ctrlKey: true, key: 's' }), false);
});

test('any other key works in the open window', () => {
    assert.equal(isKeySwallowed({ isDialogOpen: true, key: 's' }), false);
    assert.equal(isKeySwallowed({ isDialogOpen: true, key: 'Escape' }), false);
    assert.equal(isKeySwallowed({ isDialogOpen: true, ctrlKey: true, shiftKey: true, key: 's' }), false);
    assert.equal(isKeySwallowed({ isDialogOpen: true, ctrlKey: true, altKey: true, key: 's' }), false);
});
