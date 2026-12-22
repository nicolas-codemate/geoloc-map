import assert from 'node:assert/strict';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { after, before, beforeEach, test } from 'node:test';

import { OutdatedPageReason, describeRefreshAnswer } from '../../assets/map/map_refresh_answer.js';
import { REFRESH_TIMEOUT_MS, installMapRefreshBackend } from '../../assets/map/map_refresh_backend.js';
import { createFakeDocument, runPendingPromises } from './support/fake_browser.mjs';

const LIVE_CONTENT_TYPE = 'application/vnd.live-component+html; charset=UTF-8';
const LIVE_HTML = '<div data-controller="live"><p>Camion à Orléans</p></div>';
const OPEN_VERSION = 'version-a';
const OTHER_VERSION = 'version-b';

let answerRequest;
let mapBackend;
const server = createServer((request, response) => answerRequest(request, response));

before(async () => {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    globalThis.document = createFakeDocument();
});

after(() => {
    server.closeAllConnections();
    server.close();
    delete globalThis.document;
});

beforeEach(() => {
    const url = `http://127.0.0.1:${server.address().port}/`;
    const LiveController = { backendFactory: () => ({ requestBuilder: { buildRequest: () => ({ url, fetchOptions: { method: 'POST' } }) } }) };
    installMapRefreshBackend(LiveController);
    mapBackend = LiveController.backendFactory({ nameValue: 'MapLive' });
});

function sendRefresh() {
    return mapBackend.makeRequest({}, [{ name: 'refreshMap', args: {} }], { height: 300 }, {}, {}, {});
}

function answerWith(status, headers, body) {
    answerRequest = (request, response) => {
        response.writeHead(status, headers);
        response.end(body);
    };
}

test('an answer of Live Component is given as it was received', async () => {
    answerWith(200, { 'Content-Type': LIVE_CONTENT_TYPE, 'X-Geoloc-Map-Version': OPEN_VERSION, 'X-Live-Url': '/demo' }, LIVE_HTML);

    const answer = await sendRefresh().promise;

    assert.deepEqual(describeRefreshAnswer(answer, OPEN_VERSION), { hasNewPositions: true, outdatedPageReason: null });
    assert.equal(answer.status, 200);
    assert.equal(answer.headers.get('X-Live-Url'), '/demo');
    assert.equal(await answer.text(), LIVE_HTML);
});

const answersWithoutPositions = [
    { name: 'a 502 with an HTML page', status: 502, headers: { 'Content-Type': 'text/html' }, body: '<h1>Bad Gateway</h1>', reason: null },
    { name: 'a 200 with an HTML page', status: 200, headers: { 'Content-Type': 'text/html' }, body: LIVE_HTML, reason: null },
    { name: 'a 200 without any type', status: 200, headers: {}, body: LIVE_HTML, reason: null },
    { name: 'a 500 of the type of Live Component', status: 500, headers: { 'Content-Type': LIVE_CONTENT_TYPE }, body: LIVE_HTML, reason: null },
    { name: 'an empty body', status: 200, headers: { 'Content-Type': LIVE_CONTENT_TYPE }, body: '', reason: null },
    { name: 'two root elements', status: 200, headers: { 'Content-Type': LIVE_CONTENT_TYPE }, body: LIVE_HTML + LIVE_HTML, reason: null },
    { name: 'a root element that is not a live component', status: 200, headers: { 'Content-Type': LIVE_CONTENT_TYPE }, body: '<p>Maintenance</p>', reason: null },
    { name: 'a 400 of the same version', status: 400, headers: { 'X-Geoloc-Map-Version': OPEN_VERSION }, body: '', reason: null },
    { name: 'a 400 of a server older than the version header', status: 400, headers: {}, body: '', reason: OutdatedPageReason.REFUSED_BY_SERVER },
    { name: 'a 400 of another version', status: 400, headers: { 'X-Geoloc-Map-Version': OTHER_VERSION }, body: '', reason: OutdatedPageReason.ANOTHER_VERSION },
    { name: 'a 204 redirect of the same version', status: 204, headers: { 'X-Live-Redirect': '1', Location: '/demo', 'X-Geoloc-Map-Version': OPEN_VERSION }, reason: OutdatedPageReason.REFUSED_BY_SERVER },
    { name: 'a 204 redirect without a version', status: 204, headers: { 'X-Live-Redirect': '1', Location: '/demo' }, reason: OutdatedPageReason.REFUSED_BY_SERVER },
    { name: 'a 204 redirect of another version', status: 204, headers: { 'X-Live-Redirect': '1', Location: '/demo', 'X-Geoloc-Map-Version': OTHER_VERSION }, reason: OutdatedPageReason.ANOTHER_VERSION },
    { name: 'a component with an address to follow', status: 200, headers: { 'Content-Type': LIVE_CONTENT_TYPE, Location: '/demo' }, body: LIVE_HTML, reason: null },
];

for (const { name, status, headers, body, reason } of answersWithoutPositions) {
    test(`${name} becomes an error answer that Live Component does not follow`, async () => {
        answerWith(status, headers, body);

        const answer = await sendRefresh().promise;

        assert.deepEqual(describeRefreshAnswer(answer, OPEN_VERSION), { hasNewPositions: false, outdatedPageReason: reason });
        assert.equal(answer.ok, false);
        assert.equal(answer.headers.has('X-Live-Redirect'), false);
        assert.equal(answer.headers.has('Location'), false);
        assert.equal(await answer.text(), '');
    });
}

test('positions of another version are shown and tell that the page is outdated', async () => {
    answerWith(200, { 'Content-Type': LIVE_CONTENT_TYPE, 'X-Geoloc-Map-Version': OTHER_VERSION }, LIVE_HTML);

    const answer = await sendRefresh().promise;

    assert.deepEqual(describeRefreshAnswer(answer, OPEN_VERSION), { hasNewPositions: true, outdatedPageReason: OutdatedPageReason.ANOTHER_VERSION });
});

test('a page without a version is never outdated because of a version', async () => {
    answerWith(200, { 'Content-Type': LIVE_CONTENT_TYPE, 'X-Geoloc-Map-Version': OTHER_VERSION }, LIVE_HTML);

    const answer = await sendRefresh().promise;

    assert.deepEqual(describeRefreshAnswer(answer, null), { hasNewPositions: true, outdatedPageReason: null });
});

test('a refresh waits longer than a server whose name server does not answer', () => {
    const slowestServerAnswerMs = 24_100;

    assert.ok(REFRESH_TIMEOUT_MS > slowestServerAnswerMs);
});

test('a connection closed before the answer becomes an error answer', async () => {
    answerRequest = (request) => request.socket.destroy();

    const answer = await sendRefresh().promise;

    assert.deepEqual(describeRefreshAnswer(answer, OPEN_VERSION), { hasNewPositions: false, outdatedPageReason: null });
});

test('a connection closed in the middle of the body becomes an error answer', async () => {
    answerRequest = (request, response) => {
        response.writeHead(200, { 'Content-Type': LIVE_CONTENT_TYPE, 'Content-Length': '5000' });
        response.write(LIVE_HTML, () => request.socket.destroy());
    };

    const answer = await sendRefresh().promise;

    assert.deepEqual(describeRefreshAnswer(answer, OPEN_VERSION), { hasNewPositions: false, outdatedPageReason: null });
});

const neverEndingAnswers = [
    { name: 'an answer that never comes', startAnswer: () => {} },
    {
        name: 'a body that never ends',
        startAnswer: (response) => {
            response.writeHead(200, { 'Content-Type': LIVE_CONTENT_TYPE });
            response.write('<div data-controller="live">');
        },
    },
];

// The fetch of node shares the global setTimeout and breaks a mocked one: only the timeout of the refresh is shortened
function shortenRefreshTimeout(testContext) {
    const realSetTimeout = globalThis.setTimeout;
    testContext.mock.method(globalThis, 'setTimeout', (callback, delayMs, ...callbackArguments) => (
        realSetTimeout(callback, delayMs === REFRESH_TIMEOUT_MS ? 100 : delayMs, ...callbackArguments)
    ));
}

for (const { name, startAnswer } of neverEndingAnswers) {
    test(`${name} is given up after the timeout, and its connection is closed`, async (testContext) => {
        shortenRefreshTimeout(testContext);
        const requestReceived = new Promise((resolve) => {
            answerRequest = (request, response) => {
                startAnswer(response);
                resolve(response);
            };
        });

        const refreshRequest = sendRefresh();
        const pendingResponse = await requestReceived;
        const connectionClosed = once(pendingResponse, 'close');
        await runPendingPromises();
        assert.equal(refreshRequest.isResolved, false);

        const answer = await refreshRequest.promise;
        await connectionClosed;

        assert.equal(refreshRequest.isResolved, true);
        assert.deepEqual(describeRefreshAnswer(answer, OPEN_VERSION), { hasNewPositions: false, outdatedPageReason: null });
    });
}

test('the connection of an error page that never ends is closed at once', async () => {
    let connectionClosed;
    answerRequest = (request, response) => {
        connectionClosed = once(response, 'close');
        response.writeHead(502, { 'Content-Type': 'text/html' });
        response.write('<h1>Bad Gateway</h1>');
    };

    const answer = await sendRefresh().promise;
    await connectionClosed;

    assert.equal(answer.ok, false);
});

test('the request tells its actions and its updated models', async () => {
    answerWith(500, {}, '');
    const refreshRequest = sendRefresh();

    assert.equal(refreshRequest.containsOneOfActions(['refreshMap']), true);
    assert.equal(refreshRequest.containsOneOfActions(['save']), false);
    assert.equal(refreshRequest.areAnyModelsUpdated(['height']), true);
    assert.equal(refreshRequest.areAnyModelsUpdated(['mapName']), false);
    await refreshRequest.promise;
});
