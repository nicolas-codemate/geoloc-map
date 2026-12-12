// A click with Ctrl, Cmd, Shift or Alt opens the link elsewhere, so the current page stays.
export function isPlainLeftClick(clickEvent) {
    return clickEvent.button === 0 && !clickEvent.ctrlKey && !clickEvent.metaKey && !clickEvent.shiftKey && !clickEvent.altKey;
}
