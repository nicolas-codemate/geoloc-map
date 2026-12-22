const TAG_PATTERN = /<(\/?)([a-z][a-z0-9-]*)([^>]*)>/gi;

function parseRootTags(html) {
    const rootTags = [];
    let depth = 0;
    for (const [, closingSlash, , attributes] of html.matchAll(TAG_PATTERN)) {
        if (closingSlash === '/') {
            depth -= 1;
            continue;
        }
        if (depth === 0) {
            rootTags.push(attributes);
        }
        depth += 1;
    }

    return rootTags;
}

/**
 * Knows only what the map asks to a template: how many root elements it holds, and whether the first one is a live component.
 */
export function createFakeDocument() {
    return {
        createElement: () => ({
            set innerHTML(html) {
                const rootTags = parseRootTags(html);
                this.content = {
                    childElementCount: rootTags.length,
                    firstElementChild: rootTags.length === 0 ? null : { matches: () => /data-controller="[^"]*\blive\b/.test(rootTags[0]) },
                };
            },
        }),
    };
}

export class FakeDOMParser {
    parseFromString(html) {
        const version = html.match(/<meta name="geoloc-map-version" content="([^"]*)">/)?.[1];
        const elementsBySelector = {
            'meta[name="geoloc-map-version"]': version === undefined ? null : { getAttribute: () => version },
            '[data-live-name-value="MapLive"]': html.includes('data-live-name-value="MapLive"') ? {} : null,
        };

        return { querySelector: (selector) => elementsBySelector[selector] };
    }
}

export function createFakeSessionStorage() {
    const values = new Map();

    return {
        getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, String(value)),
        removeItem: (key) => values.delete(key),
    };
}

export function isEventSwallowed(handleEvent, eventProperties) {
    const calls = [];
    handleEvent({
        ...eventProperties,
        preventDefault: () => calls.push('preventDefault'),
        stopImmediatePropagation: () => calls.push('stopImmediatePropagation'),
    });
    if (calls.length === 1) {
        throw new Error(`The event was only half swallowed: ${calls[0]}`);
    }

    return calls.length === 2;
}

/**
 * The promises of a request go through several microtasks, which mocked timers do not run.
 */
export async function runPendingPromises() {
    for (let turn = 0; turn < 5; turn += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}
