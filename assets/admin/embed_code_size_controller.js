import { Controller } from '@hotwired/stimulus';

const SIZE_ATTRIBUTES_PATTERN = / width="[^"]*" height="[^"]*"/;
const DEFAULT_WIDTH = '100%';
const WIDTH_MODES = Object.freeze({ percent: 'percent', pixels: 'pixels' });

function readPositiveWholeNumber(inputValue, fallbackValue) {
    const parsedNumber = Number(inputValue);
    return Number.isInteger(parsedNumber) && parsedNumber > 0 ? parsedNumber : fallbackValue;
}

export default class extends Controller {
    static targets = ['widthMode', 'widthInPixels', 'height', 'output'];

    // Back on the page, Chrome puts back the size chosen before leaving it, without firing input or change,
    // after the load event and only into fields that are not disabled: the width in pixels stays enabled
    // until then, so its value comes back with the width mode.
    connect() {
        if (document.readyState === 'complete') {
            this.rebuild();
            return;
        }

        this.rebuildOnceBrowserRestoredFields = () => this.rebuild();
        window.addEventListener('pageshow', this.rebuildOnceBrowserRestoredFields, { once: true });
    }

    disconnect() {
        window.removeEventListener('pageshow', this.rebuildOnceBrowserRestoredFields);
    }

    readWidth(widthMode) {
        switch (widthMode) {
            case WIDTH_MODES.percent:
                return DEFAULT_WIDTH;
            case WIDTH_MODES.pixels:
                return readPositiveWholeNumber(this.widthInPixelsTarget.value, DEFAULT_WIDTH);
            default:
                throw new Error(`Unknown embed width mode "${widthMode}"`);
        }
    }

    rebuild() {
        const widthMode = this.chosenWidthMode();
        this.widthInPixelsTarget.disabled = widthMode !== WIDTH_MODES.pixels;

        const width = this.readWidth(widthMode);
        const height = readPositiveWholeNumber(this.heightTarget.value, this.heightTarget.defaultValue);

        this.outputTarget.value = this.outputTarget.defaultValue.replace(SIZE_ATTRIBUTES_PATTERN, ` width="${width}" height="${height}"`);
    }

    rebuildAfterChange(changeEvent) {
        this.rebuild();

        const isPixelsWidthModeChoice = changeEvent.target.matches('input[name="embed-width-mode"]') && changeEvent.target.value === WIDTH_MODES.pixels;
        if (isPixelsWidthModeChoice) {
            this.widthInPixelsTarget.focus();
        }
    }

    chosenWidthMode() {
        return this.widthModeTargets.find((widthModeChoice) => widthModeChoice.checked)?.value;
    }
}
