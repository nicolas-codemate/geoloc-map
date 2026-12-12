function setPasswordVisibility(toggleButton, passwordIsVisible) {
    const passwordInput = document.getElementById(toggleButton.getAttribute('aria-controls'));
    if (!passwordInput) {
        return;
    }

    passwordInput.type = passwordIsVisible ? 'text' : 'password';
    toggleButton.setAttribute('aria-pressed', passwordIsVisible ? 'true' : 'false');
}

document.addEventListener('click', (clickEvent) => {
    const toggleButton = clickEvent.target.closest('[data-password-visibility-toggle]');
    if (!toggleButton) {
        return;
    }

    const passwordIsCurrentlyVisible = toggleButton.getAttribute('aria-pressed') === 'true';
    setPasswordVisibility(toggleButton, !passwordIsCurrentlyVisible);
});

// The browser must never keep the password as a plain text field.
document.addEventListener('submit', (submitEvent) => {
    const toggleButtons = submitEvent.target.querySelectorAll('[data-password-visibility-toggle]');
    toggleButtons.forEach((toggleButton) => setPasswordVisibility(toggleButton, false));
});
