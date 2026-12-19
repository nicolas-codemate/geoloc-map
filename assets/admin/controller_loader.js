const CONTROLLER_ATTRIBUTE = 'data-controller';

function readControllerIdentifiers(element) {
    return (element.getAttribute(CONTROLLER_ATTRIBUTE) ?? '').split(/\s+/).filter((identifier) => identifier !== '');
}

/**
 * Registers each controller the first time its identifier appears in the page, at start and when Turbo
 * swaps the body, so a page only downloads the controllers it uses.
 */
export function loadControllersWhenUsed(application, controllerLoaders) {
    const pendingLoaders = new Map(Object.entries(controllerLoaders));

    const loadController = (identifier) => {
        const controllerLoader = pendingLoaders.get(identifier);
        if (!controllerLoader) {
            return;
        }

        pendingLoaders.delete(identifier);
        controllerLoader()
            .then((controllerModule) => application.register(identifier, controllerModule.default))
            .catch((error) => console.error(`Error loading the controller "${identifier}":`, error));
    };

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

        if (pendingLoaders.size === 0) {
            observer.disconnect();
        }
    });
    observer.observe(document.documentElement, { attributeFilter: [CONTROLLER_ATTRIBUTE], childList: true, subtree: true });
}
