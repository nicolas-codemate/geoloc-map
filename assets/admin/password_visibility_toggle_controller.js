import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['password', 'toggleButton'];

    toggle() {
        const passwordIsCurrentlyVisible = this.toggleButtonTarget.getAttribute('aria-pressed') === 'true';
        this.setPasswordVisibility(!passwordIsCurrentlyVisible);
    }

    // The browser must never keep the password as a plain text field.
    hidePassword() {
        this.setPasswordVisibility(false);
    }

    setPasswordVisibility(passwordIsVisible) {
        this.passwordTarget.type = passwordIsVisible ? 'text' : 'password';
        this.toggleButtonTarget.setAttribute('aria-pressed', passwordIsVisible ? 'true' : 'false');
    }
}
