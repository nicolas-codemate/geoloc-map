const INDEXED_ATTRIBUTE_NAMES = ['name', 'id', 'for', 'aria-describedby', 'aria-labelledby', 'aria-controls'];
const FIRST_FIELD_SELECTOR = 'input:not([type="hidden"]):not(:disabled)';

export function rewriteIndexedAttributes(rootElement, indexPattern, newIndex) {
    const elements = [rootElement, ...rootElement.querySelectorAll('*')];

    for (const element of elements) {
        for (const attributeName of INDEXED_ATTRIBUTE_NAMES) {
            const attributeValue = element.getAttribute(attributeName);
            if (attributeValue === null) {
                continue;
            }

            const rewrittenValue = attributeValue.replace(indexPattern, `$1${newIndex}`);
            if (rewrittenValue !== attributeValue) {
                element.setAttribute(attributeName, rewrittenValue);
            }
        }
    }
}

export function cloneFromPrototype(prototypeTemplate, itemSelector) {
    const prototypeContent = document.importNode(prototypeTemplate.content, true);

    return prototypeContent.querySelector(itemSelector);
}

export function focusFirstField(containerElement) {
    containerElement.querySelector(FIRST_FIELD_SELECTOR)?.focus();
}

export function removeItemAndFocusNeighbour(item, items, renumberItems, fallbackFocusElement) {
    const removedItemIndex = items.indexOf(item);
    const neighbourItem = items[removedItemIndex + 1] ?? items[removedItemIndex - 1];

    item.remove();
    renumberItems();

    if (neighbourItem) {
        focusFirstField(neighbourItem);
        return;
    }
    fallbackFocusElement.focus();
}
