import { Controller } from '@hotwired/stimulus';

// Firefox reads the file address after click() returns: revoking it at once would cancel the download.
const FILE_ADDRESS_REVOCATION_DELAY_IN_MILLISECONDS = 1000;

/**
 * Saves the value of the source as a text file, built in the browser: the text never travels to the server again.
 */
export default class extends Controller {
    static targets = ['source'];

    static values = { fileName: String };

    download() {
        const textFile = new Blob([`${this.sourceTarget.value}\n`], { type: 'text/plain' });
        const textFileAddress = URL.createObjectURL(textFile);

        const downloadLink = document.createElement('a');
        downloadLink.href = textFileAddress;
        downloadLink.download = this.fileNameValue;
        downloadLink.hidden = true;
        this.element.append(downloadLink);
        downloadLink.click();
        downloadLink.remove();

        window.setTimeout(() => {
            URL.revokeObjectURL(textFileAddress);
        }, FILE_ADDRESS_REVOCATION_DELAY_IN_MILLISECONDS);
    }
}
