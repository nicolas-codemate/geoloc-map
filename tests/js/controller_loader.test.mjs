import assert from 'node:assert/strict';
import { test } from 'node:test';

import { createPendingControllers } from '../../assets/admin/controller_loader.js';

class TimeRulesEditorController {}

function createApplicationRecordingRegistrations() {
    const registeredControllers = new Map();

    return {
        registeredControllers,
        register: (identifier, controllerClass) => registeredControllers.set(identifier, controllerClass),
    };
}

function createLoaderFailingItsFirstDownload(controllerClass) {
    const downloads = { count: 0 };
    const loadController = async () => {
        downloads.count += 1;
        if (downloads.count === 1) {
            throw new TypeError('Failed to fetch dynamically imported module');
        }

        return { default: controllerClass };
    };

    return { loadController, downloads };
}

test('a controller whose download failed is downloaded again the next time its identifier is used', async (testContext) => {
    testContext.mock.method(console, 'error', () => {});
    const application = createApplicationRecordingRegistrations();
    const timeRulesEditorLoader = createLoaderFailingItsFirstDownload(TimeRulesEditorController);
    const pendingControllers = createPendingControllers(application, { 'time-rules-editor': timeRulesEditorLoader.loadController });

    await pendingControllers.loadController('time-rules-editor');
    await pendingControllers.loadController('time-rules-editor');

    assert.equal(timeRulesEditorLoader.downloads.count, 2);
    assert.equal(application.registeredControllers.get('time-rules-editor'), TimeRulesEditorController);
    assert.equal(pendingControllers.hasPendingControllers(), false);
});

test('a controller used twice before its download ends is downloaded and registered once', async (testContext) => {
    const application = createApplicationRecordingRegistrations();
    const registerController = testContext.mock.method(application, 'register');
    const downloadTimeRulesEditor = testContext.mock.fn(async () => ({ default: TimeRulesEditorController }));
    const pendingControllers = createPendingControllers(application, { 'time-rules-editor': downloadTimeRulesEditor });

    await Promise.all([
        pendingControllers.loadController('time-rules-editor'),
        pendingControllers.loadController('time-rules-editor'),
    ]);

    assert.equal(downloadTimeRulesEditor.mock.callCount(), 1);
    assert.equal(registerController.mock.callCount(), 1);
    assert.equal(application.registeredControllers.get('time-rules-editor'), TimeRulesEditorController);
    assert.equal(pendingControllers.hasPendingControllers(), false);
});

test('a controller whose download failed stays pending and its failure is reported', async (testContext) => {
    const reportError = testContext.mock.method(console, 'error', () => {});
    const application = createApplicationRecordingRegistrations();
    const timeRulesEditorLoader = createLoaderFailingItsFirstDownload(TimeRulesEditorController);
    const pendingControllers = createPendingControllers(application, { 'time-rules-editor': timeRulesEditorLoader.loadController });

    await pendingControllers.loadController('time-rules-editor');

    assert.equal(application.registeredControllers.size, 0);
    assert.equal(pendingControllers.hasPendingControllers(), true);
    assert.equal(reportError.mock.callCount(), 1);
});
