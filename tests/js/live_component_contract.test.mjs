import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { after, before, test } from 'node:test';

import { installMapRefreshBackend } from '../../assets/map/map_refresh_backend.js';
import { createFakeDocument } from './support/fake_browser.mjs';

const STIMULUS_STUB_URL = `data:text/javascript,${encodeURIComponent('export class Controller {}')}`;
const MAP_PROPS = { mapName: 'demo', refreshInterval: 5000 };
const requests = [];
let answerNextRequest;
let LiveController;

class FakeMutationObserver {
    observe() {}
    disconnect() {}
    takeRecords() {
        return [];
    }
}

before(async () => {
    registerHooks({
        resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus'
            ? { url: STIMULUS_STUB_URL, shortCircuit: true }
            : nextResolve(specifier, context)),
    });
    globalThis.document = createFakeDocument();
    globalThis.MutationObserver = FakeMutationObserver;
    globalThis.window = { location: { pathname: '/demo', search: '' }, setTimeout };
    globalThis.fetch = async (url, fetchOptions) => {
        requests.push({ url, fetchOptions });

        return answerNextRequest();
    };

    ({ default: LiveController } = await import('../../vendor/symfony/ux-live-component/assets/dist/live_controller.js'));
    installMapRefreshBackend(LiveController);
});

after(() => {
    delete globalThis.document;
    delete globalThis.MutationObserver;
    delete globalThis.window;
});

function createLiveComponent(componentName) {
    const liveController = new LiveController();
    Object.assign(liveController, {
        element: {
            attributes: { getNamedItem: () => null },
            dataset: {},
            getAttribute: () => null,
            hasAttribute: () => false,
            setAttribute: () => {},
            removeAttribute: () => {},
            querySelectorAll: () => [],
        },
        nameValue: componentName,
        urlValue: `/_components/${componentName}`,
        requestMethodValue: 'post',
        fetchCredentialsValue: 'same-origin',
        propsValue: MAP_PROPS,
        listenersValue: [],
    });
    liveController.initialize();

    return liveController.component;
}

const failedRefreshes = [
    { name: 'the network is cut', answer: () => Promise.reject(new TypeError('Failed to fetch')) },
    { name: 'a proxy answers 502', answer: () => new Response('<h1>Bad Gateway</h1>', { status: 502, headers: { 'Content-Type': 'text/html' } }) },
    { name: 'the server sends the page back to its map', answer: () => new Response(null, { status: 204, headers: { 'X-Live-Redirect': '1', Location: '/demo' } }) },
    { name: 'the component is empty', answer: () => new Response('', { headers: { 'Content-Type': 'application/vnd.live-component+html' } }) },
];

for (const { name, answer } of failedRefreshes) {
    test(`Live Component sends the next refresh when ${name}`, async () => {
        requests.length = 0;
        answerNextRequest = answer;
        const component = createLiveComponent('MapLive');
        let errorCount = 0;
        component.on('response:error', (backendResponse, controls) => {
            errorCount += 1;
            controls.displayError = false;
        });

        const firstBackendResponse = await component.action('refreshMap');
        await component.action('refreshMap');

        assert.equal(firstBackendResponse.response.ok, false);
        assert.equal(errorCount, 2);
        assert.equal(requests.length, 2);
        for (const { url, fetchOptions } of requests) {
            assert.equal(url, '/_components/MapLive/refreshMap');
            assert.equal(fetchOptions.method, 'POST');
            assert.ok(fetchOptions.signal instanceof AbortSignal);
            assert.deepEqual(JSON.parse(fetchOptions.body.get('data')).props, MAP_PROPS);
        }
    });
}

test('another component keeps the backend of Live Component', () => {
    const mapComponent = createLiveComponent('MapLive');
    const otherComponent = createLiveComponent('OtherComponent');

    assert.equal(mapComponent.backend.constructor.name, 'MapRefreshBackend');
    assert.notEqual(otherComponent.backend.constructor, mapComponent.backend.constructor);
    assert.equal(typeof otherComponent.backend.makeRequest, 'function');
});
