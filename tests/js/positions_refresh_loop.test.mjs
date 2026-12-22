import assert from 'node:assert/strict';
import { afterEach, beforeEach, mock, test } from 'node:test';

import { LIVE_COMPONENT_CONTENT_TYPE, MAP_PAGE_VERSION_HEADER, OutdatedPageReason, REFUSED_MAP_PAGE_HEADER } from '../../assets/map/map_refresh_answer.js';
import { REFRESH_TIMEOUT_MS } from '../../assets/map/map_refresh_backend.js';
import { PositionsRefreshLoop, computeDelayAfterFailureMs } from '../../assets/map/positions_refresh_loop.js';
import { runPendingPromises } from './support/fake_browser.mjs';

const REFRESH_INTERVAL_MS = 7_000;
const OPEN_VERSION = 'version-a';
const OTHER_VERSION = 'version-b';
const FROZEN_COMPONENT_DELAY_MS = REFRESH_TIMEOUT_MS + 10_000;

const createAnswer = (status, headers) => async () => ({ response: new Response(null, { status, headers }) });
const answerPositions = (version = OPEN_VERSION) => createAnswer(200, { 'Content-Type': LIVE_COMPONENT_CONTENT_TYPE, [MAP_PAGE_VERSION_HEADER]: version });
const answerFailure = createAnswer(503, {});
const answerRefusal = createAnswer(503, { [REFUSED_MAP_PAGE_HEADER]: '1' });
const neverAnswer = () => new Promise(() => {});

beforeEach(() => {
    mock.timers.enable({ apis: ['setTimeout', 'Date'], now: new Date(2026, 11, 22, 14, 5) });
    mock.method(Math, 'random', () => 0.5);
});

afterEach(() => {
    mock.timers.reset();
    mock.restoreAll();
});

async function startLoop({ requestRefresh, isWaitingForFirstPositions = true, canReload = async () => false, readRefreshIntervalMs = () => REFRESH_INTERVAL_MS }) {
    const refresh = mock.fn(requestRefresh);
    const connectionNotice = { show: mock.fn(), hide: mock.fn() };
    const outdatedPageReloader = { canReload: mock.fn(canReload), reload: mock.fn(), forgetOldReloads: mock.fn() };
    const loop = new PositionsRefreshLoop({
        requestRefresh: refresh,
        readRefreshIntervalMs,
        openPageVersion: OPEN_VERSION,
        connectionNotice,
        outdatedPageReloader,
    });
    loop.start({ isWaitingForFirstPositions });
    await runPendingPromises();

    return { loop, refresh, connectionNotice, outdatedPageReloader };
}

async function tick(delayMs) {
    mock.timers.tick(delayMs);
    await runPendingPromises();
}

async function assertNextRefreshAfter(refresh, delayMs) {
    const callCount = refresh.mock.callCount();
    await tick(delayMs - 1);
    assert.equal(refresh.mock.callCount(), callCount);
    await tick(1);
    assert.equal(refresh.mock.callCount(), callCount + 1);
}

test('the delay after a failure grows up to 30 s, with a random part of 20 %', () => {
    const delaysForRandom = (random) => {
        Math.random.mock.mockImplementation(() => random);

        return [1, 2, 3, 4, 5, 100].map(computeDelayAfterFailureMs);
    };

    assert.deepEqual(delaysForRandom(0.5), [5_000, 10_000, 20_000, 30_000, 30_000, 30_000]);
    assert.deepEqual(delaysForRandom(0), [4_000, 8_000, 16_000, 24_000, 24_000, 24_000]);
    assert.deepEqual(delaysForRandom(1), [6_000, 12_000, 24_000, 36_000, 36_000, 36_000]);
});

test('a page still loading is refreshed at once, then at its interval', async () => {
    const { refresh, connectionNotice, outdatedPageReloader } = await startLoop({ requestRefresh: answerPositions() });

    assert.equal(refresh.mock.callCount(), 1);
    await assertNextRefreshAfter(refresh, REFRESH_INTERVAL_MS);
    await assertNextRefreshAfter(refresh, REFRESH_INTERVAL_MS);
    assert.equal(connectionNotice.show.mock.callCount(), 0);
    assert.equal(outdatedPageReloader.canReload.mock.callCount(), 0);
    assert.equal(outdatedPageReloader.forgetOldReloads.mock.callCount(), 3);
});

test('a page opened with its positions waits its interval, and its opening is the first update', async () => {
    const openedAt = new Date();
    const { refresh, connectionNotice } = await startLoop({ requestRefresh: answerFailure, isWaitingForFirstPositions: false });

    assert.equal(refresh.mock.callCount(), 0);
    await assertNextRefreshAfter(refresh, REFRESH_INTERVAL_MS);
    await assertNextRefreshAfter(refresh, 5_000);
    assert.deepEqual(connectionNotice.show.mock.calls[0].arguments, [openedAt]);
});

test('failures are retried after 5, 10, 20, then 30 s, with a notice from the second one until the next success', async () => {
    let requestRefresh = answerFailure;
    const { refresh, connectionNotice, outdatedPageReloader } = await startLoop({ requestRefresh: () => requestRefresh() });
    const hideCountAtStart = connectionNotice.hide.mock.callCount();
    assert.equal(connectionNotice.show.mock.callCount(), 0);

    await assertNextRefreshAfter(refresh, 5_000);
    assert.equal(connectionNotice.show.mock.callCount(), 1);
    assert.deepEqual(connectionNotice.show.mock.calls[0].arguments, [null]);
    await assertNextRefreshAfter(refresh, 10_000);
    await assertNextRefreshAfter(refresh, 20_000);
    await assertNextRefreshAfter(refresh, 30_000);
    assert.equal(connectionNotice.hide.mock.callCount(), hideCountAtStart);

    requestRefresh = answerPositions();
    await assertNextRefreshAfter(refresh, 30_000);
    assert.equal(connectionNotice.hide.mock.callCount(), hideCountAtStart + 1);
    const updatedAt = new Date();

    requestRefresh = answerFailure;
    const showCount = connectionNotice.show.mock.callCount();
    await assertNextRefreshAfter(refresh, REFRESH_INTERVAL_MS);
    assert.equal(connectionNotice.show.mock.callCount(), showCount);
    await assertNextRefreshAfter(refresh, 5_000);
    assert.deepEqual(connectionNotice.show.mock.calls.at(-1).arguments, [updatedAt]);
    assert.equal(outdatedPageReloader.canReload.mock.callCount(), 0);
});

test('a refused page asks for a reload, and goes on with its retries when the reload has to wait', async () => {
    const { refresh, connectionNotice, outdatedPageReloader } = await startLoop({ requestRefresh: answerRefusal });

    assert.deepEqual(outdatedPageReloader.canReload.mock.calls[0].arguments, [OutdatedPageReason.REFUSED_BY_SERVER]);
    await assertNextRefreshAfter(refresh, 5_000);
    assert.equal(connectionNotice.show.mock.callCount(), 1);
    assert.equal(outdatedPageReloader.canReload.mock.callCount(), 2);
    assert.equal(outdatedPageReloader.reload.mock.callCount(), 0);
    assert.equal(outdatedPageReloader.forgetOldReloads.mock.callCount(), 0);
});

test('positions of another version count as a success, then the page is reloaded', async () => {
    const { refresh, connectionNotice, outdatedPageReloader } = await startLoop({ requestRefresh: answerPositions(OTHER_VERSION), canReload: async () => true });

    assert.deepEqual(outdatedPageReloader.canReload.mock.calls[0].arguments, [OutdatedPageReason.ANOTHER_VERSION]);
    assert.equal(outdatedPageReloader.reload.mock.callCount(), 1);
    assert.equal(outdatedPageReloader.forgetOldReloads.mock.callCount(), 0);
    await assertNextRefreshAfter(refresh, REFRESH_INTERVAL_MS);
    assert.equal(connectionNotice.show.mock.callCount(), 0);
});

test('a component that never answers counts as a failure and as an outdated page', async () => {
    const { refresh, outdatedPageReloader } = await startLoop({ requestRefresh: neverAnswer });

    await tick(REFRESH_TIMEOUT_MS);
    await tick(9_999);
    assert.equal(outdatedPageReloader.canReload.mock.callCount(), 0);
    await tick(1);
    assert.deepEqual(outdatedPageReloader.canReload.mock.calls[0].arguments, [OutdatedPageReason.FROZEN_COMPONENT]);
    await assertNextRefreshAfter(refresh, 5_000);
});

test('an answer that comes after it was given up does not cancel the next refresh', async () => {
    let sendLateAnswer;
    const { refresh } = await startLoop({ requestRefresh: () => new Promise((resolve) => { sendLateAnswer = resolve; }) });
    await tick(REFRESH_TIMEOUT_MS);
    await tick(FROZEN_COMPONENT_DELAY_MS - REFRESH_TIMEOUT_MS);

    sendLateAnswer(await answerPositions()());
    await runPendingPromises();

    await assertNextRefreshAfter(refresh, 5_000);
});

test('a refresh interval lost in the answer of another version is replaced by the longest delay', async () => {
    const unusableIntervals = [() => null, () => 0, () => { throw new Error('Invalid model "refreshInterval".'); }];
    for (const readRefreshIntervalMs of unusableIntervals) {
        const { loop, refresh } = await startLoop({ requestRefresh: answerPositions(OTHER_VERSION), readRefreshIntervalMs });

        await assertNextRefreshAfter(refresh, 30_000);
        loop.stop();
    }
});

test('a stopped loop sends nothing any more', async () => {
    const { loop, refresh } = await startLoop({ requestRefresh: answerFailure });

    loop.stop();
    await tick(60_000);

    assert.equal(refresh.mock.callCount(), 1);
});

test('a loop stopped during a wait longer than the timeout of a refresh sends nothing any more', async () => {
    const { loop, refresh } = await startLoop({ requestRefresh: answerPositions(), readRefreshIntervalMs: () => 60_000 });
    await tick(25_000);

    loop.stop();
    await tick(60_000);

    assert.equal(refresh.mock.callCount(), 1);
});

test('a loop stopped during a refresh neither shows a notice nor asks for a reload', async () => {
    const { loop, refresh, outdatedPageReloader } = await startLoop({ requestRefresh: neverAnswer });

    loop.stop();
    await tick(REFRESH_TIMEOUT_MS);
    await tick(60_000);

    assert.equal(refresh.mock.callCount(), 1);
    assert.equal(outdatedPageReloader.canReload.mock.callCount(), 0);
});

test('a loop stopped while the map page is checked never reloads', async () => {
    let endPageCheck;
    const { loop, refresh, outdatedPageReloader } = await startLoop({
        requestRefresh: answerRefusal,
        canReload: () => new Promise((resolve) => { endPageCheck = resolve; }),
    });

    loop.stop();
    endPageCheck(true);
    await tick(60_000);

    assert.equal(outdatedPageReloader.reload.mock.callCount(), 0);
    assert.equal(refresh.mock.callCount(), 1);
});

test('a loop that starts removes the notice left by a previous one', async () => {
    const { connectionNotice } = await startLoop({ requestRefresh: neverAnswer });

    assert.equal(connectionNotice.hide.mock.callCount(), 1);
});

test('no refresh is sent while the map page is checked', async () => {
    const { refresh } = await startLoop({ requestRefresh: answerRefusal, canReload: () => new Promise(() => {}) });

    await tick(60_000);

    assert.equal(refresh.mock.callCount(), 1);
});

test('the notice is written again at each failure, since its text changes after midnight', async () => {
    const { refresh, connectionNotice, outdatedPageReloader } = await startLoop({ requestRefresh: answerFailure });

    await assertNextRefreshAfter(refresh, 5_000);
    await assertNextRefreshAfter(refresh, 10_000);

    assert.equal(connectionNotice.show.mock.callCount(), 2);
    assert.equal(outdatedPageReloader.forgetOldReloads.mock.callCount(), 0);
});
