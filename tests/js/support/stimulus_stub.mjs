import { registerHooks } from 'node:module';

const STIMULUS_STUB_URL = `data:text/javascript,${encodeURIComponent('export class Controller {}')}`;

/**
 * Lets a script that imports Stimulus load outside the browser. Import that script after this call, with import().
 */
export function replaceStimulusWithAStub() {
    registerHooks({
        resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus'
            ? { url: STIMULUS_STUB_URL, shortCircuit: true }
            : nextResolve(specifier, context)),
    });
}
