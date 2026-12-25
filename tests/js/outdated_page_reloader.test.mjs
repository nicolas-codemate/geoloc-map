import assert from 'node:assert/strict';
import { afterEach, beforeEach, mock, test } from 'node:test';

import { OutdatedPageReason } from '../../assets/map/map_refresh_answer.js';
import { OutdatedPageReloader, PAGE_CHECK_TIMEOUT_MS } from '../../assets/map/outdated_page_reloader.js';
import { FakeDOMParser, createFakeSessionStorage, runPendingPromises } from './support/fake_browser.mjs';

const MINUTE_MS = 60_000;
const NOW = Date.UTC(2026, 11, 22, 9, 0);
const MAP_ADDRESS = 'https://cartes.example/demo?height=300&theme=nuit';
const OPEN_VERSION = 'version-a';
const NEW_VERSION = 'version-b';

const { ANOTHER_VERSION, REFUSED_BY_SERVER, FROZEN_COMPONENT } = OutdatedPageReason;

const MAP_COMPONENT = '<div data-live-name-value="MapLive"></div>';
const answerMapPage = (version) => async () => new Response(`<html><head><meta name="geoloc-map-version" content="${version}"></head><body>${MAP_COMPONENT}</body></html>`);
const answerMapPageOfAnOlderVersion = async () => new Response(`<html><body>${MAP_COMPONENT}</body></html>`);

beforeEach(() => {
    mock.timers.enable({ apis: ['setTimeout', 'Date'], now: NOW });
    globalThis.DOMParser = FakeDOMParser;
    mock.method(globalThis, 'fetch', answerMapPage(NEW_VERSION));
});

afterEach(() => {
    mock.timers.reset();
    mock.restoreAll();
    delete globalThis.DOMParser;
});

function openPage({ sessionStorage = createFakeSessionStorage(), navigationType = 'navigate', address = MAP_ADDRESS } = {}) {
    const { pathname, search } = new URL(address);
    const pageOpenedAt = Date.now();
    const reload = mock.fn();
    const pageWindow = {
        location: { href: address, pathname, search, reload },
        performance: {
            timeOrigin: pageOpenedAt,
            now: () => Date.now() - pageOpenedAt,
            getEntriesByType: () => [{ type: navigationType }],
        },
        get sessionStorage() {
            if (sessionStorage === null) {
                throw new Error('The storage is blocked');
            }

            return sessionStorage;
        },
    };

    return { reload, reloader: new OutdatedPageReloader(pageWindow, OPEN_VERSION) };
}

async function assertNextReloadIsAllowedAfter(reloader, delayMs) {
    mock.timers.tick(delayMs - 1);
    assert.equal(await reloader.canReload(REFUSED_BY_SERVER), false);
    mock.timers.tick(1);
    assert.equal(await reloader.canReload(REFUSED_BY_SERVER), true);
}

test('an outdated page is reloaded at once, at its own address, when its map answers', async () => {
    const { reload, reloader } = openPage();

    assert.equal(await reloader.canReload(ANOTHER_VERSION), true);
    reloader.reload();

    const [address, fetchOptions] = globalThis.fetch.mock.calls[0].arguments;
    assert.equal(address, MAP_ADDRESS);
    assert.equal(fetchOptions.cache, 'no-store');
    assert.equal(reload.mock.callCount(), 1);
    assert.deepEqual(reload.mock.calls[0].arguments, []);
});

const mapPagesNotToLoad = [
    { name: 'the server is down', answer: () => Promise.reject(new TypeError('Failed to fetch')) },
    { name: 'a proxy answers 502', answer: async () => new Response('<h1>Bad Gateway</h1>', { status: 502 }) },
    { name: 'a maintenance page answers 200', answer: async () => new Response('<h1>Maintenance</h1>') },
    { name: 'a page without a map holds the version', answer: async () => new Response(`<meta name="geoloc-map-version" content="${NEW_VERSION}">`) },
    { name: 'an error page holds a map', answer: async () => new Response(MAP_COMPONENT, { status: 503 }) },
];

for (const { name, answer } of mapPagesNotToLoad) {
    test(`an outdated page stays as it is when ${name}, then is reloaded once the map answers`, async () => {
        globalThis.fetch.mock.mockImplementation(answer);
        const { reloader } = openPage();

        for (const outdatedPageReason of Object.values(OutdatedPageReason)) {
            assert.equal(await reloader.canReload(outdatedPageReason), false);
            mock.timers.tick(5_000);
        }

        globalThis.fetch.mock.mockImplementation(answerMapPage(NEW_VERSION));
        assert.equal(await reloader.canReload(ANOTHER_VERSION), true);
    });
}

test('a map page that does not answer is given up after its timeout', async () => {
    globalThis.fetch.mock.mockImplementation((address, { signal }) => new Promise((resolve, reject) => {
        signal.addEventListener('abort', () => reject(signal.reason));
    }));
    const { reloader } = openPage();

    const pendingCheck = reloader.canReload(ANOTHER_VERSION);
    await runPendingPromises();
    mock.timers.tick(PAGE_CHECK_TIMEOUT_MS);

    assert.equal(await pendingCheck, false);
});

test('a page of the same version is worth loading only when the version is not the reason', async () => {
    globalThis.fetch.mock.mockImplementation(answerMapPage(OPEN_VERSION));

    assert.equal(await openPage().reloader.canReload(ANOTHER_VERSION), false);
    assert.equal(await openPage().reloader.canReload(REFUSED_BY_SERVER), true);
    assert.equal(await openPage().reloader.canReload(FROZEN_COMPONENT), true);
});

test('a page refused after a rollback is reloaded even though the older map page tells no version', async () => {
    globalThis.fetch.mock.mockImplementation(answerMapPageOfAnOlderVersion);

    assert.equal(await openPage().reloader.canReload(REFUSED_BY_SERVER), true);
});

test('the map page is not asked again at every refresh of a fast map', async () => {
    globalThis.fetch.mock.mockImplementation(answerMapPage(OPEN_VERSION));
    const { reloader } = openPage();

    for (let second = 0; second < 10; second += 1) {
        await reloader.canReload(ANOTHER_VERSION);
        mock.timers.tick(1_000);
    }

    assert.equal(globalThis.fetch.mock.callCount(), 2);
});

test('a page refused again after each reload waits 1, 5, then 15 minutes', async () => {
    const sessionStorage = createFakeSessionStorage();
    openPage({ sessionStorage }).reloader.reload();

    for (const delayMinutes of [1, 5, 15, 15]) {
        const { reloader } = openPage({ sessionStorage, navigationType: 'reload' });
        await assertNextReloadIsAllowedAfter(reloader, delayMinutes * MINUTE_MS);
        reloader.reload();
    }
});

test('the previous reloads are forgotten after a successful refresh, once the last one is 15 minutes old', async () => {
    const sessionStorage = createFakeSessionStorage();
    const firstPage = openPage({ sessionStorage });
    firstPage.reloader.reload();
    firstPage.reloader.reload();

    const { reloader } = openPage({ sessionStorage, navigationType: 'reload' });
    reloader.forgetOldReloads();
    assert.equal(await reloader.canReload(REFUSED_BY_SERVER), false);

    mock.timers.tick(15 * MINUTE_MS);
    reloader.forgetOldReloads();
    reloader.reload();
    await assertNextReloadIsAllowedAfter(openPage({ sessionStorage, navigationType: 'reload' }).reloader, MINUTE_MS);
});

test('a page accepted once after each reload, then refused, still spaces out its reloads', async () => {
    const sessionStorage = createFakeSessionStorage();
    openPage({ sessionStorage }).reloader.reload();

    for (const delayMinutes of [1, 5, 15]) {
        const { reloader } = openPage({ sessionStorage, navigationType: 'reload' });
        const lastMomentRefusedMs = delayMinutes * MINUTE_MS - 1;
        mock.timers.tick(lastMomentRefusedMs);
        reloader.forgetOldReloads();
        assert.equal(await reloader.canReload(REFUSED_BY_SERVER), false);
        mock.timers.tick(1);
        assert.equal(await reloader.canReload(REFUSED_BY_SERVER), true);
        reloader.reload();
    }
});

test('two maps, or one map at two heights, do not share their reloads', async () => {
    const sessionStorage = createFakeSessionStorage();
    openPage({ sessionStorage }).reloader.reload();

    const otherAddresses = ['https://cartes.example/demo?height=500', 'https://cartes.example/depot?height=300&theme=nuit'];
    for (const address of otherAddresses) {
        assert.equal(await openPage({ sessionStorage, address }).reloader.canReload(REFUSED_BY_SERVER), true);
    }
});

test('a map page that takes 9 s to answer is still loaded', async () => {
    globalThis.fetch.mock.mockImplementation((address, { signal }) => new Promise((resolve, reject) => {
        signal.addEventListener('abort', () => reject(signal.reason));
        setTimeout(() => resolve(answerMapPage(NEW_VERSION)()), 9_000);
    }));

    const pendingCheck = openPage().reloader.canReload(ANOTHER_VERSION);
    await runPendingPromises();
    mock.timers.tick(9_000);

    assert.equal(await pendingCheck, true);
});

const refusedStorages = [
    { name: 'blocked', sessionStorage: null },
    { name: 'read only', sessionStorage: { ...createFakeSessionStorage(), setItem: () => { throw new Error('Quota exceeded'); } } },
];

for (const { name, sessionStorage } of refusedStorages) {
    test(`with a ${name} storage, a page loaded by a reload waits the longest delay`, async () => {
        const firstPage = openPage({ sessionStorage });
        assert.equal(await firstPage.reloader.canReload(REFUSED_BY_SERVER), true);
        firstPage.reloader.reload();
        assert.equal(await firstPage.reloader.canReload(REFUSED_BY_SERVER), false);

        const reloadedPage = openPage({ sessionStorage, navigationType: 'reload' });
        await assertNextReloadIsAllowedAfter(reloadedPage.reloader, 15 * MINUTE_MS);
    });
}

test('unreadable saved reloads count as none', async () => {
    const sessionStorage = createFakeSessionStorage();
    openPage({ sessionStorage }).reloader.reload();
    for (const unreadableValue of ['{', 'null', '{"count":"1","lastReloadAt":null}']) {
        const unreadableStorage = { ...sessionStorage, getItem: () => unreadableValue };

        assert.equal(await openPage({ sessionStorage: unreadableStorage }).reloader.canReload(REFUSED_BY_SERVER), true);
    }
});

test('a clock set back does not hold the next reload longer than its delay', async () => {
    const sessionStorage = createFakeSessionStorage();
    openPage({ sessionStorage }).reloader.reload();
    mock.timers.setTime(NOW - 24 * 60 * MINUTE_MS);
    const { reloader } = openPage({ sessionStorage, navigationType: 'reload' });
    assert.equal(await reloader.canReload(REFUSED_BY_SERVER), false);

    await assertNextReloadIsAllowedAfter(reloader, MINUTE_MS);
});
