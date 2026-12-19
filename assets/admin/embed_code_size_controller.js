import { Controller } from '@hotwired/stimulus';

const SIZE_ATTRIBUTES_PATTERN = / width="[^"]*" height="[^"]*"/;
const DEFAULT_WIDTH = '100%';
const PIXELS_WIDTH_MODE = 'pixels';

function readPositiveWholeNumber(inputValue, fallbackValue) {
    const parsedNumber = Number(inputValue);
    return Number.isInteger(parsedNumber) && parsedNumber > 0 ? parsedNumber : fallbackValue;
}

export default class extends Controller {
    static targets = ['widthMode', 'widthInPixels', 'height', 'output'];

    rebuild() {
        const isWidthInPixels = this.chosenWidthMode() === PIXELS_WIDTH_MODE;
        this.widthInPixelsTarget.disabled = !isWidthInPixels;

        const width = isWidthInPixels ? readPositiveWholeNumber(this.widthInPixelsTarget.value, DEFAULT_WIDTH) : DEFAULT_WIDTH;
        const height = readPositiveWholeNumber(this.heightTarget.value, this.heightTarget.defaultValue);

        this.outputTarget.value = this.outputTarget.defaultValue.replace(SIZE_ATTRIBUTES_PATTERN, ` width="${width}" height="${height}"`);
    }

    rebuildAfterChange(changeEvent) {
        this.rebuild();

        const isPixelsWidthModeChoice = changeEvent.target.matches('input[name="embed-width-mode"]') && changeEvent.target.value === PIXELS_WIDTH_MODE;
        if (isPixelsWidthModeChoice) {
            this.widthInPixelsTarget.focus();
        }
    }

    chosenWidthMode() {
        return this.widthModeTargets.find((widthModeChoice) => widthModeChoice.checked)?.value;
    }
}
