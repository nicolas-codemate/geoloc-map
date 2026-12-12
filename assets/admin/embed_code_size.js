const SETTINGS_SELECTOR = '[data-embed-code-settings]';
const SIZE_ATTRIBUTES_PATTERN = / width="[^"]*" height="[^"]*"/;
const DEFAULT_WIDTH = '100%';
const DEFAULT_HEIGHT_IN_PIXELS = 400;

function readPositiveWholeNumber(inputValue, fallbackValue) {
    const parsedNumber = Number(inputValue);
    return Number.isInteger(parsedNumber) && parsedNumber > 0 ? parsedNumber : fallbackValue;
}

function rebuildEmbedCode(settingsSection) {
    const embedCodeOutput = settingsSection.querySelector('[data-embed-code-output]');
    const widthPixelsInput = settingsSection.querySelector('[data-embed-width-pixels]');
    const heightInput = settingsSection.querySelector('[data-embed-height]');
    const isWidthInPixels = settingsSection.querySelector('input[name="embed-width-mode"]:checked')?.value === 'pixels';
    if (!embedCodeOutput || !widthPixelsInput || !heightInput) {
        return;
    }

    widthPixelsInput.disabled = !isWidthInPixels;

    const widthInPixels = isWidthInPixels ? readPositiveWholeNumber(widthPixelsInput.value, null) : null;
    const width = widthInPixels === null ? DEFAULT_WIDTH : String(widthInPixels);
    const height = readPositiveWholeNumber(heightInput.value, DEFAULT_HEIGHT_IN_PIXELS);

    embedCodeOutput.value = embedCodeOutput.defaultValue.replace(SIZE_ATTRIBUTES_PATTERN, ` width="${width}" height="${height}"`);
}

function rebuildEmbedCodeOfEventTarget(event) {
    const settingsSection = event.target.closest(SETTINGS_SELECTOR);
    if (settingsSection) {
        rebuildEmbedCode(settingsSection);
    }
}

document.addEventListener('input', rebuildEmbedCodeOfEventTarget);

document.addEventListener('change', (event) => {
    rebuildEmbedCodeOfEventTarget(event);

    const isWidthModeChoice = event.target.matches?.('input[name="embed-width-mode"]');
    if (isWidthModeChoice && event.target.value === 'pixels') {
        event.target.closest(SETTINGS_SELECTOR)?.querySelector('[data-embed-width-pixels]')?.focus();
    }
});
