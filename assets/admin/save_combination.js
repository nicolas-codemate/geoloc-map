export function isSaveCombination(keyboardEvent) {
    return (
        (keyboardEvent.ctrlKey || keyboardEvent.metaKey) &&
        !keyboardEvent.altKey &&
        !keyboardEvent.shiftKey &&
        keyboardEvent.key.toLowerCase() === 's'
    );
}
