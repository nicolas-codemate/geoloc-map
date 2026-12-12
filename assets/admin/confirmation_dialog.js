const OPENING_LINK_SELECTOR = 'a[data-confirmation-dialog]';
const CLOSE_BUTTON_SELECTOR = '[data-confirmation-dialog-close]';

let linkThatOpenedTheDialog = null;

function isPlainLeftClick(clickEvent) {
    return clickEvent.button === 0 && !clickEvent.ctrlKey && !clickEvent.metaKey && !clickEvent.shiftKey && !clickEvent.altKey;
}

document.addEventListener('click', (clickEvent) => {
    const closeButton = clickEvent.target.closest(CLOSE_BUTTON_SELECTOR);
    if (closeButton) {
        closeButton.closest('dialog').close();
        return;
    }

    const openingLink = clickEvent.target.closest(OPENING_LINK_SELECTOR);
    if (!openingLink || !isPlainLeftClick(clickEvent)) {
        return;
    }

    const dialog = document.getElementById(openingLink.dataset.confirmationDialog);
    if (!dialog) {
        return;
    }

    clickEvent.preventDefault();
    linkThatOpenedTheDialog = openingLink;
    dialog.showModal();
    dialog.querySelector(CLOSE_BUTTON_SELECTOR)?.focus();
});

// The close event does not bubble, so it is listened to in the capture phase.
document.addEventListener(
    'close',
    (closeEvent) => {
        if (!closeEvent.target.matches('dialog.confirmation-dialog')) {
            return;
        }

        linkThatOpenedTheDialog?.focus();
        linkThatOpenedTheDialog = null;
    },
    true,
);

document.addEventListener('turbo:before-cache', () => {
    document.querySelectorAll('dialog.confirmation-dialog[open]').forEach((openDialog) => {
        openDialog.close();
    });
});
