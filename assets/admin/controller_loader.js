const CONTROLLER_ATTRIBUTE = 'data-controller';

function readControllerIdentifiers(element) {
    return (element.getAttribute(CONTROLLER_ATTRIBUTE) ?? '').split(/\s+/).filter((identifier) => identifier !== '');
}

/**
 * Downloads and registers a controller the first time its identifier is used. A controller whose download failed
 * stays pending, so the next use of its identifier downloads it again.
 */
export function createPendingControllers(application, controllerLoaders) {
    const pendingLoaders = new Map(Object.entries(controllerLoaders));
    const identifiersBeingLoaded = new Set();

    const loadController = async (identifier) => {
        const controllerLoader = pendingLoaders.get(identifier);
        if (!controllerLoader || identifiersBeingLoaded.has(identifier)) {
            return;
        }

        identifiersBeingLoaded.add(identifier);
        try {
            const controllerModule = await controllerLoader();
            application.register(identifier, controllerModule.default);
            pendingLoaders.delete(identifier);
        } catch (error) {
            console.error(`Error loading the controller "${identifier}":`, error);
        } finally {
            identifiersBeingLoaded.delete(identifier);
        }
    };

    return { loadController, hasPendingControllers: () => pendingLoaders.size > 0 };
}

/**
 * Registers each controller the first time its identifier appears in the page, at start and when Turbo
 * swaps the body, so a page only downloads the controllers it uses.
 */
export function loadControllersWhenUsed(application, controllerLoaders) {
    const { loadController, hasPendingControllers } = createPendingControllers(application, controllerLoaders);

    const loadControllersUsedIn = (rootElement) => {
        const elementsWithController = [rootElement, ...rootElement.querySelectorAll(`[${CONTROLLER_ATTRIBUTE}]`)];
        elementsWithController.flatMap(readControllerIdentifiers).forEach(loadController);
    };

    loadControllersUsedIn(document.documentElement);

    const observer = new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            if (mutation.type === 'attributes') {
                readControllerIdentifiers(mutation.target).forEach(loadController);
                continue;
            }

            mutation.addedNodes.forEach((addedNode) => {
                if (addedNode instanceof Element) {
                    loadControllersUsedIn(addedNode);
                }
            });
        }

        if (!hasPendingControllers()) {
            observer.disconnect();
        }
    });
    observer.observe(document.documentElement, { attributeFilter: [CONTROLLER_ATTRIBUTE], childList: true, subtree: true });
}
